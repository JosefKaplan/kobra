#!/usr/bin/env bash
# Builds the FTP package (../kobra-ftp) from the project's current files and installs it on a clean local "server"
# (../kobra-staging, http://127.0.0.1:8001) in the same order as on the hosting. Every run starts from nothing.
set -euo pipefail
cd "$(dirname "$0")/../.."

package=../kobra-ftp
server=../kobra-staging
staging() { docker compose -f docker/staging/compose.yaml "$@"; }

if [ -n "$(git status --porcelain -- app bin config migrations www composer.json composer.lock assets package.json package-lock.json)" ]; then
	echo "POZOR: balíček obsahuje i změny, které ještě nejsou v commitu." >&2
fi
if ! grep -q "totpSecret:" config/local.neon; then
	echo "V config/local.neon chybí rootAdmin s totpSecret, na stagingu by se nešlo přihlásit." >&2
	exit 1
fi

echo "== 1/5 balíček: aplikace"
npm run build >/dev/null
staging down -v --remove-orphans 2>/dev/null
rm -rf "$package" "$server"
mkdir -p "$package/1-aplikace" "$package/3-obrazky/www" "$server"
# without gitignored files, such as config/local.neon with its secrets
git ls-files -z --cached --others --exclude-standard -- .htaccess app bin config migrations temp www composer.json composer.lock \
	| COPYFILE_DISABLE=1 tar -c --null -T - | tar -x -C "$package/1-aplikace"
rm "$package/1-aplikace/config/docker.neon" "$package/1-aplikace/config/git.code-workspace"
mkdir -p "$package/1-aplikace/log" "$package/1-aplikace/temp/sessions"
cp -R www/assets "$package/1-aplikace/www/"
# without the development packages; copied first, so nothing has to be downloaded
cp -R vendor "$package/1-aplikace/"
docker compose run --rm --no-deps -T -v "$PWD/$package/1-aplikace:/package" -w /package app \
	composer install --no-dev --optimize-autoloader --no-interaction --quiet
rm "$package/1-aplikace/composer.json" "$package/1-aplikace/composer.lock"

echo "== 2/5 balíček: obrázky"
rsync -a --exclude .DS_Store www/uploads www/thumbs "$package/3-obrazky/www/"

write_config() { # $1 = database
	cat > "$server/config/local.neon" <<NEON
# Staging only (docker/staging/rebuild.sh): the root admin is copied from the project's config/local.neon.
parameters:
	database:
		host: db
		name: $1
		user: kobra_web
		password: 'staging'
		serverVersion: '10.11.11-MariaDB'
	rootAdmin:
$(grep -E "^[[:space:]]+(username|email|passwordHash|totpSecret):" config/local.neon)
	totpEncryptionKey: '$(openssl rand -base64 32)'
NEON
	rm -rf "$server/temp/cache"
}

echo "== 3/5 databáze: z migrací, export do balíčku"
cp -R "$package/1-aplikace/." "$server/"
staging build --quiet >/dev/null
staging up -d --wait 2>/dev/null
write_config kobra_build
staging exec -T db mariadb -uroot -pstaging -e "CREATE DATABASE kobra_build; GRANT ALL ON kobra_build.* TO kobra_web"
migration_output=$(staging exec -T app php bin/console migrations:migrate --no-interaction 2>&1) || { echo "$migration_output" >&2; exit 1; }
if grep -qi "skipped" <<<"$migration_output"; then
	echo "$migration_output" >&2
	exit 1
fi
# the first line of a newer dump is a MariaDB-only command, which phpMyAdmin and MySQL don't understand
staging exec -T db mariadb-dump -ukobra_web -pstaging --no-tablespaces --skip-comments kobra_build | sed '/^\/\*M!999999/d' > "$package/2-databaze-kobra.sql"
staging exec -T db mariadb -uroot -pstaging -e "DROP DATABASE kobra_build"

echo "== 4/5 server: import databáze, pak obrázky"
write_config kobra
staging exec -T db mariadb -ukobra_web -pstaging kobra < "$package/2-databaze-kobra.sql"
cp -R "$package/3-obrazky/www/." "$server/www/"
cp docker/staging/NAVOD.txt "$package/"

echo "== 5/5 kontrola"
for path in / /auth/login; do
	status=$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:8001$path")
	echo "$path $status"
	[ "$status" = 200 ]
done
echo "Hotovo: http://127.0.0.1:8001 (admin: /auth/login, stejné heslo a kód jako lokálně). Balíček pro FTP: $package"

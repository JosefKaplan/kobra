#!/usr/bin/env bash
# Builds the FTP package (../kobra-ftp and its zip) from the project's current files and installs it on a clean local
# "server" (../kobra-staging, http://127.0.0.1:8001) the way NAVOD.txt says. Every run starts from nothing.
set -euo pipefail
cd "$(dirname "$0")/../.."

package=../kobra-ftp
web="$package/kobra-web"
server=../kobra-staging
production_config=../kobra-produkce.local.neon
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
rm -rf "$package" "$package.zip" "$server"
mkdir -p "$web" "$server"
# without gitignored files, such as config/local.neon with its secrets
git ls-files -z --cached --others --exclude-standard -- .htaccess app bin config migrations temp www composer.json composer.lock \
	| COPYFILE_DISABLE=1 tar -c --null -T - | tar -x -C "$web"
rm "$web"/config/{docker.neon,git.code-workspace,local.neon.example}
mkdir -p "$web/log" "$web/temp/sessions"
cp -R www/assets "$web/www/"
# without the development packages; copied first, so nothing has to be downloaded
cp -R vendor "$web/"
docker compose run --rm --no-deps -T -v "$PWD/$web:/package" -w /package app \
	composer install --no-dev --optimize-autoloader --no-interaction --quiet
rm "$web/composer.json" "$web/composer.lock"
find "$web/vendor" -type d \( -name .github -o -name .claude \) -prune -exec rm -rf {} +

echo "== 2/5 balíček: obrázky"
rsync -a --exclude .DS_Store www/uploads www/thumbs "$web/www/"
chmod -R u=rwX,go=rX "$web"
chmod -R g+w "$web"/{log,temp,www/uploads,www/thumbs}
# for bin/check-server.php: finds files lost or damaged on the way to the server
(cd "$web" && find . -type f ! -name .DS_Store -print0 | sort -z | xargs -0 md5 -r | sed 's/^\([0-9a-f]*\) \.\//\1  /') > "$package/files.md5"
mv "$package/files.md5" "$web/"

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
cp -Rp "$web/." "$server/"
staging build --quiet >/dev/null
staging up -d --wait 2>/dev/null
write_config kobra_build
staging exec -T db mariadb -uroot -pstaging -e "CREATE DATABASE kobra_build; GRANT ALL ON kobra_build.* TO kobra_web"
migration_output=$(staging exec -T app php bin/console migrations:migrate --no-interaction 2>&1) || { echo "$migration_output" >&2; exit 1; }
if grep -qi "skipped" <<<"$migration_output"; then
	echo "$migration_output" >&2
	exit 1
fi
# the first line of a newer dump is a MariaDB-only command, which phpMyAdmin and MySQL don't understand;
# without LOCK TABLES, because a hosting's database user may not have the right
staging exec -T db mariadb-dump -ukobra_web -pstaging --no-tablespaces --skip-comments --skip-add-locks kobra_build | sed '/^\/\*M!999999/d' > "$package/kobra.sql"
staging exec -T db mariadb -uroot -pstaging -e "DROP DATABASE kobra_build"

echo "== 4/5 server: import databáze"
write_config kobra
staging exec -T db mariadb -ukobra_web -pstaging kobra < "$package/kobra.sql"
cp docker/staging/NAVOD.txt "$package/"
# the production secrets live outside git; from here on the package and its zip must stay private
if [ -f "$production_config" ]; then
	install -m 644 "$production_config" "$web/config/local.neon"
else
	echo "POZOR: chybí $production_config, balíček je bez config/local.neon." >&2
fi
(cd .. && zip -rqX kobra-ftp.zip kobra-ftp -x "*.DS_Store")

echo "== 5/5 kontrola"
staging exec -T app php bin/check-server.php
for path in / /auth/login; do
	status=$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:8001$path")
	echo "$path $status"
	[ "$status" = 200 ]
done
echo "Hotovo: http://127.0.0.1:8001 (admin: /auth/login, stejné heslo a kód jako lokálně). Balíček pro FTP: $package a $package.zip"

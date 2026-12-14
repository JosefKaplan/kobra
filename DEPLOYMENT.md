# Nasazení aplikace (deployment guide)

Průvodce nasazením aplikace Kobra (Nette 3, PHP 8.5, MariaDB 10.6+) na produkční/testovací hosting.

---

## 1. Co aplikace ve skutečnosti potřebuje

| Požadavek | Detail | Poznámka |
|---|---|---|
| PHP 8.5 | + rozšíření `pdo_mysql`, `gd` (s JPEG a WebP), `exif`, `intl`, `mbstring`, `iconv` | stejná sada jako v lokálním Dockeru (`docker/php/Dockerfile`) |
| MariaDB 10.6+ | databáze `kobra` (název lze změnit v configu); doporučeno 10.11 LTS | používá `pdo_mysql` a `mysql:` DSN – MariaDB mluví MySQL protokolem. Nastav `parameters.database.serverVersion` na reálnou verzi (`SELECT VERSION()`), např. `10.11.11-MariaDB` – suffix `-MariaDB` přepne Doctrine na MariaDBPlatform. MySQL 8 funguje taky (`serverVersion: '8.0'`). |
| Apache + mod_rewrite | `www/.htaccess` už je připravený (front controller pattern) | nginx jde taky, ale vyžaduje vlastní konfiguraci |
| Document root → `www/` | **jediný záludný bod na sdíleném hostingu** — viz krok 3.4 | kód aplikace (`app/`, `config/`, `vendor/`…) nesmí být veřejně dostupný |
| Zapisovatelné `temp/`, `log/`, `www/uploads/` a `www/thumbs/` | DI kontejner, cache Latte, Tracy logy, sessions, nahrané obrázky a jejich náhledy | `chmod 777` (sdílený hosting) nebo `www-data` vlastník (VPS). `temp/sessions/` i `www/uploads/` jsou v repu jen jako `.gitkeep` – Nette/git je samy nezaloží; bez zápisu do `temp/sessions/` shodí "Failed to read session data", bez zápisu do `www/uploads/` selže každý upload |
| Composer **lokálně** | `vendor/` (~44 MB) se buildí na tvém stroji a nahrává se | na serveru Composer potřeba není |
| Node.js **lokálně** | `npm run build` → `www/assets/` se nahrává hotové | na serveru Node potřeba není — Vite je jen build tool |
| CLI přístup k DB | migrace: `php bin/console migrations:migrate` | jde spustit i lokálně proti vzdálené DB (viz 3.5) — SSH není nutné |

Co aplikace **nepotřebuje**: Node na serveru, Redis, cron, e-mailový server (nette/mail je v závislostech, ale nic zatím neodesílá).

Závěr: je to klasická "LAMP" aplikace. Poběží na jakémkoli hostingu s PHP 8.5, žádný VPS není nutný.

---

## 2. Docker

Lokální vývoj běží v Dockeru (`compose.yaml`: PHP 8.5 s Apache a MariaDB 10.11, viz readme.md).
Na server se Docker nenasazuje: na sdíleném hostingu ani nejde (chybí root i container runtime).
Na VPS by šel použít stejný image, ale to dává smysl až s CI/CD nebo víc aplikacemi na jednom stroji.

---

## 3. Krok za krokem: nasazení na sdílený hosting

PHP a Composer běží lokálně jen v Dockeru, proto se jejich příkazy spouštějí přes `docker compose exec app …`.

### 3.1 Lokální build

```bash
# 1) Produkční vendor/ — bez dev balíčků (phpstan, tester…)
docker compose exec app composer install --no-dev --optimize-autoloader

# 2) Assets — vytvoří www/assets/ (je v .gitignore, na server jde hotový build)
npm ci
npm run build
```

**Verze PHP:** server musí mít PHP 8.5, stejně jako lokální Docker. S jinou verzí aplikace spadne
na platform-checku Composeru hned na první request.

Po buildu vrať dev závislosti pro lokální vývoj: `docker compose exec app composer install`.

### 3.2 Produkční konfigurace

Vytvoř **lokálně** soubor `config/local.neon` (šablona: `config/local.neon.example`) s údaji
z administrace hostingu (sekce databáze — hostname, database, user, password, verze MariaDB):

```neon
parameters:
	database:
		host: db-hostname-z-administrace
		name: nazev_db
		user: db_user
		password: '***'
		serverVersion: '10.11.11-MariaDB'   # reálná verze – v administraci hostingu nebo SELECT VERSION()
```

Klíč je `name` (ne `dbname`). `serverVersion` musí sedět s reálnou verzí serveru, jinak
Doctrine zvolí špatnou platformu a migrace/`orm:validate-schema` se rozejdou se schématem.

Tento soubor je v `.gitignore` — na server ho nahraješ ručně přes SFTP, do gitu nikdy nepatří.

Debug mód řešit nemusíš: `Bootstrap` nevolá `setDebugMode()`, takže Nette ho automaticky zapíná jen pro localhost — na serveru poběží produkční režim (chyby jdou do `log/`, ne na obrazovku). Pro vzdálené debugování je v `Bootstrap.php` připravený zakomentovaný řádek `setDebugMode('secret@IP')`.

### 3.3 Upload přes SFTP

Nahraj na server (přihlašovací údaje SFTP dá administrace hostingu):

```
app/            ← celé
bin/            ← celé
config/         ← včetně ručně nahraného local.neon
migrations/
vendor/         ← lokální build z 3.1
www/            ← včetně vybuildovaného www/assets/
temp/           ← stačí prázdný adresář
log/            ← stačí prázdný adresář
```

**Nenahrávej:** `node_modules/`, `.git/`, `.idea/`, `phpstan.neon`, `package*.json`, `vite.config.ts`, `assets/` (zdrojáky Sass/JS — na serveru jsou k ničemu), `compose.yaml` a `docker/` (Docker je jen pro lokální vývoj; `config/docker.neon` může na server jít, bez proměnné `KOBRA_DOCKER` se nenačte).

**Obrázky** (`www/uploads/2026/…` a `www/thumbs/2026/…`) zatím nech být, přijdou na řadu až po migraci — viz 3.5.

Nastav zapisovatelnost `temp/` a `log/` (přes SFTP klienta: práva 775, případně 777 pokud PHP běží pod jiným uživatelem).

### 3.4 Document root → `www/`

Nette vyžaduje, aby veřejný byl **jen** adresář `www/`:

**Varianta i — hosting umí nastavit docroot:** nastav ho na `www/` a hotovo.

**Varianta ii — docroot je fixní:** nahraj projekt do podadresáře (např. `kobra/`) a do kořene docrootu dej tento `.htaccess`:

```apache
<IfModule mod_rewrite.c>
	RewriteEngine On
	RewriteRule ^$ kobra/www/ [L]
	RewriteRule (.*) kobra/www/$1 [L]
</IfModule>
```

`www/.htaccess` už blokuje přístup ke skrytým souborům; přesměrování zajistí, že se `app/`, `config/` atd. nikdy neservírují. Ověř po nasazení: `https://domena.cz/../config/common.neon` musí vrátit 403/404.

### 3.5 Databáze a migrace

Když hosting povoluje vzdálený přístup k databázi, **SSH nepotřebuješ** — migrace spustíš z lokálu proti produkční DB:

```bash
# dočasně dej do config/local.neon produkční DB údaje, pak:
rm -rf temp/cache/nette.configurator/   # bin/console jinak drží starý config!
docker compose exec -e KOBRA_DOCKER=0 app php bin/console migrations:migrate --no-interaction
# … a produkční údaje z local.neon zase smaž (a znovu smaž cache)
```

`KOBRA_DOCKER=0` vypne `config/docker.neon`. Bez toho má přednost před `local.neon` a migrace by
šly do lokálního kontejneru `db`, ne na produkci.

Migrace zároveň naseeduje výchozí účet `admin`/`Admin123` a do prázdné databáze vloží obsah webu.

**Obsah a obrázky.** `Version20261030120000` přenáší lokální obsah (stránky, navigace, patičky, menu,
evidenci obrázků) z `migrations/data/content-snapshot.json`; samotné obrázky se nahrávají přes FTP.
Celý postup je v docblocku té migrace, ve zkratce:

1. lokálně dočistit obsah a spustit `docker compose exec app php bin/console app:export-content`, který vygeneruje i chybějící náhledy (po každé změně obsahu znovu; dokud Obrázky ukazují chybějící, nepoužité nebo cizí soubory, nic nezapíše),
2. spustit migrace proti produkční DB (výše) a ve výpisu zkontrolovat, že seed není `skipped`,
3. až potom nahrát obsah `www/uploads/` a `www/thumbs/` přes FTP a nastavit práva složek,
4. v Administrace → Obrázky ověřit, že „Chybí soubor“ je 0.

**Pořadí je důležité:** do administrace se nesmí vstoupit dřív, než je obsah v DB. Denní úklid obrázků
by smazal všechny už nahrané soubory starší než 24 hodin, protože na ně nic neodkazuje.

**Před migrací na produkci vždy zálohuj DB** (export přes phpMyAdmin / `mysqldump`).

Pokud hosting vzdálený přístup k DB nemá: exportuj čerstvě zmigrovanou lokální DB (`docker compose exec db mariadb-dump -uroot -proot kobra > dump.sql`) a naimportuj ji přes phpMyAdmin hostingu.

### 3.6 Ověření a zabezpečení — hned po nasazení

1. Otevři web — musí naběhnout homepage (fallback stránka, dokud v adminu nevybereš CMS homepage).
2. Přihlas se na `/auth/login` a **okamžitě změň heslo výchozího účtu** (`admin`/`Admin123` je veřejně známé z README/gitu).
3. Aktivuj SSL a pak v `www/.htaccess` odkomentuj blok "Force usage of HTTPS".
4. Zkontroluj, že chyby nechodí na obrazovku (zkus neexistující URL — má přijít hezká 404, ne Tracy bluescreen). Případné chyby padají do `log/`.
5. Projdi admin: vytvoř stránku, přidej komponenty, ověř že se ukládají (test zápisu do DB i `temp/`).

### 3.7 Aktualizace webu (další nasazení)

1. lokálně: `docker compose exec app composer install --no-dev` a `npm run build`
2. nahrát přes SFTP změněné soubory (`app/`, `www/assets/`, případně `vendor/`)
3. **smazat na serveru `temp/cache/`** (Nette v produkci nedetekuje změny šablon/configu)
4. pokud přibyla migrace: spustit ji postupem 3.5

Až tě tohle začne otravovat, je čas na deploy skript (rsync přes SSH) nebo GitHub Actions — ne dřív.

---

## 4. Co zůstane na GitHubu

Repo je **zdroj pravdy pro kód**, server je jen cíl buildů. Na GitHubu je všechno kromě toho, co už teď kryje `.gitignore`:

| Na GitHubu | Jen na serveru (nebo lokálně) |
|---|---|
| `app/`, `bin/`, `config/*.neon` (bez local), `migrations/`, `www/` (bez assets), `assets/` zdrojáky, `composer.json`+`lock`, `package.json`+`lock`, `vite.config.ts`, `CLAUDE.md`, `DEPLOYMENT.md` | `vendor/` (build), `www/assets/` (build), `config/local.neon` (tajemství!), obsah `temp/` a `log/` |

Zásady:

- **hesla a DB údaje nikdy do gitu** — jen `config/local.neon` na serveru; kdyby produkčních parametrů přibývalo, zvaž `common.neon` číst z env proměnných
- repo může být klidně privátní — na deployment to nemá vliv (nedeployuje se z GitHubu, ale z lokálního buildu)
- výchozí hesla v README jsou OK jen dokud platí bod 3.6/2

---

## 5. Obrázky (IMGs)

CMS umí nahrávání obrázků (drag & drop / výběr souboru u `hero`, `image` a `masonry` bloků,
`App\Helpers\ImageUploader`). Co to znamená pro nasazení:

- Uploady se ukládají do `www/uploads/` (veřejné, mimo git — `.gitignore` drží obsah venku, jen
  `.gitkeep` a `.htaccess` jsou trackované, stejně jako `temp/sessions/`). **Nikdy** ne do
  `www/assets/` — to maže/přepisuje Vite build.
- `www/uploads/` musí po nasazení existovat a být zapisovatelná (viz krok 3, `chmod`) — Nette ji
  sama nezaloží.
- Validace (typ podle skutečného obsahu souboru, ne přípony/MIME od klienta; max. 8 MB —
  `ImageUploader::MAX_SIZE`) běží server-side, ale **`php.ini` limity musí ten limit dovolit**:
  `upload_max_filesize` a `post_max_size` ≥ 8 MB. Na sdíleném hostingu bývá výchozí strop nižší
  (2–8 MB) a admin nemusí mít možnost ho zvednout — ověř to před spuštěním do provozu.
- Uploady jsou jediná binární data mimo DB → zálohovat spolu s dumpem DB (samotná DB tabulka
  `uploads` drží jen metadata/audit záznam, ne obsah souboru).
- Na sdíleném hostingu hlídat diskovou kvótu.
- Mazání je všude natvrdo: se smazanou komponentou, stránkou, patičkou či navigací zmizí i její
  obrázky (soubor v `www/uploads/` i řádek v `uploads`), jakmile na ně nic jiného neodkazuje.
  Obrázky nahrané, ale nikdy neuložené do obsahu, uklidí admin sám jednou denně (starší než 24 h)
  — cron k tomu potřeba není. Smazané nejde vrátit, proto zálohuj DB i `www/uploads/`.
- Náhledy (`www/thumbs/`, kratší strana 960 px) vznikají při uploadu; na hostingu bez SSH se pro stávající
  obrázky generují lokálně (`docker compose exec app php bin/console app:generate-thumbs`) a nahrají přes FTP. Když náhled chybí, web
  zobrazí originál. Obrázek příliš velký pro `memory_limit` serveru se při uploadu přeskočí a zapíše do logu.
- Přehled všeho, co na serveru leží, je v Administrace → Obrázky: kde se který obrázek používá, co je
  nepoužité nebo jen ve skrytém obsahu, co v DB je, ale chybí na disku, a co na disk přibylo mimo
  administraci (např. omylem přes FTP).

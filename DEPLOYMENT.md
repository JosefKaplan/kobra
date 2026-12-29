# Nasazení aplikace (deployment guide)

Průvodce nasazením aplikace Kobra (Nette 3, PHP 8.5, MariaDB 10.6+) na produkční/testovací hosting.

---

## 1. Co aplikace ve skutečnosti potřebuje

| Požadavek | Detail | Poznámka |
|---|---|---|
| PHP 8.5 | + rozšíření `pdo_mysql`, `gd` (s JPEG a WebP), `exif`, `intl`, `mbstring`, `iconv`, `openssl`, `fileinfo` | stejná sada jako v lokálním Dockeru (`docker/php/Dockerfile`) |
| MariaDB 10.6+ | databáze `kobra` (název lze změnit v configu); doporučeno 10.11 LTS | používá `pdo_mysql` a `mysql:` DSN – MariaDB mluví MySQL protokolem. MySQL 5.7 a 8.0 fungují taky (vyzkoušeno 12/2026). |
| Apache + mod_rewrite | `www/.htaccess` už je připravený (front controller pattern) | nginx jde taky, ale vyžaduje vlastní konfiguraci |
| Document root → `www/` | **jediný záludný bod na sdíleném hostingu** — viz krok 3.4 | kód aplikace (`app/`, `config/`, `vendor/`…) nesmí být veřejně dostupný |
| Zapisovatelné `temp/`, `log/`, `www/uploads/` a `www/thumbs/` | DI kontejner, cache Latte, Tracy logy, sessions, nahrané obrázky a jejich náhledy | 775 a PHP běžící pod FTP uživatelem (sdílený hosting) nebo `www-data` vlastník (VPS); `temp/` nikdy 777 — leží v něm zkompilované PHP, které se spouští. `temp/sessions/` i `www/uploads/` jsou v repu jen jako `.gitkeep` – Nette/git je samy nezaloží; bez zápisu do `temp/sessions/` shodí "Failed to read session data", bez zápisu do `www/uploads/` selže každý upload |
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

**Zkouška nanečisto a hotový balíček:** `bash docker/staging/rebuild.sh` udělá kroky níže lokálně. Z aktuálních souborů projektu
(i necommitnutých, na ty upozorní) připraví balíček pro FTP (`../kobra-ftp` a zip: složka `kobra-web`, `kobra.sql` a `NAVOD.txt` s postupem; config bere z `../kobra-produkce.local.neon`, takže obsahuje tajné údaje), databázi vytvoří z migrací a nainstaluje
obojí na čistý „server“ v produkčním režimu: http://127.0.0.1:8001. Přihlásíš se stejně jako lokálně. Každé spuštění začíná
od nuly a vývojové databáze se nedotkne. Zastavíš ho `docker compose -f docker/staging/compose.yaml stop`.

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

Zálohuj si svůj lokální `config/local.neon` (je v něm tvůj lokální admin) a vytvoř **lokálně** nový (šablona: `config/local.neon.example`) s údaji
z administrace hostingu (sekce databáze — hostname, database, user, password, verze MariaDB):

```neon
parameters:
	database:
		host: db-hostname-z-administrace
		name: nazev_db
		user: db_user
		password: '***'                 # jen písmena a číslice: % a ' mají v NEON význam (psaly by se %% a '')

	# hlavní administrátor: jediný účet, který na prázdné produkci existuje
	rootAdmin:
		username: jmeno-admina          # ne „admin“ – výchozí jméno se zkouší první
		email: admin@domena.cz
		passwordHash: '$2y$12$…'        # z příkazu níže, v jednoduchých uvozovkách
		totpSecret: '…'                 # z příkazu níže; bez něj se hlavní admin nepřihlásí

	# šifruje klíče dvoufázového ověření ostatních uživatelů v databázi
	totpEncryptionKey: '…'              # openssl rand -base64 32

http:
	forceHttps: true                    # HTTPS končí na proxy hostingu a PHP o něm neví
	proxy: ['127.0.0.1', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '<IP serveru>']   # komu věřit IP návštěvníka
```

Hash hesla hlavního admina vytvoř lokálně (heslo aspoň 12 znaků; příkaz se ptá bez zobrazení, takže
se neuloží ani do historie terminálu — proto bez `-T`):

```bash
docker compose exec app php bin/console app:hash-password
docker compose exec app php bin/console app:totp-secret domena.cz   # QR kód do telefonu; jiný klíč než lokálně
```

`totpEncryptionKey` si zálohuj a neměň: po změně se ostatní uživatelé nepřihlásí, dokud jim hlavní admin nedá
„Resetovat 2FA“. Kódy závisí na čase, takže server musí mít správné hodiny (odchylka nejvýš asi 30 s): po nasazení
porovnej `created_at` posledního řádku v `login_logs` se skutečným časem. PHP potřebuje rozšíření `openssl`.

Migrace žádný účet nezakládají. Hlavní admin se přihlašuje heslem, jehož hash je v `local.neon`
na serveru; v administraci ho nejde smazat, deaktivovat ani mu změnit heslo nebo roli. Při ztrátě hesla
nebo telefonu vytvoř nový hash nebo `totpSecret` a přepiš ho v `local.neon` přes FTP; změna platí hned
(stará přihlášení tím skončí sama). `username` nesmí být jméno existujícího účtu — ten by se
hlavním adminem stal. Další lidé se registrují
na `/auth/register` a účet jim schválí admin (Administrace → Uživatelé).

Klíč je `name` (ne `dbname`). `serverVersion` vyplňuj jen tam, kde se spouští migrace: web samotný na ní nezávisí
(vyzkoušeno i se špatnou hodnotou), ale `migrations:diff` a `orm:validate-schema` ano.

Tento soubor je v `.gitignore` — na server ho nahraješ ručně přes SFTP, do gitu nikdy nepatří.

Debug mód řešit nemusíš: `Bootstrap` ho zapíná jen v lokálním Dockeru (`KOBRA_DOCKER=1`), na serveru je vždy produkční režim (chyby jdou do `log/`, ne na obrazovku), i když hosting posílá požadavky přes proxy z 127.0.0.1.

### 3.3 Upload přes SFTP

Nahraj na server (přihlašovací údaje SFTP dá administrace hostingu):

```
.htaccess       ← z kořene projektu (Require all denied): pojistka pro variantu ii v 3.4
app/            ← celé
bin/            ← celé
config/         ← včetně ručně nahraného local.neon
migrations/
vendor/         ← lokální build z 3.1
www/            ← včetně vybuildovaného www/assets/
temp/           ← stačí prázdný adresář
log/            ← stačí prázdný adresář
```

**Nenahrávej:** `node_modules/`, `.git/`, `.idea/`, `phpstan.neon`, `package*.json`, `vite.config.ts`, `assets/` (zdrojáky Sass/JS — na serveru jsou k ničemu), `compose.yaml`, `docker/` a `config/docker.neon` (Docker je jen pro lokální vývoj; `docker.neon` má root/root k lokální DB — bez proměnné `KOBRA_DOCKER` se sice nenačte, ale na serveru nemá co dělat).

**Obrázky** (`www/uploads/2026/…` a `www/thumbs/2026/…`) zatím nech být, přijdou na řadu až po migraci — viz 3.5.

Nastav zapisovatelnost `temp/` a `log/` (přes SFTP klienta: práva 775). Pokud PHP běží pod jiným uživatelem než FTP a bez 777 to nejde, řeš to s hostingem — 777 na `temp/` by komukoli na serveru dovolilo podstrčit PHP kód, který aplikace spustí.

### 3.4 Document root → `www/`

Nette vyžaduje, aby veřejný byl **jen** adresář `www/`:

**Varianta i — hosting umí nastavit docroot:** nastav ho na `www/` a hotovo.

**Varianta ii — docroot je fixní:** nahraj projekt do podadresáře (např. `kobra/`) a do kořene docrootu dej tento `.htaccess`:

```apache
RewriteEngine On
RewriteRule ^$ kobra/www/ [L]
RewriteRule (.*) kobra/www/$1 [L]
```

Záměrně bez `<IfModule mod_rewrite.c>`: bez mod_rewrite má web spadnout (500), ne servírovat
`kobra/config/local.neon` jako text. `www/.htaccess` už blokuje přístup ke skrytým souborům; přesměrování
a `.htaccess` v kořeni projektu zajistí, že se `app/`, `config/` atd. nikdy neservírují. Ověř po nasazení,
že `https://domena.cz/kobra/config/local.neon`, `/kobra/log/` a `/kobra/temp/` vrátí 403/404
(`/../config/…` netestuj, prohlížeč i curl `..` z adresy odstraní dřív, než ji pošlou).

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

Migrace do prázdné databáze vloží obsah webu. Účet nezakládají žádný: přihlásíš se jako hlavní admin z `local.neon` na serveru (3.2).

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

0. Ještě před přepnutím domény spusť na serveru `php8.5 bin/check-server.php`: ověří PHP, rozšíření, práva, config, databázi a jestli FTP nahrálo všechny soubory. Chyba 500 na webu má důvod v `log/exception.log`.
1. Otevři web — musí naběhnout homepage (fallback stránka, dokud v adminu nevybereš CMS homepage).
2. Ověř, že `http://` skočí na `https://` — **před prvním přihlášením**, ať heslo nejde po síti nešifrovaně. `www/.htaccess` přesměruje, když proxy hostingu posílá `X-Forwarded-Proto`; jinak zapni přesměrování v administraci hostingu. Běžné pravidlo s `%{HTTPS}` nepoužívej, za proxy se zacyklí.
3. Přihlas se na `/auth/login` jako hlavní admin. Pak v phpMyAdminu ověř `SELECT ip_address FROM login_logs ORDER BY id DESC LIMIT 1`: musí to být tvoje veřejná IP (u IPv6 její síť, třeba `2001:db8:1:2::/64`). Když je tam IP proxy hostingu, přidej ji v `local.neon` na serveru do `http: proxy`; když `unknown`, proxy neposílá `X-Forwarded-For` a musí to zapnout hosting — jinak blokace po 10 neúspěšných pokusech zablokuje přihlášení všem najednou a session cookie může přijít o příznak `Secure`.
   Až HTTPS běží, přidej do `local.neon` na serveru i HSTS: `http: headers: Strict-Transport-Security: 'max-age=31536000'`.
4. Zkontroluj, že chyby nechodí na obrazovku (zkus neexistující URL — má přijít hezká 404, ne Tracy bluescreen). Případné chyby padají do `log/`.
5. Projdi admin: vytvoř stránku, přidej komponenty, ověř že se ukládají (test zápisu do DB i `temp/`).

### 3.7 Aktualizace webu (další nasazení)

1. lokálně: `docker compose exec app composer install --no-dev` a `npm run build`
2. nahrát přes SFTP změněné soubory (`app/`, `www/assets/`, případně `vendor/`)
3. **smazat na serveru `temp/cache/`** (Nette v produkci nedetekuje změny kódu a šablon; jen změna `local.neon` se projeví sama)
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
- hlavní admin je lokálně i na serveru jen v `config/local.neon`; na server dej jiné heslo než lokálně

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

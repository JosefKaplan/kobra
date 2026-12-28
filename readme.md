# Kobra – Nette Framework

Robustní základ pro webové aplikace postavený na Nette frameworku s Doctrine ORM. Aplikace poskytuje core funkcionalitu
pro správu uživatelů, registraci a přihlašování.

---

## Požadavky

| Požadavek | Verze                                                 |
|-----------|-------------------------------------------------------|
| PHP       | 8.5                                                   |
| MariaDB   | ≥ 10.6 (doporučeno 10.11 LTS); MySQL 8 rovněž funguje |
| Composer  | ≥ 2.x                                                 |
| Node.js   | ≥ 18 *(nutné pro sestavení frontend assets)*          |

---

## Lokální spuštění (pro vývojáře)

Lokálně běží PHP 8.5 (s Apache) a MariaDB 10.11 v Dockeru (`compose.yaml`). Docker je jen pro vývoj, hosting má vlastní
PHP a MariaDB. Na Macu stačí Docker Desktop a Node.js. PHP z Homebrew se nepoužívá, takže ostatní projekty na stroji to
nijak neovlivní.

### 1. Klonování a první spuštění

```bash
git clone <URL_REPOZITÁŘE>
cd <nazev-slozky>
docker compose up -d --build                  # poprvé sestaví image s PHP 8.5 (pár minut)
docker compose exec app composer install
cp config/local.neon.example config/local.neon # nastavení tohoto stroje, není v gitu
docker compose exec app php bin/console app:hash-password   # zeptá se na heslo a vypíše hash
docker compose exec app php bin/console app:totp-secret     # QR kód do telefonu a řádek totpSecret
docker compose exec app php bin/console migrations:migrate --no-interaction
npm install
npm run build                                 # sestaví CSS/JS do www/assets/ (složka není v gitu)
```

Aplikace běží na **http://localhost:8000**. Apache v kontejneru čte `www/.htaccess` stejně jako hosting. Migrace založí
tabulky a obsah webu, ale žádný účet. Přihlašuje se hlavní admin z `config/local.neon`: odkomentuj tam `rootAdmin`,
vyplň jméno a e-mail a vlož vypsaný hash a `totpSecret`. Nastav i `totpEncryptionKey` (`openssl rand -base64 32`). Do gitu se tak heslo ani hash nedostane. Obrázky obsahu v gitu nejsou, do `www/uploads/` je
potřeba je nakopírovat zvlášť.

### 2. Každodenní práce

```bash
docker compose up -d                          # spustí PHP i MariaDB (zastaví je `docker compose stop`)
npm run dev                                   # Vite s HMR běží na Macu, PHP v kontejneru ho najde samo
docker compose exec app composer phpstan
docker compose exec app php bin/console <příkaz>
docker compose logs -f app                    # výstup Apache a PHP (Tracy loguje do log/)
```

- **PHP a Composer** pouštěj vždycky přes `docker compose exec app …`. Na Macu je jiné PHP a Composer tam skončí hláškou
  `Your Composer dependencies require a PHP version ">= 8.5.0"`.
- **Nastavení PHP** je v `docker/php/dev.ini` (output buffering, upload do 16 MB). Po změně stačí
  `docker compose restart app`. Změna `docker/php/Dockerfile` (třeba nové rozšíření) chce
  `docker compose up -d --build`.
- **Databáze** je kontejner `db`: MariaDB 10.11, databáze `kobra`, `root` / `root`. Data drží Docker volume, takže
  přežijí restart i `docker compose down`. Z Macu (PhpStorm, TablePlus…) se připojíš na `127.0.0.1:33062`. Připojení pro
  aplikaci nastavuje `config/docker.neon`, které má přednost i před `config/local.neon`.
- **Databáze od nuly:** `docker compose down -v` smaže i data. Pak `docker compose up -d` a migrace.
- **PhpStorm:** Settings → PHP → CLI Interpreter → `+` → From Docker… → Docker Compose, služba
  `app`. Složka projektu se mapuje na `/var/www/html`.

### Bez Dockeru

Jde to i s PHP 8.5 a MariaDB přímo na stroji. Databázi nastav v `config/local.neon` (viz
`config/local.neon.example`) a vytvoř ji (`CREATE DATABASE kobra CHARACTER SET utf8mb4 COLLATE
utf8mb4_unicode_ci`). PHP musí mít zapnutý `output_buffering` a `upload_max_filesize` i
`post_max_size` aspoň 8 MB (viz `docker/php/dev.ini`). Pak `php bin/console migrations:migrate
--no-interaction` a `php -S localhost:8000 -t www`. Bez Dockeru běží aplikace v produkčním režimu (chyby jen do `log/`, žádná
Tracy) a nemá žádný účet: hlavního admina si nastav v `config/local.neon` (`parameters.rootAdmin`, viz
`config/local.neon.example`).

---

## Nasazení na server (produkce)

### 1. Nahrání souborů

Zkopírujte celý projekt na server (např. přes SFTP, Git deploy, CI/CD).

### 2. Instalace závislostí

```bash
composer install --no-dev --optimize-autoloader
npm install
npm run build   # vygeneruje www/assets/ (lze sestavit lokálně a nahrát hotové)
```

### 3. Nastavení databáze

Upravte konfiguraci v `config/common.neon` (nebo vytvořte `config/local.neon`
s přepisem databázových parametrů):

```yaml
parameters:
  database:
    host: <db-server>
    name: kobra
    user: <db-uzivatel>
    password: '<db-heslo>'
    serverVersion: '10.11.11-MariaDB'   # reálná verze DB serveru
```

Spusťte migrace:

```bash
php bin/console migrations:migrate --no-interaction
```

### 4. Konfigurace webserveru

#### Apache (`.htaccess` je součástí projektu)

Nastavte `DocumentRoot` na složku `www/`:

```apache
<VirtualHost *:80>
    ServerName vase-domena.cz
    DocumentRoot /cesta/k/projektu/www

    <Directory /cesta/k/projektu/www>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

#### Nginx

```nginx
server {
    listen 80;
    server_name vase-domena.cz;
    root /cesta/k/projektu/www;
    index index.php;

    location / {
        try_files $uri $uri/ /index.php$is_args$args;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.5-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        include fastcgi_params;
    }
}
```

### 5. Oprávnění

Ujistěte se, že webserver má právo zápisu do složek:

```bash
chmod -R 775 temp/ log/ www/uploads/ www/thumbs/
```

> `temp/sessions/` a `www/uploads/` jsou v repu jen jako `.gitkeep` (obsah ignorován) –
> Nette/git tyhle složky samy nevytvoří. Bez zápisu do `temp/sessions/` appka selže
> hláškou "Failed to read session data"; bez zápisu do `www/uploads/` selže nahrávání
> obrázků v adminu (drag & drop u bloků `hero`/`image`/`masonry`). Po klonu/kopii repa
> proto vždy zkontroluj, že obě existují a jsou zapisovatelné (řeší i `chmod` výše).

### 6. Produkční režim

Pro produkci doporučujeme v souboru `app/Bootstrap.php` vypnout Tracy debugger (nebo ho omezit jen na vybrané IP
adresy):

```php
// $this->configurator->setDebugMode('secret@23.75.345.200');
$this->configurator->setDebugMode(false);
```

---

## Doctrine ORM & Migrations

Projekt používá **Doctrine ORM** přes balíčky [Nettrine](https://github.com/nettrine). Entity se nacházejí v
`app/Entity/`, migrace v `migrations/`.

### Dostupné CLI příkazy

```bash
# Zobrazení stavu migrací
php bin/console migrations:status

# Spuštění všech nových migrací
php bin/console migrations:migrate

# Vygenerování nové migrace z rozdílu entity ↔ databáze
php bin/console migrations:diff

# Vygenerování prázdné migrační třídy
php bin/console migrations:generate

# Validace mapování entit
php bin/console orm:validate-schema

# Zobrazení mapovaných entit
php bin/console orm:info

# Zobrazení všech dostupných příkazů
php bin/console list
```

### Workflow pro změny v DB schématu

1. Upravte entity v `app/Entity/`
2. Vygenerujte migraci: `php bin/console migrations:diff`
3. Zkontrolujte vygenerovaný soubor v `migrations/`
4. Spusťte migraci: `php bin/console migrations:migrate`

---

## Výchozí uživatelské účty

Migrace žádný účet nezakládají. Jediný účet, který existuje vždy, je **hlavní admin** z configu
(`parameters.rootAdmin`): heslo se ověřuje jen proti hashi v configu a v administraci ho nejde měnit ani smazat.

| Kde              | Uživatel | Heslo                                  |
|------------------|----------|----------------------------------------|
| lokálně          | z `config/local.neon` | hash z `php bin/console app:hash-password` |
| server           | z `config/local.neon` na serveru | hash z `php bin/console app:hash-password` |

Ostatní se registrují na `/auth/register`. Registrace je jen žádost: přihlásit se jde, až ji admin schválí
(Administrace → Uživatelé) a vybere roli.

Přihlášení je vždy dvoufázové: heslo a kód z aplikace v telefonu. Uživatel si ho nastaví při prvním přihlášení (QR kód)
a dostane 8 záložních kódů. Když přijde o telefon i o ně, admin mu dá v seznamu uživatelů „Resetovat 2FA“. Hlavní admin
má klíč v configu (`totpSecret`), při ztrátě telefonu si vytvoří nový příkazem `app:totp-secret`.

---

## Technologie

- **Nette Application** (modulární architektura: Front & Admin)
- **Doctrine ORM** (Nettrine DBAL + ORM + Migrations)
- **Nette Database** (zachováno pro zpětnou kompatibilitu s datagridem)
- **Nette Security** (sessions uloženy v `/temp/sessions`)
- **Bootstrap 5** (včetně Bootstrap Icons)
- **Contributte Datagrid**

---

## Struktura projektu

```
├── app/
│   ├── Core/             # Router, Authenticator
│   ├── Entity/           # Doctrine entity třídy
│   ├── Helpers/          # Pomocné třídy (FormHelper)
│   ├── Models/           # Business logika (UserManager, LoginLogManager)
│   ├── Modules/
│   │   ├── Admin/        # Administrátorský modul
│   │   └── Front/        # Veřejný modul (login, registrace)
│   └── Bootstrap.php
├── bin/
│   └── console           # CLI entry point pro Doctrine příkazy
├── config/
│   ├── common.neon       # Hlavní konfigurace
│   └── services.neon     # Registrace služeb
├── migrations/           # Doctrine migrační soubory
├── www/                  # Web root (index.php)
├── temp/                 # Cache, sessions
└── log/                  # Tracy logy
```

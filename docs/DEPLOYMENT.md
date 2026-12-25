# Deployment guide

For the person who clones this project, sets up the database on another machine and puts it online.
Follow the parts in order. Commands are for Linux (Ubuntu); on Windows use the same `php artisan` commands.

**Never in git, ask the project owner for them if you need them:** `.env`, `APP_KEY`, database backups, uploaded files.

## 1. What you need

| Program | Version |
|---|---|
| PHP | 8.3 (8.2 at least) with `pdo_mysql mbstring openssl fileinfo gd intl sodium zip`, and OPcache |
| Composer | 2.x |
| MariaDB | 10.11 (this is what the project is tested on) |
| Node | 14 or newer, only to build the screens |
| Web server | Nginx or Apache, with an HTTPS certificate |

## 2. Get the code

```bash
git clone https://github.com/Bishal-code0731/rehab_management.git
cd rehab_management/backend
composer install --no-dev --optimize-autoloader
cp .env.example .env
```

## 3. Fill in `backend/.env`

Change these lines. Leave the rest as it is.

```ini
APP_ENV=production
APP_DEBUG=false
APP_URL=https://your-domain.com
FRONTEND_URL=https://your-domain.com/app
SANCTUM_STATEFUL_DOMAINS=your-domain.com
SESSION_SECURE_COOKIE=true
LOG_LEVEL=warning
DEV_FIXED_OTP=

DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=rms
DB_USERNAME=rms_migrate
DB_PASSWORD=(from part 4)
```

- `APP_KEY`: for a **new, empty system** run `php artisan key:generate`.
  For a **copy of an existing system**, paste the old `APP_KEY` instead. With another key, saved 2FA apps and
  email passwords cannot be read.
- `DEV_FIXED_OTP` must stay empty. (It is also ignored unless `APP_ENV=local`.)
- `TRUSTED_PROXIES`: only if a load balancer or proxy stands in front. Give its address.

## 4. Database

### 4.1 Create the database and its first user

As the database administrator (`sudo mariadb`), with a long random password of your own:

```sql
CREATE DATABASE rms CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'rms_migrate'@'localhost' IDENTIFIED BY 'LONG-RANDOM-PASSWORD';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW,
      TRIGGER, CREATE ROUTINE, ALTER ROUTINE, EVENT, EXECUTE, LOCK TABLES ON rms.* TO 'rms_migrate'@'localhost';
```

If the database is on **another machine**, replace `localhost` by the web server's address, add `REQUIRE SSL` at the end
of `CREATE USER`, and do part 4.4 first.

### 4.2 Fill it: choose ONE

**A. New, empty system (normal for going live):**

```bash
php artisan migrate --force
```

**B. Exact copy of an existing system** (all rehabs, patients, users, files):

On the old machine, in `backend/` (the folder must not exist yet and must be outside the project):

```bash
php artisan db:backup /safe/place/rms-copy
```

Move that folder to the new machine over an encrypted way (`scp`, or an encrypted disk), and send `APP_KEY` separately.
On the new machine, with an **empty** database and the old `APP_KEY` in `.env`:

```bash
php artisan db:restore /safe/place/rms-copy
```

The restore compares every row and file with the original and says so. It refuses a database that is not empty and a
wrong `APP_KEY`. Not copied on purpose: open sign-ins, cache and password reset links, so everybody signs in again.
If `mysqldump` or `mysql` is not found, add `--bin=` with its folder (XAMPP: `--bin=C:\xampp\mysql\bin`).

A copy brings **all** its accounts, test accounts included. Never go live with a copy of the development database.

### 4.3 Give the website a user with fewer rights

```bash
php artisan db:roles /root/roles.sql          # database on the same machine: add --no-tls
```

Open the file, run the `rms_app` and `rms_backup` parts as the database administrator, put the `rms_app` password in
`.env` (`DB_USERNAME=rms_app`), then **delete the file**.

| User | Used for | Can do |
|---|---|---|
| `rms_app` | the website, every day | Read and write rows. Cannot change tables. Cannot change or delete charges, payments or the audit log |
| `rms_migrate` | updates, restore | Change tables. Only in `.env` while you run the command |
| `rms_backup` | backups | Read only |

After an update that adds tables, run `db:roles` again with `--grants-only`.

### 4.4 Encrypted connection (TLS)

Needed when website and database are on different machines. Managed databases give you a CA file; then only the last step
is yours. On your own MariaDB, in the `[mysqld]` part of its settings:

```ini
ssl_cert = /etc/mysql/tls/server.pem
ssl_key  = /etc/mysql/tls/server.key
tls_version = TLSv1.2,TLSv1.3
require_secure_transport = ON
```

The certificate must contain the name or address you write in `DB_HOST`. Then in the website's `.env`:

```ini
MYSQL_ATTR_SSL_CA=/etc/mysql/tls/ca.pem
```

The website then refuses a server whose certificate is not signed by that CA. Allow the database port (3306) in the
firewall **only** from the web server, never from the internet.

### 4.5 About row-level security (RLS)

MariaDB and MySQL do not have RLS (PostgreSQL does). Here the application separates the rehabs: every query of a signed-in
rehab user is limited to that rehab, and the tests in `backend/tests` check that one rehab cannot reach another's data.
So somebody with a **direct** database login sees all rehabs. Give those logins to as few people as possible.

## 5. Build the screens

```bash
cd ../frontend
npm ci
npm run build        # writes to backend/public/app
```

No Node on the server? Build on another computer and copy `backend/public/app`.

## 6. Web server

The public folder is **`backend/public`**, never the project folder. The rest must not be reachable. Nginx:

```nginx
server {
    listen 443 ssl;
    server_name your-domain.com;
    ssl_certificate     /etc/letsencrypt/live/your-domain.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/your-domain.com/privkey.pem;
    root /var/www/rehab_management/backend/public;
    index index.php;
    client_max_body_size 110m;
    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }
    location ~ /\.(?!well-known) { deny all; }
}
server { listen 80; server_name your-domain.com; return 301 https://$host$request_uri; }
```

Then, in `backend/`:

```bash
sudo chown -R www-data:www-data storage bootstrap/cache
chmod 600 .env && sudo chown www-data .env
php artisan config:cache && php artisan route:cache && php artisan view:cache
```

Run `php artisan config:cache` again after **every** change in `.env`. In `php.ini`: `opcache.enable=1`,
`upload_max_filesize=12M`, `post_max_size=110M` (up to 10 files of 10 MB at once), `expose_php=Off`.

Daily tasks, with `sudo crontab -u www-data -e`:

```cron
* * * * * cd /var/www/rehab_management/backend && php artisan schedule:run >> /dev/null 2>&1
```

## 7. Create the administrators

**Platform owner** (the person who runs the website), in `backend/`:

```bash
php artisan platform:create-admin
```

1. Type the full name, email and password (9+ characters with upper and lower case, number and symbol). Typing the
   password shows nothing; that is normal.
2. Open `https://your-domain.com`, sign in.
3. Scan the QR code with Google Authenticator, Microsoft Authenticator or Authy and enter the 6 digits.
4. Save the 8 recovery codes. Each works once if the phone is lost.
5. Optional: My account → permanent 6-digit code.

**Admin of a rehab** (no commands needed): sign in as platform owner → **Rehabs** → **Add rehab** → fill in the rehab and
its first administrator with a temporary password. At the first sign-in the admin chooses their own password and sets up
2FA. The owner can set a permanent code or reset the admin on the rehab's page.

**Staff**: the rehab's admin adds them under **Staff** and picks a role. Staff sign in with email and password only.

**Somebody is locked out**

| Who | Way back |
|---|---|
| Staff | Their rehab admin sets a new password on the Staff page |
| Rehab admin | Platform owner: the rehab's page → reset |
| Platform owner | On the server: `php artisan platform:reset-admin --email=their@email` |

## 8. Check before you tell anyone

- [ ] `https://your-domain.com` opens; `http://` goes to `https://`
- [ ] `https://your-domain.com/.env` shows the app or an error page, never the settings
- [ ] A wrong page shows a short error, no code (`APP_DEBUG=false`)
- [ ] Sign-in with 2FA works, and the code `111111` is refused
- [ ] No test accounts: Rehabs and Staff show only real people. `DevSeeder` was never run here
- [ ] Register one test patient with a photo, open it, delete it
- [ ] Settings → email: the test email arrives
- [ ] A backup was made **and restored** once on another machine

## 9. Backups

Every night, as a user that only administrators can use. Give the read-only user for this one command:

```bash
DB_USERNAME=rms_backup DB_PASSWORD='...' php artisan db:backup /backups/rms-$(date +%F)
```

This does not work while the settings are cached (`config:cache`), because `.env` values are then fixed. In that case add
`APP_CONFIG_CACHE=bootstrap/cache/none.php` in front. Encrypt the folder, keep a copy on another machine, and store `APP_KEY`
somewhere else.

## 10. Updating later

```bash
cd backend
php artisan down
DB_USERNAME=rms_backup DB_PASSWORD='...' APP_CONFIG_CACHE=bootstrap/cache/none.php php artisan db:backup /backups/before-update
git pull && composer install --no-dev --optimize-autoloader
DB_USERNAME=rms_migrate DB_PASSWORD='...' APP_CONFIG_CACHE=bootstrap/cache/none.php php artisan migrate --force
cd ../frontend && npm ci && npm run build && cd ../backend
php artisan config:cache && php artisan route:cache && php artisan up
```

## 11. More than one web server

Sign-ins, cache, rate limits and duplicate protection are in the database, so any server can answer any request. All servers
need the same `APP_KEY`, the same database, a **shared** `backend/storage/app/private` folder, and `TRUSTED_PROXIES` set to
the load balancer. The daily task (part 6) runs on one server only.

## 12. When something is wrong

| You see | Do |
|---|---|
| "Your login session expired" at once | `APP_URL`/`SANCTUM_STATEFUL_DOMAINS` is not the address in the browser, or `SESSION_SECURE_COOKIE=true` without HTTPS |
| Error 500 | Read `backend/storage/logs/laravel.log` |
| "Cannot connect to MySQL using SSL" | Wrong CA file, or `DB_HOST` is not a name in the certificate |
| "command denied to user rms_app" after an update | `php artisan db:roles` with `--grants-only` |
| 2FA codes never fit | The phone's or server's clock is wrong. Turn on automatic time |
| Old settings stay | `php artisan config:cache` |

Tests (developer machine only, needs an empty database `rms_test`): `vendor/bin/phpunit` in `backend/`.

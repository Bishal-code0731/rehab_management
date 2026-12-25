# Rehabilitation Management System

Multi-rehab web app. A platform owner creates rehabs; each rehab's staff see only their own rehab's data, and only the
sections their role allows.

- `backend/`: Laravel 12 API (PHP 8.3), Sanctum cookie sign-in, roles per rehab, MariaDB.
- `frontend/`: Vue 3, PrimeVue and Tailwind (Vite 4, works on Node 14).

## Documents

- [Deployment guide](docs/DEPLOYMENT.md): put it online, set up or copy the database, create administrators, backups.
- [Setup guide in Roman Nepali](docs/SETUP_GUIDE_NEPALI.md): how the app works and how to run it on your own computer.

## Run on your own computer

Needs PHP 8.3, Composer, Node 14+ and MariaDB with two empty databases, `rms` and `rms_test` (for the tests).

```bash
cd backend
composer install
cp .env.example .env            # then set DB_PORT, DB_USERNAME, DB_PASSWORD
php artisan key:generate
php artisan migrate
php artisan platform:create-admin
php artisan serve --host=127.0.0.1 --port=8000
```

In a second terminal:

```bash
cd frontend
npm ci
npm run dev
```

Open http://127.0.0.1:5173 (not `localhost`, so the sign-in cookie matches).

## Commands

| Command (in `backend/`) | Does |
|---|---|
| `php artisan platform:create-admin` | Creates a platform owner |
| `php artisan platform:reset-admin` | Lets a locked-out platform owner back in |
| `php artisan db:backup FOLDER` / `db:restore FOLDER` | Full, checked copy of the system |
| `php artisan db:roles FILE` | SQL for database users with only the rights they need |
| `vendor/bin/phpunit` | Tests |

Never commit `.env`, database dumps or backup folders.

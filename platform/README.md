# AI Sales System — platform

Laravel 13 + Vue merchant platform. Repo rules: [AGENTS.md](../AGENTS.md). State: [CURRENT_STATE.md](../CURRENT_STATE.md).

Run: composer install, cp .env.example .env, php artisan key:generate, php artisan migrate, npm install, npm run build, php artisan serve.

v1 is what `main` holds. v2 is **unreleased**.

v2 also needs two processes beside the web server: `php artisan queue:work` (messages in and out, AI turns) and `php artisan schedule:work` (on a server: `php artisan schedule:run` from cron every minute).

## Two versions, one at a time

`APP_LEGACY_V1` chooses the version. Each version needs its own database.

| | `false` (default): v2 | `true`: v1, kept for reference |
|---|---|---|
| Routes | `routes/web.php` + `routes/merchant.php` | `routes/web.php` + `routes/legacy.php` |
| Migrations | `database/migrations/` + `platform/` | `database/migrations/` + `legacy/` |
| Tests | `vendor/bin/phpunit -c phpunit.platform.xml` | `vendor/bin/phpunit` |

- An existing v1 installation must set `APP_LEGACY_V1=true`.
- After changing it, run `php artisan optimize:clear`, because cached routes and config keep the old version.
- `migrate`, `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback` and `db:wipe` stop before changing anything when the database holds the other version's tables.
- The v2 tests need MySQL 8.4 or MariaDB 10.11 and a user who may create databases. Select the server with `DB_HOST` and `DB_PORT`.

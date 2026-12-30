# Installation

For the current release candidate, also read [the release notes](RELEASE-1.0.0-rc.1.md).
Historical `UPGRADE-M*` documents describe earlier milestone changes, not a complete current installation.

## Requirements

- PHP 8.4.1 or later within PHP 8.x, Composer 2, MariaDB 10.11+, and Redis.
- PHP extensions: bcmath, ctype, curl, dom, fileinfo, intl, mbstring, memcached,
  openssl, pdo_mysql, tokenizer, xml, and zip. Use phpredis for the default Redis client.
- GD with WebP support or ImageMagick with WebP support for gallery processing.
- Memcached when `CACHE_STORE=memcached` (the example default); alternatively configure
  `CACHE_STORE=redis`. Configuration, resource availability, and sessions already default to Redis.
- A web server with PHP-FPM, TLS, a scheduler, and supervised queue workers.
- Node.js 22+ is needed for JavaScript tests; this repository has no npm build step.

## New installation

Check out the approved release commit. Point the web server document root at `public/`.
Give the application user write access to `storage/` and `bootstrap/cache/`.

```bash
cp .env.example .env
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
php artisan key:generate
```

Generate the key only on a **new** installation. Existing installations must retain their
`APP_KEY`, which protects stored credentials and other encrypted data.

Create a dedicated application database and a user with access only to that database.
Configure `DB_*`, `APP_URL`, `APP_ENV=production`, `APP_DEBUG=false`, Redis, and
transactional mail in `.env`. Configure provider credentials for the integrations you use.
Load MariaDB timezone tables with an administrative database account:

```bash
mariadb-tzinfo-to-sql /usr/share/zoneinfo | mariadb -u root -p mysql
php artisan migrate --force
php artisan storage:link
php artisan app:timezone-health
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

Private contracts live under `storage/app/private` and must not be exposed by the web server.
Public images use `storage/app/public` through the storage symlink. There are no default
login credentials; use `/register` to create an account.

## Scheduler and queues

Run the scheduler every minute as the application user, from the application root:

```cron
* * * * * cd /absolute/path/to/application && /absolute/path/to/php artisan schedule:run >> /absolute/path/to/application/storage/logs/scheduler.log 2>&1
```

In ISPConfig, use the site's document-root placeholder as appropriate and the actual PHP
8.4 executable (for example `php84`). Rotate the scheduler log.

Keep a supervised worker running for all configured queues. With the default queue names:

```bash
php artisan queue:work redis --queue=default,notifications,integrations --sleep=1 --tries=3 --timeout=120
```

The worker timeout must remain below `REDIS_QUEUE_RETRY_AFTER` (default 180 seconds).
Use a supervisor/systemd restart policy. Check `php artisan queue:failed` and verify a
real test booking delivers email and reaches the connected calendar.

## Upgrading an existing installation

1. Record the deployed commit. Back up the database, uploaded files, and `.env`/`APP_KEY`.
   Verify restoration in an isolated environment before relying on the backup.
2. Use a maintenance window or your established deployment procedure. Pause scheduled
   work and gracefully stop queue workers before applying code/schema changes.
3. Check out the approved commit. Preserve `.env` and merge any needed new settings.
4. Run:

   ```bash
   composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
   php artisan migrate --force
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```

5. Restart PHP-FPM/the relevant PHP service to invalidate OPcache. Restart supervised
   queue workers and resume the scheduler. If workers stayed running during an atomic
   deployment, `php artisan queue:restart` requests a graceful restart; the supervisor
   must start them again.
6. Check an existing booking, a new booking, payment review, resource confirmation,
   customer email, and calendar sync before ending maintenance.

Do not run the test suite against the application database. Follow [TESTING.md](TESTING.md)
for a separate disposable database and Redis instance. Do not use `migrate:fresh`,
`migrate:reset`, or a blanket migration rollback on production. Restore a matched
code/database/files backup if a schema-changing deployment must be reversed.

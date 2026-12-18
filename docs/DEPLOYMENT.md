# Deployment (without Docker)

Target: one Linux server (Ubuntu 24.04 LTS or similar) to start, with the database optionally on a second host. Everything runs as an unprivileged `autodiag` user behind nginx with HTTPS. Configuration files are in [`deploy/`](../deploy) and scripts in [`scripts/`](../scripts).

## Components

| Component | Runs as | Config |
| --- | --- | --- |
| nginx (TLS, static, reverse proxy) | system service | `deploy/nginx/auto-diag-erp.conf` |
| php-fpm 8.5 (Laravel API) | pool user `autodiag` | `deploy/php/99-auto-diag-erp.ini` |
| Next.js (`next start` on 127.0.0.1:3000) | supervisor | `deploy/supervisor/auto-diag-erp.conf` |
| Queue workers (`queue:work`, 2 processes) | supervisor | `deploy/supervisor/auto-diag-erp.conf` |
| Scheduler (`schedule:run` every minute) + nightly backup | cron | `deploy/cron/auto-diag-erp` |
| MySQL 8.4 LTS | system service | `deploy/mysql/auto-diag-erp.cnf`, `deploy/mysql/create-database.sql` |

Host names: the web app and the API must share a registrable domain so the session cookie is first-party, e.g. `app.autodiag.lk` and `api.autodiag.lk`.

## First installation

1. **Packages**: nginx, php8.5-fpm with `mysql mbstring intl xml curl zip bcmath gd fileinfo opcache sodium`, Composer 2, Node 24 + pnpm (corepack), MySQL 8.4, supervisor, certbot.
2. **User and directories**:

   ```bash
   sudo adduser --system --group --home /srv/auto-diag-erp autodiag
   sudo -u autodiag mkdir -p /srv/auto-diag-erp/{releases,shared/storage}
   sudo mkdir -p /var/log/auto-diag-erp /var/backups/auto-diag-erp
   sudo chown autodiag: /var/log/auto-diag-erp /var/backups/auto-diag-erp
   ```

   Create the storage skeleton once: `shared/storage/{app/private,framework/{cache/data,sessions,views},logs}`.
3. **Database**: apply `deploy/mysql/auto-diag-erp.cnf`, then run `deploy/mysql/create-database.sql` after replacing every `CHANGE_ME` with generated secrets. Store them in the password manager.
4. **Audit triggers** (binary logging is on): for the first migration run, `SET GLOBAL log_bin_trust_function_creators = 1;` and set it back to `0` afterwards, or set `AUDIT_DB_TRIGGERS=false` and let a DBA run `backend/database/sql/audit_immutability.sql`. Never grant `SUPER` to the application user.
5. **Backend environment** `/srv/auto-diag-erp/shared/backend.env` (mode `600`, owner `autodiag`), starting from `backend/.env.example`:

   ```dotenv
   APP_ENV=production
   APP_DEBUG=false
   APP_KEY=            # php artisan key:generate --show, store in the password manager
   APP_URL=https://api.autodiag.lk
   FRONTEND_URL=https://app.autodiag.lk
   TRUSTED_PROXIES=127.0.0.1
   LOG_STACK=json
   LOG_LEVEL=info
   DB_USERNAME=auto_diag
   DB_PASSWORD=...
   SESSION_DOMAIN=.autodiag.lk
   SESSION_SECURE_COOKIE=true
   SANCTUM_STATEFUL_DOMAINS=app.autodiag.lk
   CORS_ALLOWED_ORIGINS=https://app.autodiag.lk
   MAIL_MAILER=smtp     # plus host, port, credentials, from-address
   ```

   Leave `SEED_DEMO_PASSWORD` unset; demo users cannot be seeded in production.
6. **Frontend environment** `/srv/auto-diag-erp/shared/frontend.env`:

   ```dotenv
   NEXT_PUBLIC_API_URL=https://api.autodiag.lk
   NEXT_PUBLIC_SESSION_COOKIE=auto_diag_session
   ```

   `NEXT_PUBLIC_*` values are compiled into the build: rebuild after changing them.
7. **php-fpm pool**: a dedicated pool `auto-diag` running as `autodiag`, listening on `/run/php/php8.5-fpm-auto-diag.sock`, `pm = dynamic` sized to memory (roughly 60 MB per child). Copy `deploy/php/99-auto-diag-erp.ini` into the PHP `conf.d` directories.
8. **nginx + TLS**: copy `deploy/nginx/auto-diag-erp.conf`, replace host names, obtain certificates with certbot, `nginx -t && systemctl reload nginx`.
9. **First deploy**: `REPO_URL=... MIGRATE_DB_USERNAME=auto_diag_migrate MIGRATE_DB_PASSWORD=... scripts/deploy.sh main`.
10. **Seed the foundation** (organisation, head office, roles, document sequences) once:

    ```bash
    cd /srv/auto-diag-erp/current/backend
    php artisan db:seed --class=FoundationSeeder --force
    php artisan erp:create-super-admin --email=owner@autodiag.lk --name="Owner Name"
    ```

    **Upgrading an existing installation to Stage 1 (master data):** after `scripts/deploy.sh` has run the migrations, run `php artisan db:seed --class=FoundationSeeder --force` once more. It is additive: it adds the standard units of measure that are missing and re-syncs the Admin role with the full permission catalogue. Other existing system roles (Manager, Cashier, Sales Representative...) keep their current permissions so local customisations are not overwritten; grant them the Stage 1 permissions listed in [STAGE1_MASTER_DATA.md](STAGE1_MASTER_DATA.md) from the Roles screen. `erp:sync-permissions` (run by the deploy script) only registers permission names.

11. **Supervisor and cron**: copy the supervisor and cron files, `supervisorctl reread && supervisorctl update`.
12. **Backups**: create `~autodiag/.my-backup.cnf` (mode `600`) for the backup user, run `scripts/backup-database.sh` once, copy the output off-site, and **test a restore** with `scripts/restore-database.sh` into a scratch database.

## Routine deploy

`scripts/deploy.sh <tag>` does: fresh checkout into a new release directory, link shared `.env` and storage, `composer install --no-dev`, database backup, migrations with the migration account, permission sync, `php artisan optimize`, frontend install/build, atomic switch of the `current` symlink, php-fpm reload, `queue:restart`, frontend restart, readiness check, cleanup of old releases.

Rollback: point `current` back to the previous release directory and reload php-fpm / restart workers. Migrations are additive (see the database policy), so the previous release keeps working against the newer schema. Run `migrate:rollback` only if a migration itself is broken and the data impact is understood.

## Production checklist

- [ ] `APP_ENV=production`, `APP_DEBUG=false`, unique `APP_KEY` stored safely
- [ ] HTTPS on both hosts, HTTP redirects, HSTS, `SESSION_SECURE_COOKIE=true`
- [ ] `SESSION_DOMAIN`, `SANCTUM_STATEFUL_DOMAINS`, `CORS_ALLOWED_ORIGINS`, `FRONTEND_URL` match the real hosts
- [ ] `TRUSTED_PROXIES` set to the proxy addresses only
- [ ] App DB user has DML only; migration and backup users separate; no `SUPER` grants
- [ ] Audit triggers present (`SHOW TRIGGERS LIKE 'audit_logs'`) or the DBA script applied
- [ ] `expose_php = Off`, OPcache on, upload limits aligned (nginx 12 MB / PHP 10 MB / `FILES_MAX_SIZE_KB`)
- [ ] `storage/app/private` not reachable from the web (only `backend/public` is the document root)
- [ ] Queue workers and scheduler running (`supervisorctl status`, `php artisan schedule:list`)
- [ ] Mail delivery works (password reset email)
- [ ] First Super Admin created with a strong password; no demo users exist
- [ ] Backups scheduled, copied off-site, restore tested
- [ ] Logs shipped/rotated; alerts on 5xx rate, lockout spikes, failed jobs, backup failure
- [ ] `composer audit` and `pnpm audit --prod` clean or triaged
- [ ] `/api/v1/health/ready` monitored externally

## Operations

| Task | Command |
| --- | --- |
| Maintenance mode | `php artisan down --retry=60` / `php artisan up` |
| Failed jobs | `php artisan queue:failed`, `queue:retry <id>` |
| Re-sync permissions after deploy | `php artisan erp:sync-permissions` (`--remove-stale` to delete permissions no longer in code) |
| Create document sequences added by a release (e.g. Stage 2.1: OPS, ADJ, TRF, REV) for the seeded organisation | `php artisan db:seed --class=FoundationSeeder --force` (idempotent; it covers the seeded organisation only, and a missing sequence makes posting fail with `SEQUENCE_NOT_CONFIGURED`) |
| Check stock balances against the ledger (also scheduled daily 02:30) | `php artisan erp:inventory-reconcile` (exit code 1 and an error log entry when anything differs) |
| Clear caches after env change | `php artisan optimize:clear && php artisan optimize` |
| Readiness | `curl https://api.autodiag.lk/api/v1/health/ready` |

## Moving to Redis later

Install Redis (bind to localhost, password set), then change `CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`, optionally `SESSION_DRIVER=redis`. Note: session listing and revocation in the profile screen read the `sessions` table, so keep `SESSION_DRIVER=database` unless that feature is reimplemented for Redis.

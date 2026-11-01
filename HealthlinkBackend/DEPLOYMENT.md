# HealthLink Backend - Production Deployment

**Live API:** https://healthlink.devokss.online
**Health check:** https://healthlink.devokss.online/up
**VPS:** `76.13.220.161` (Ubuntu 24.04, shared with LabSync, Hulagway, LuxMap)
**Server app root:** `/var/www/healthlink` (Laravel 12, PHP 8.3-fpm)
**Database:** `healthlink_new` (MySQL 8, user `healthlink_user`)

> **Last deployment:** 2026-11-01. Backend updated from `HEAD` and
> `healthlink_new` rebuilt with `migrate:fresh --seed`. See
> [2026-11-01 rebuild](#2026-11-01-rebuild-completed).

> This backend is a rewrite of the legacy HealthLink app. It does **not** use the
> legacy `healthlink` database. The old code and database were preserved on
> 2026-10-26 (see Backups) and are not migrated automatically.

## Topology (one line)

Internet -> LabSync Docker nginx `web` (80/443, TLS cert `certs/healthlink/`)
-> `proxy_pass http://172.18.0.1:8092` -> host nginx
`/etc/nginx/sites-available/healthlink` -> `/var/www/healthlink/public`
-> php8.3-fpm.

Sibling projects that must not be touched: LabSync, Hulagway, LuxMap.

## Config files (local <-> VPS)

| Purpose | Local repo | VPS location |
|---|---|---|
| Backend source | `HealthlinkBackend/` | `/var/www/healthlink` |
| Env template | `HealthlinkBackend/.env.example` (dev) | `/var/www/healthlink/.env` (never in git) |
| Host nginx vhost (:8092) | - | `/etc/nginx/sites-available/healthlink` |
| Public TLS vhost (proxy) | LabSync repo copy | `/opt/labsync/.docker/nginx/conf.d/30-healthlink.conf` |
| TLS cert | - | `/etc/letsencrypt/live/healthlink.devokss.online/` synced to `/opt/labsync/certs/healthlink/` |
| Queue worker | - | `/etc/systemd/system/healthlink-queue.service` |
| Backups (2026-10-26) | - | `/var/backups/healthlink/20261026/`, `/var/www/healthlink.bak-20261026` |

## Hard rules

1. **Only touch HealthLink.** Do not edit the LabSync Docker proxy, other
   vhosts, other databases, or the shared certbot hook.
2. **The new API prefix is `/api`** (`/api/login`, `/api/dashboard`, ...).
   The legacy app used `/api/v1/*`; do not test the wrong routes.
3. **Never point this app at the legacy `healthlink` DB.** The schemas are
   incompatible. Keep `DB_DATABASE=healthlink_new`.
4. **Never run `certbot --nginx`.** Certificates are webroot-issued through
   LabSync and synced by
   `/etc/letsencrypt/renewal-hooks/deploy/devokss-sync-certs.sh`.
5. **Any `.env` change requires `php artisan config:cache` afterwards**, and the
   cache must be rebuilt **after** the code is in its final path: config caches
   embed absolute paths (building in a staging directory and then renaming it
   without rebuilding causes 500s on every request that logs).
6. **Keep `healthlink-queue.service` running.** Queued report generation
   (`POST /api/reports/queue`) writes files and notifications from the worker.
7. **Host nginx must start after Docker.** It binds `172.18.0.1:8092`; the
   drop-in `/etc/systemd/system/nginx.service.d/10-after-docker.conf` handles
   the boot race. Do not remove it.
8. **Deploy to a staging directory and swap.** Do not run `composer`/`npm`
   directly over the live directory.

## First deploy (completed 2026-10-26)

What was done, for reference:

1. Backed up the old app and DB.
2. Created `healthlink_new` and granted `healthlink_user` access.
3. Uploaded a `git archive` of this folder and installed it in
   `/var/www/healthlink` (staged in `/var/www/healthlink-new`, then swapped).
4. Created `.env` from the production template, generated `APP_KEY`, ran
   migrations and `db:seed` (roles, Tangub City clusters/barangays, `admin`).
5. Rebuilt caches in the final path, reloaded php8.3-fpm.
6. Installed and started `healthlink-queue.service`.

The legacy app is preserved at `/var/www/healthlink.bak-20261026` and its DB
`healthlink` is untouched. The first-deploy admin login is `admin`; its
password was set during deployment and must be changed in the UI immediately.

## Update / redeploy

The VPS is **not** a git checkout (the `healthlink_new` GitHub repo is private,
and the previous deployment was copied manually). Package from the local
monorepo and upload.

On Windows (from `D:\2026 FREELANCE\NEW-ESLIT`):

```powershell
git archive --format=tar.gz -o $env:TEMP\healthlink-backend.tar.gz HEAD HealthlinkBackend
scp -i $env:USERPROFILE\.ssh\github_actions_deploy `
    $env:TEMP\healthlink-backend.tar.gz root@76.13.220.161:/tmp/
```

On the VPS:

```bash
set -euo pipefail
APP=/var/www/healthlink

rm -rf /var/www/healthlink-new
mkdir -p /var/www/healthlink-new
tar -xzf /tmp/healthlink-backend.tar.gz -C /var/www/healthlink-new --strip-components=1

# The repo accidentally tracks a local SQLite file; never deploy it
rm -f /var/www/healthlink-new/healthlink

# Reuse the production env (first deploy only: create it from the template).
# PHP-FPM must be able to read it: the live file is root:www-data 640, while a
# plain cp creates root:root 640 and makes artisan fall back to SQLite.
cp "$APP/.env" /var/www/healthlink-new/.env
chown root:www-data /var/www/healthlink-new/.env
chmod 640 /var/www/healthlink-new/.env

cd /var/www/healthlink-new
composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist
npm install --no-audit --fund=false
npm run build
php artisan migrate --force

mkdir -p storage/framework/cache/data storage/framework/sessions \
         storage/framework/views storage/logs storage/app/public
chown -R www-data:www-data storage bootstrap/cache
chmod -R ug+rwX storage bootstrap/cache

# Swap (keep the previous release for rollback)
PREV=/var/www/healthlink.prev-$(date +%Y%m%d%H%M%S)
mv /var/www/healthlink "$PREV"
mv /var/www/healthlink-new /var/www/healthlink
ln -sfn ../storage/app/public /var/www/healthlink/public/storage
chown root:www-data /var/www/healthlink/.env
chmod 640 /var/www/healthlink/.env

cd /var/www/healthlink
sudo -u www-data php artisan optimize:clear
sudo -u www-data php artisan config:cache
sudo -u www-data php artisan route:cache
sudo -u www-data php artisan view:cache

systemctl reload php8.3-fpm
systemctl restart healthlink-queue
```

Notes:

- Run `db:seed` only on a fresh database. On an existing database the seeders
  are mostly idempotent, but do not reseed blindly in production.
- `storage:link --relative` needs `symfony/filesystem`, which is not installed
  with `--no-dev`; the manual relative symlink above is equivalent and survives
  directory renames.
- Build `config:cache` **after** the swap, never before.
- `.env` must be readable by `www-data`. If it is not, `config:show` reports
  `database.default = sqlite` and `optimize:clear` fails on `cache:clear` with
  `database/database.sqlite does not exist`. A stale `config.php` can hide this
  until the cache is cleared.
- Migration history is consolidated: the old `000007_family_head_per_family`
  and `000008_family_head_is_head_flag` migrations are folded into the current
  schema and no longer exist in the repo. Always rebuild from the current code,
  which ends at `2026_10_31_000014_create_submission_snapshots_table`.

## Rebuild the schema from scratch (destructive)

`migrate:fresh` drops every table in `healthlink_new`, re-runs all migrations,
and reseeds roles, clusters, barangays, reference data, and the `admin` user.
All households, members, submissions, notifications, and tokens are lost.

Always back up first, and keep the app online with maintenance mode:

```bash
TS=$(date +%Y%m%d%H%M%S)
export MYSQL_PWD='<from /var/www/healthlink/.env>'
mysqldump -h127.0.0.1 -uhealthlink_user --single-transaction --quick \
  --no-tablespaces --set-gtid-purged=OFF healthlink_new \
  | gzip > /var/backups/healthlink/healthlink_new-pre-rebuild-$TS.sql.gz
tar -czf /var/backups/healthlink/healthlink-code-$TS.tar.gz -C /var/www healthlink
cp /var/www/healthlink/.env /var/backups/healthlink/healthlink-env-$TS
chmod 600 /var/backups/healthlink/healthlink-env-$TS

systemctl stop healthlink-queue
cd /var/www/healthlink
sudo -u www-data php artisan down --retry=15
sudo -u www-data php artisan migrate:fresh --seed --force
sudo -u www-data php artisan up
systemctl start healthlink-queue
```

The seeder creates `admin` with the development password. Either preserve the
existing hash before the drop and restore it after seeding, or reset it
immediately and verify `POST /api/login` returns 200.

A pre-rebuild dump from 2026-10-26 is at
`/var/backups/healthlink/20261026/healthlink_new-pre-rebuild-20261026.sql.gz`.

## 2026-11-01 rebuild (completed)

The backend was redeployed from `HEAD` (clean working tree) and
`healthlink_new` was rebuilt from scratch.

1. Packaged `HealthlinkBackend` with `git archive`, uploaded to `/tmp`, and
   staged in `/var/www/healthlink-new`.
2. Ran `composer install --no-dev`, `npm install`, and `npm run build` in the
   staging directory.
3. Pre-validated every migration and the seeders against a scratch MySQL
   database (`healthlink_deploy_check`), then dropped the scratch database.
4. Stopped `healthlink-queue`, put the live app in maintenance mode, and backed
   up the database, current release, and `.env`.
5. Ran `php artisan migrate:fresh --seed --force` against `healthlink_new`.
6. Restored the previous admin password hash and email after seeding.
7. Swapped the release, rebuilt config/route/view caches, brought the app up,
   started the queue, and reloaded PHP-FPM.

Result: 1 admin user, 10 clusters, 55 barangays, 6 roles, and 29 tables
including `submission_snapshots`. Existing health data was intentionally
cleared. Sibling sites (LabSync, Hulagway, LuxMap) were verified at 200.

Backups:

- `/var/backups/healthlink/healthlink_new-pre-rebuild-20261101031926.sql.gz`
- `/var/backups/healthlink/healthlink-code-20261101031926.tar.gz`
- `/var/backups/healthlink/healthlink-env-20261101031926`

Previous release: `/var/www/healthlink.prev-20261101031926`.

During this rebuild a copied `.env` ended up `root:root 640`. The stale config
cache initially masked it; after `config:clear`, artisan fell back to SQLite and
`cache:clear` failed. Fixing it to `root:www-data 640` resolved the issue. The
redeploy steps above now set the ownership explicitly.

## Rollback

```bash
cd /
mv /var/www/healthlink /var/www/healthlink.failed-$(date +%Y%m%d%H%M%S)
mv /var/www/healthlink.prev-YYYYMMDDHHMMSS /var/www/healthlink
systemctl reload php8.3-fpm
systemctl restart healthlink-queue
```

List `/var/www/healthlink.prev-*` and use the newest one that was live before
the failed deploy.

For the 2026-10-26 first deploy, the pre-rewrite app is
`/var/www/healthlink.bak-20261026` (legacy code, legacy `healthlink` DB).
Database backup of the old app:
`/var/backups/healthlink/20261026/healthlink-db.sql.gz`.

## Verify after any change

```bash
curl -s -o /dev/null -w '%{http_code}\n' https://healthlink.devokss.online/up    # 200
curl -s -o /dev/null -w '%{http_code}\n' https://healthlink.devokss.online/      # 200

curl -sk -X POST https://healthlink.devokss.online/api/login \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -d '{"username":"admin","password":"<password>"}'                              # 200 + token

# siblings must stay 200
curl -sk -o /dev/null -w '%{http_code} labsync\n'   https://labsync.devokss.online/login
curl -sk -o /dev/null -w '%{http_code} hulagway\n'  https://hulagway.devokss.online/
curl -sk -o /dev/null -w '%{http_code} luxmap\n'    https://luxmap.devokss.online/login

systemctl is-active healthlink-queue
journalctl -u healthlink-queue -n 30 --no-pager
tail -n 50 /var/www/healthlink/storage/logs/laravel.log
```

## Environment (production)

See `/var/www/healthlink/.env`. Required values:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://healthlink.devokss.online
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=healthlink_new
DB_USERNAME=healthlink_user
DB_PASSWORD="<from /var/www/healthlink/.env>"
QUEUE_CONNECTION=database
CACHE_STORE=database
SESSION_DRIVER=database
LOG_LEVEL=warning
```

CORS is currently `allowed_origins => ['*']` in `config/cors.php` (bearer-token
auth, no cookies). If it is tightened later, add the deployed PWA origin.

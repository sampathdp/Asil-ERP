#!/usr/bin/env bash
# Auto Diag ERP - zero-downtime style deployment without Docker.
#
# Layout on the server:
#   /srv/auto-diag-erp/releases/<timestamp>   one checkout per release
#   /srv/auto-diag-erp/shared/backend.env     backend .env (secrets, mode 600)
#   /srv/auto-diag-erp/shared/frontend.env    frontend .env.production
#   /srv/auto-diag-erp/shared/storage         Laravel storage (private files!)
#   /srv/auto-diag-erp/current -> releases/<timestamp>
#
# Usage: scripts/deploy.sh <git-ref>
# Requires: git, php 8.5 + composer, node 24 + pnpm, supervisorctl, sudo rights
# to reload php-fpm. Migration credentials come from MIGRATE_DB_USERNAME /
# MIGRATE_DB_PASSWORD in the environment (never from the repository).
set -euo pipefail

REF="${1:?usage: deploy.sh <git-ref>}"
BASE=/srv/auto-diag-erp
REPO="${REPO_URL:?set REPO_URL}"
RELEASE="$BASE/releases/$(date -u +%Y%m%d%H%M%S)"
KEEP_RELEASES=5

echo "==> Checking out $REF into $RELEASE"
git clone --quiet --depth 1 --branch "$REF" "$REPO" "$RELEASE"

echo "==> Backend"
cd "$RELEASE/backend"
ln -sfn "$BASE/shared/backend.env" .env
rm -rf storage && ln -sfn "$BASE/shared/storage" storage
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-progress

echo "==> Database backup before migrating"
"$RELEASE/scripts/backup-database.sh"

echo "==> Migrations"
php artisan config:clear
DB_USERNAME="${MIGRATE_DB_USERNAME:?set MIGRATE_DB_USERNAME}" \
DB_PASSWORD="${MIGRATE_DB_PASSWORD:?set MIGRATE_DB_PASSWORD}" \
  php artisan migrate --force
php artisan erp:sync-permissions

echo "==> Caches"
php artisan optimize        # config, routes, events, views

echo "==> Frontend"
cd "$RELEASE/frontend"
ln -sfn "$BASE/shared/frontend.env" .env.production
pnpm install --frozen-lockfile
pnpm build
pnpm prune --prod

echo "==> Switching release"
ln -sfn "$RELEASE" "$BASE/current.tmp" && mv -Tf "$BASE/current.tmp" "$BASE/current"

sudo systemctl reload php8.5-fpm
cd "$BASE/current/backend" && php artisan queue:restart
sudo supervisorctl restart auto-diag-frontend

echo "==> Health check"
curl --fail --silent --show-error "${HEALTH_URL:-https://api.autodiag.example/api/v1/health/ready}" > /dev/null

echo "==> Removing old releases"
ls -1dt "$BASE"/releases/* | tail -n +$((KEEP_RELEASES + 1)) | xargs -r rm -rf

echo "Deployed $REF"

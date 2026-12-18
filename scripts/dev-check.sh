#!/usr/bin/env bash
# Runs every local quality gate: backend style, static analysis and tests,
# frontend types, lint, unit tests and production build.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"

echo "==> Backend"
cd "$ROOT/backend"
vendor/bin/pint --test
vendor/bin/phpstan analyse --memory-limit=1G --no-progress
php artisan test

echo "==> Frontend"
cd "$ROOT/frontend"
pnpm typecheck
pnpm lint
pnpm test
pnpm build

echo "All checks passed."

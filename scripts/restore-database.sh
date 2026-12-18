#!/usr/bin/env bash
# Restores a database dump made by backup-database.sh into a database.
# Restore into a NEW, empty database first and verify it before switching the
# application over. This script refuses to write into a database that has tables.
set -euo pipefail

DUMP="${1:?usage: restore-database.sh <db-dump.sql.gz> <target-database>}"
TARGET="${2:?usage: restore-database.sh <db-dump.sql.gz> <target-database>}"
OPTIONS_FILE="${MYSQL_OPTIONS_FILE:-$HOME/.my-restore.cnf}"

if ! [[ "$TARGET" =~ ^[A-Za-z0-9_]{1,64}$ ]]; then
  echo "Invalid database name: $TARGET" >&2
  exit 1
fi

TABLES="$(mysql --defaults-extra-file="$OPTIONS_FILE" -N -e \
  "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '$TARGET'")"
if [ "$TABLES" != "0" ]; then
  echo "Refusing to restore: database '$TARGET' is not empty ($TABLES tables)." >&2
  exit 1
fi

mysql --defaults-extra-file="$OPTIONS_FILE" -e \
  "CREATE DATABASE IF NOT EXISTS \`$TARGET\` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci"
gunzip -c "$DUMP" | mysql --defaults-extra-file="$OPTIONS_FILE" "$TARGET"

echo "Restored $DUMP into $TARGET. Verify row counts and run: php artisan migrate:status"

#!/usr/bin/env bash
# Consistent MySQL backup (InnoDB, no table locks) plus private file storage.
# Credentials are read from a MySQL option file, never from arguments:
#   ~/.my-backup.cnf  (mode 600)
#     [client]
#     user=auto_diag_backup
#     password=...
# Copy backups off the server (object storage / another site) and test restores.
set -euo pipefail

BACKUP_DIR="${BACKUP_DIR:-/var/backups/auto-diag-erp}"
DATABASE="${DB_DATABASE:-auto_diag_erp}"
RETENTION_DAYS="${RETENTION_DAYS:-14}"
OPTIONS_FILE="${MYSQL_OPTIONS_FILE:-$HOME/.my-backup.cnf}"
STORAGE_DIR="${STORAGE_DIR:-/srv/auto-diag-erp/shared/storage/app/private}"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"

umask 077
mkdir -p "$BACKUP_DIR"

mysqldump --defaults-extra-file="$OPTIONS_FILE" \
  --single-transaction --quick --routines --triggers --events \
  --set-gtid-purged=OFF --hex-blob --default-character-set=utf8mb4 \
  "$DATABASE" | gzip -9 > "$BACKUP_DIR/db-$DATABASE-$STAMP.sql.gz"

if [ -d "$STORAGE_DIR" ]; then
  tar -czf "$BACKUP_DIR/files-$STAMP.tar.gz" -C "$STORAGE_DIR" .
fi

sha256sum "$BACKUP_DIR"/*-"$STAMP".* > "$BACKUP_DIR/checksums-$STAMP.sha256"
find "$BACKUP_DIR" -type f -mtime +"$RETENTION_DAYS" -delete

echo "Backup $STAMP written to $BACKUP_DIR"

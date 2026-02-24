#!/usr/bin/env bash
set -euo pipefail

# Create pre-cutover SQL backups for target and legacy databases.
# Usage:
#   ./scripts/cutover-backup.sh /absolute/or/relative/output/dir

OUTPUT_DIR="${1:-./storage/backups}"
STAMP="$(date +%Y%m%d_%H%M%S)"

DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_USER="${DB_USERNAME:-root}"
DB_PASS="${DB_PASSWORD:-}"
DB_NAME="${DB_DATABASE:-}"

LEGACY_HOST="${LEGACY_DB_HOST:-$DB_HOST}"
LEGACY_PORT="${LEGACY_DB_PORT:-$DB_PORT}"
LEGACY_USER="${LEGACY_DB_USERNAME:-$DB_USER}"
LEGACY_PASS="${LEGACY_DB_PASSWORD:-$DB_PASS}"
LEGACY_NAME="${LEGACY_DB_DATABASE:-bleyd}"

if [[ -z "$DB_NAME" ]]; then
  echo "DB_DATABASE is required" >&2
  exit 1
fi

mkdir -p "$OUTPUT_DIR"

TARGET_OUT="$OUTPUT_DIR/target_${DB_NAME}_${STAMP}.sql"
LEGACY_OUT="$OUTPUT_DIR/legacy_${LEGACY_NAME}_${STAMP}.sql"

MYSQL_PWD="$DB_PASS" mysqldump \
  --host="$DB_HOST" \
  --port="$DB_PORT" \
  --user="$DB_USER" \
  --single-transaction \
  --routines \
  --triggers \
  --events \
  "$DB_NAME" > "$TARGET_OUT"

MYSQL_PWD="$LEGACY_PASS" mysqldump \
  --host="$LEGACY_HOST" \
  --port="$LEGACY_PORT" \
  --user="$LEGACY_USER" \
  --single-transaction \
  --routines \
  --triggers \
  --events \
  "$LEGACY_NAME" > "$LEGACY_OUT"

echo "Backups created:"
echo "- $TARGET_OUT"
echo "- $LEGACY_OUT"

#!/usr/bin/env bash
set -euo pipefail

# Restore target DB from a pre-cutover backup and print rollback actions.
# Usage:
#   ./scripts/rollback-cutover.sh --target-backup /path/to/target_backup.sql [--execute]

TARGET_BACKUP=""
EXECUTE=0

while [[ $# -gt 0 ]]; do
  case "$1" in
    --target-backup)
      TARGET_BACKUP="${2:-}"
      shift 2
      ;;
    --execute)
      EXECUTE=1
      shift
      ;;
    *)
      echo "Unknown argument: $1" >&2
      exit 1
      ;;
  esac
done

if [[ -z "$TARGET_BACKUP" ]]; then
  echo "--target-backup is required" >&2
  exit 1
fi

if [[ ! -f "$TARGET_BACKUP" ]]; then
  echo "Backup file not found: $TARGET_BACKUP" >&2
  exit 1
fi

DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_USER="${DB_USERNAME:-root}"
DB_PASS="${DB_PASSWORD:-}"
DB_NAME="${DB_DATABASE:-}"

if [[ -z "$DB_NAME" ]]; then
  echo "DB_DATABASE is required" >&2
  exit 1
fi

echo "Rollback checklist:"
echo "1. Route traffic back to legacy backend (or disable writes to new backend)."
echo "2. Restore target DB from pre-cutover backup."
echo "3. Re-run cutover validation after rollback stabilization."

echo
echo "Restore command:"
echo "MYSQL_PWD=*** mysql --host=$DB_HOST --port=$DB_PORT --user=$DB_USER $DB_NAME < $TARGET_BACKUP"

if [[ "$EXECUTE" -eq 1 ]]; then
  echo "Executing restore..."
  MYSQL_PWD="$DB_PASS" mysql \
    --host="$DB_HOST" \
    --port="$DB_PORT" \
    --user="$DB_USER" \
    "$DB_NAME" < "$TARGET_BACKUP"

  echo "Restore completed."
fi

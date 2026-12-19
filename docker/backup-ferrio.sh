#!/bin/bash

set -euo pipefail

BACKUP_DIR="/var/backups/mysql"
RCLONE_CONFIG="/root/.config/rclone/rclone.conf"
# Dead man's switch (healthchecks.io): one line, the check's ping URL. Root-only, not in the repo.
# The check alerts when a run reports failure or when no ping arrives at all (cron did not run).
HC_URL_FILE="/root/.config/backup-ferrio/healthcheck-url"

DATE="$(date +'%Y-%m-%d_%H-%M-%S')"
# database name -> Google Drive folder
declare -A REMOTE_DIRS=(
  ["application_uhc"]="gdrive:backups/ferrio"
  ["application_onepixel"]="gdrive:backups/onepixel"
)
# database name -> Compose "project/service" it lives in (absent = host MySQL). Resolved to the
# running container through Compose labels, so container naming changes do not matter.
declare -A COMPOSE_SERVICES=(
  ["application_uhc"]="ferrio-api/database"
)
DB_NAMES=("application_uhc" "application_onepixel")
FAILED=()

HC_URL=""
if [ -r "$HC_URL_FILE" ]; then
  HC_URL="$(tr -d '[:space:]' < "$HC_URL_FILE")"
else
  echo "[$(date)] WARNING: $HC_URL_FILE missing, nobody is told if this run fails"
fi

hc_ping() {
  # $1: "start", "fail" or an exit code (0 = success). Never lets a ping problem fail the backup.
  [ -n "$HC_URL" ] || return 0
  curl -fsS -m 10 --retry 5 -o /dev/null --data-raw "${2:-}" "$HC_URL/$1" \
    || echo "[$(date)] WARNING: healthcheck ping ($1) failed"
}

# Report the outcome however the script ends, including an unexpected set -e abort.
trap 'RC=$?; hc_ping "$RC" "exit $RC, failed databases: ${FAILED[*]:-none}"' EXIT
hc_ping start

mkdir -p "$BACKUP_DIR"

resolve_container() {
  local PROJECT="${1%/*}" SERVICE="${1#*/}" IDS
  IDS="$(docker ps -q \
    --filter "label=com.docker.compose.project=$PROJECT" \
    --filter "label=com.docker.compose.service=$SERVICE")"
  if [ "$(printf '%s' "$IDS" | grep -c .)" -ne 1 ]; then
    echo "[$(date)] ERROR: expected one running container for Compose $1, found: ${IDS:-none}" >&2
    return 1
  fi
  echo "$IDS"
}

backup_db() {
  local DB_NAME="$1"
  local REMOTE_DIR="${REMOTE_DIRS[$DB_NAME]}"
  local BACKUP_FILE="$BACKUP_DIR/${DB_NAME}_${DATE}.sql.gz"

  echo "[$(date)] Starting MySQL backup for database: $DB_NAME"

  local DUMP_OPTS="--single-transaction --routines --triggers --events --hex-blob --set-gtid-purged=OFF"
  local SERVICE="${COMPOSE_SERVICES[$DB_NAME]:-}"
  local CONTAINER

  if [ -n "$SERVICE" ]; then
    CONTAINER="$(resolve_container "$SERVICE")"
    # Database lives in a container: dump there as root, password from the container's env.
    docker exec "$CONTAINER" sh -c "exec mysqldump -uroot -p\"\$MYSQL_ROOT_PASSWORD\" $DUMP_OPTS \"\$1\"" sh "$DB_NAME" | gzip > "$BACKUP_FILE"
  else
    # shellcheck disable=SC2086
    mysqldump --defaults-extra-file=/root/.my.cnf $DUMP_OPTS "$DB_NAME" | gzip > "$BACKUP_FILE"
  fi

  # A non-empty file proves nothing (gzip of nothing is ~20 bytes); a finished mysqldump ends with
  # this comment line.
  if ! zcat "$BACKUP_FILE" | tail -n 1 | grep -q '^-- Dump completed'; then
    echo "[$(date)] ERROR: $BACKUP_FILE is incomplete (no 'Dump completed' line)" >&2
    rm -f "$BACKUP_FILE"
    return 1
  fi

  echo "[$(date)] Backup created: $BACKUP_FILE"

  echo "[$(date)] Uploading backup to Google Drive ($REMOTE_DIR)..."

  rclone \
    --config "$RCLONE_CONFIG" \
    copy "$BACKUP_FILE" "$REMOTE_DIR" \
    --log-level INFO

  echo "[$(date)] Upload finished."
}

for DB_NAME in "${DB_NAMES[@]}"; do
  # Run in a subshell so set -e aborts only this database, not the whole job.
  # Not inside `if`/`||`, because bash ignores set -e in those contexts.
  set +e
  ( set -e; backup_db "$DB_NAME" )
  RC=$?
  set -e
  if [ "$RC" -ne 0 ]; then
    echo "[$(date)] ERROR: backup of $DB_NAME failed (exit $RC)"
    FAILED+=("$DB_NAME")
  fi
done

echo "[$(date)] Removing local backups older than 14 days..."

find "$BACKUP_DIR" -type f -name "*.sql.gz" -mtime +14 -delete

echo "[$(date)] Removing remote backups older than 14 days..."

for REMOTE_DIR in "${REMOTE_DIRS[@]}"; do
  rclone \
    --config "$RCLONE_CONFIG" \
    delete "$REMOTE_DIR" \
    --min-age 14d \
    --include "*.sql.gz" \
    --log-level INFO
done

if [ "${#FAILED[@]}" -gt 0 ]; then
  echo "[$(date)] Backup job finished with errors: ${FAILED[*]}"
  exit 1
fi

echo "[$(date)] Backup job finished successfully."

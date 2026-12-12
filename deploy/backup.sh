#!/usr/bin/env bash
# ============================================================
# Production Backup Script (Database + Private File Storage)
# Schedule via cron: 0 2 * * * /var/www/project-workspace/deploy/backup.sh
#
# Order matters: the storage archive is taken FIRST, the database dump SECOND.
# Payload files are write-once, so every payload the dump refers to already
# existed when the archive was taken (a file purged in between would otherwise
# be in the dump but missing from the archive). Payloads uploaded between the
# two steps end up in neither the dump's rows nor the archive, which is
# consistent; payloads deleted in between are harmless extra files (see
# `php bin/verify-storage.php` after a restore).
# ============================================================
set -euo pipefail
umask 077

APP_DIR="${APP_DIR:-/var/www/project-workspace}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/project-workspace}"
RETENTION_DAYS="${RETENTION_DAYS:-14}"
TIMESTAMP="$(date +%Y%m%d_%H%M%S)"

mkdir -p "${BACKUP_DIR}"
chmod 700 "${BACKUP_DIR}"

ENV_FILE="${APP_DIR}/.env"
if [ ! -f "${ENV_FILE}" ]; then
    echo "ERROR: ${ENV_FILE} not found" >&2
    exit 1
fi

# Read single keys from .env without executing it as shell code.
env_value() {
    local line
    line="$(grep -E "^[[:space:]]*$1=" "${ENV_FILE}" | tail -n 1 || true)"
    line="${line#*=}"
    line="${line%$'\r'}"
    # strip one pair of surrounding quotes
    if [[ "${line}" =~ ^\"(.*)\"$ ]] || [[ "${line}" =~ ^\'(.*)\'$ ]]; then
        line="${BASH_REMATCH[1]}"
    fi
    printf '%s' "${line}"
}

DB_HOST="$(env_value DB_HOST)";  DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="$(env_value DB_PORT)";  DB_PORT="${DB_PORT:-3306}"
DB_NAME="$(env_value DB_NAME)"
DB_USER="$(env_value DB_USER)"
DB_PASS="$(env_value DB_PASS)"
STORAGE_DIR="$(env_value STORAGE_PATH)"; STORAGE_DIR="${STORAGE_DIR:-/var/lib/project-workspace/storage/files}"

if [ -z "${DB_NAME}" ] || [ -z "${DB_USER}" ]; then
    echo "ERROR: DB_NAME and DB_USER must be set in ${ENV_FILE}" >&2
    exit 1
fi
if [ ! -d "${STORAGE_DIR}" ]; then
    echo "ERROR: storage directory ${STORAGE_DIR} not found" >&2
    exit 1
fi

# Credentials go to mysqldump through a private option file, never the command line
# (command-line arguments are visible to other users in the process list).
MYCNF="$(mktemp)"
trap 'rm -f "${MYCNF}"' EXIT
printf '[client]\nuser=%s\npassword="%s"\nhost=%s\nport=%s\n' \
    "${DB_USER}" "${DB_PASS//\"/\\\"}" "${DB_HOST}" "${DB_PORT}" > "${MYCNF}"

# 1. Private storage payloads (first; see the note at the top)
FILES_ARCHIVE="${BACKUP_DIR}/files_${TIMESTAMP}.tar.gz"
tar -czf "${FILES_ARCHIVE}" -C "$(dirname "${STORAGE_DIR}")" "$(basename "${STORAGE_DIR}")"

# 2. Consistent database snapshot
DB_DUMP_FILE="${BACKUP_DIR}/db_${TIMESTAMP}.sql.gz"
mysqldump --defaults-extra-file="${MYCNF}" --single-transaction --routines --triggers \
    "${DB_NAME}" | gzip > "${DB_DUMP_FILE}"

chmod 600 "${FILES_ARCHIVE}" "${DB_DUMP_FILE}"

# 3. Prune backups older than the retention policy
find "${BACKUP_DIR}" -type f \( -name "db_*.sql.gz" -o -name "files_*.tar.gz" \) -mtime +"${RETENTION_DAYS}" -delete

echo "[${TIMESTAMP}] Backup completed: ${FILES_ARCHIVE}, ${DB_DUMP_FILE}"

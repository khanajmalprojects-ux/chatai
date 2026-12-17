#!/usr/bin/env bash
# Daily database + site backup. Keep the last 14 of each, then stop.
#
# Cron line (see docs/AUTOMATION.md):
#   15 3 * * * bash /path/to/public_html/scripts/cron/backup.sh
#   >> /path/to/backups/logs/backup.cron.log 2>&1
#
# The database is backed up with SQLite's online backup API so the snapshot is
# consistent even while the site is serving traffic. The site files are tarred
# excluding the runtime data (database.db, .env, uploads/), which is exactly
# what the deploy rollback needs to restore.
#
# BACKUP_DIR MUST be outside public_html. A database backup inside the web
# folder can be downloaded over HTTP by anyone who guesses the path, and a
# rollback that overwrites public_html would destroy it. The script refuses to
# run if BACKUP_DIR resolves inside the site directory.

set -u

# The script lives in public_html; the database and .env are in the same directory.
SITE="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$SITE" || exit 1

STAMP="$(date +%Y%m%d-%H%M%S)"
KEEP="${BACKUP_KEEP:-14}"

log() { printf '%s %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*"; }

# Where the backup goes. Default is the sibling directory OUTSIDE public_html.
# Override with BACKUP_DIR to send it somewhere else (e.g. off-host).
BACKUP_DIR="${BACKUP_DIR:-$(dirname "$SITE")/backups}"
mkdir -p "$BACKUP_DIR" || { log "FAIL cannot create backup dir ${BACKUP_DIR}"; exit 1; }
BACKUP_DIR="$(cd "$BACKUP_DIR" && pwd)"

# Refuse to write a database backup inside the web-served directory.
case "$BACKUP_DIR/" in
  "$SITE"/*)
    log "FAIL BACKUP_DIR (${BACKUP_DIR}) is inside public_html (${SITE})"
    log "     a backup inside the web folder can be downloaded over HTTP"
    exit 1
    ;;
esac

log "backup starting (keep ${KEEP}) -> ${BACKUP_DIR}"

# 1. database - consistent online backup, written straight into BACKUP_DIR.
#    tools/backup_db.php reads CHATAIOPS_BACKUP_DIR.
DB_BACKUP="$(CHATAIOPS_BACKUP_DIR="$BACKUP_DIR" php tools/backup_db.php | sed -n 's/.*OK  *\([^ ]*\.db\).*/\1/p' | tail -1)"
if [ -z "$DB_BACKUP" ] || [ ! -f "${BACKUP_DIR}/${DB_BACKUP}" ]; then
  log "FAIL database backup failed"
  exit 1
fi
log "database backed up -> $(basename "$DB_BACKUP")"

# 2. site files - tarball excluding runtime data, the backup dir itself, and
#    the local-only directories that are not part of the deployed site.
SITE_TAR="${BACKUP_DIR}/site-${STAMP}.tar.gz"
tar --exclude='./database.db' --exclude='./.env' --exclude='./uploads' \
    --exclude='./backups' --exclude='./logs' \
    --exclude='./.git' --exclude='./.claude' --exclude='./.vscode' \
    --exclude='./.hallmark' --exclude='./.hostinger' --exclude='./.superpowers' \
    --exclude='./.freebuff' --exclude='./.deploy-work' \
    -czf "$SITE_TAR" . || { log "FAIL site tar failed"; exit 1; }
log "site files backed up -> $(basename "$SITE_TAR")"

# 3. prune: keep only the newest KEEP of each kind.
ls -1t "$BACKUP_DIR"/database-*.db 2>/dev/null | tail -n +$((KEEP + 1)) | while read -r old; do
  rm -f "$old"
done
ls -1t "$BACKUP_DIR"/site-*.tar.gz 2>/dev/null | tail -n +$((KEEP + 1)) | while read -r old; do
  rm -f "$old"
done
log "pruned to ${KEEP} of each"
log "backup complete"
exit 0

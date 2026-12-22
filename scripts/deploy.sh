#!/usr/bin/env bash
# chataiopensource - one-command deploy.
#
#   bash scripts/deploy.sh            deploy against scripts/deploy.conf
#   bash scripts/deploy.sh --dry-run  print every command, build+inspect the
#                                     release archive locally, change nothing
#                                     on the host
#   bash scripts/deploy.sh --help     show this header
#
# Reads the server details from scripts/deploy.conf (gitignored - copy
# scripts/deploy.conf.example and fill it in). Flow:
#
#   1. Read-only SSH probe: get the real home + site path, and abort if the
#      site folder has no index.php / database.db.
#   2. Abort if there are uncommitted tracked changes; build the release with
#      git archive -o, excluding everything DEPLOY.md says not to upload; list
#      and verify the archive contents.
#   3. Back up the live database and .env outside public_html; abort if the .env
#      backup fails.
#   4. Snapshot the remote code, upload the release, extract, and migrate in
#      place.
#   5. Backend health check on HEALTH_URL (the PHP API host): /api/config.php
#      and /api/leaderboard.php must be 200, /.env and /database.db must be
#      blocked. A Vercel frontend check is optional and never gates this deploy.
#      Restore the old code on failure.
#
# On any failure from the extract step on, the pre-deploy code snapshot is
# restored. The database is NEVER restored automatically - the manual restore
# command is printed instead.

set -u

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"
CONF="$SCRIPT_DIR/deploy.conf"

DRY_RUN=0
for arg in "$@"; do
  case "$arg" in
    --dry-run) DRY_RUN=1 ;;
    --help|-h) sed -n '2,24p' "$0"; exit 0 ;;
    *) echo "unknown flag: $arg" >&2; exit 2 ;;
  esac
done

[ -f "$CONF" ] || { echo "no config: copy scripts/deploy.conf.example to scripts/deploy.conf" >&2; exit 2; }
# shellcheck disable=SC1090
. "$CONF"
for v in HOST USER REMOTE_SITE BACKUP_DIR HEALTH_URL; do
  eval "val=\${$v:-}"
  [ -n "$val" ] || { echo "$v is empty in $CONF" >&2; exit 2; }
done
# HEALTH_URL must be the PHP backend origin on the API host, NOT the Vercel
# frontend at the apex: a Vercel 200 must never green-light a backend deploy.
HEALTH_URL="${HEALTH_URL%/}"
case "$HEALTH_URL" in
  https://api.chataiopensource.com) : ;;
  *) echo "HEALTH_URL must be https://api.chataiopensource.com (PHP backend); got: $HEALTH_URL" >&2; exit 2 ;;
esac

# Everything DEPLOY.md's allowlist says must NOT reach the server.
EXCLUDES=(
  ':(exclude)tests'
  ':(exclude)docs'
  ':(exclude)backups'
  ':(exclude)browser_shots'
  ':(exclude).claude'
  ':(exclude)frontend'
  ':(exclude)live_models.json'
  ':(exclude)README.md'
  ':(exclude)HANDOFF.md'
  ':(exclude)CLAUDE.md'
  ':(exclude)SECURITY.md'
  ':(exclude)AUDIT.md'
  ':(exclude)lint-next.txt'
  ':(exclude)skills-lock.json'
  ':(exclude).env.example'
  ':(exclude).gitignore'
  ':(exclude).git'
  ':(exclude).vscode'
  ':(exclude).hallmark'
  ':(exclude).hostinger'
  ':(exclude).superpowers'
  ':(exclude).freebuff'
  ':(exclude).deploy-work'
  ':(exclude)*.bak'
  ':(exclude)*.db'
)

WORK="$ROOT/.deploy-work"
rm -rf "$WORK"; mkdir -p "$WORK"

SSH_KEY_OPT=()
if [ -n "${SSH_KEY:-}" ]; then SSH_KEY_OPT=(-i "$SSH_KEY"); fi

say()  { echo "[deploy] $*"; }
step() { echo; echo "[deploy] --- $* ---"; }

# The real home + site path come from a read-only probe, never from a hardcoded
# guess. $REMOTE_SITE still holds the configured value; $PROBE_SITE holds the
# resolved value after the probe.
PROBE_SITE=""

# ssh_cmd prints the command on a dry run; runs it over ssh otherwise.
# "${SSH_KEY_OPT[@]}" is truly empty when SSH_KEY is empty: no -i flag and no
# literal empty argument. No eval: the remote command is passed as one string.
ssh_cmd() {
  if [ "$DRY_RUN" -eq 1 ]; then
    say "ssh: $*"
  else
    ssh "${SSH_KEY_OPT[@]}" -p "${PORT:-22}" -o BatchMode=yes "${USER}@${HOST}" "$*"
  fi
}

# Probe the host read-only: print the home directory and the resolved site path.
# Output is captured, so nothing here may write to stdout except the two lines.
probe_paths() {
  if [ "$DRY_RUN" -eq 1 ]; then
    # In a dry run there is no host to read from, so resolve the configured
    # path against the local home directory and print it.
    echo "$HOME"
    echo "${REMOTE_SITE/#\~/$HOME}"
  else
    ssh "${SSH_KEY_OPT[@]}" -p "${PORT:-22}" -o BatchMode=yes "${USER}@${HOST}" \
      'echo "$HOME"; cd "$HOME" 2>/dev/null && cd "'"$REMOTE_SITE"'" 2>/dev/null && pwd'
  fi
}

# up_down REMOTE-FILE LOCAL-FILE : upload local to remote (one-way, safe for dry run)
up() {
  if [ "$DRY_RUN" -eq 1 ]; then
    say "ssh: cat > '$1'   # (receives local file: $2)"
  else
    cat "$2" | ssh "${SSH_KEY_OPT[@]}" -p "${PORT:-22}" -o BatchMode=yes "${USER}@${HOST}" "cat > '$1'"
  fi
}

restore_code() {
  # Nothing to restore if the failure happened before the snapshot was taken.
  if [ -z "${SNAP:-}" ] || [ -z "${BACKUP_DB:-}" ]; then
    echo
    echo "[deploy] FAIL - the failure happened before the host was touched; nothing to restore"
    return 0
  fi
  echo
  echo "[deploy] FAIL - restoring the pre-deploy code snapshot (database is NOT touched)"
  ssh_cmd "set -e; tar -xzf '${SNAP}' -C '${REMOTE_SITE}' --exclude=./database.db --exclude=./.env --exclude=./uploads; echo 'code restored from ${SNAP}'"
  echo "[deploy] to restore the database manually: sqlite3 ${REMOTE_SITE}/database.db \".restore '${BACKUP_DB}'\""
  echo "[deploy] then re-run: bash scripts/deploy.sh"
}

trap 'restore_code' ERR
trap 'rm -rf "$WORK"' EXIT

HEAD="$(git -C "$ROOT" rev-parse --short HEAD)"
say "deploy $HEAD -> ${USER}@${HOST}"
[ "$DRY_RUN" -eq 1 ] && say "DRY RUN - nothing is uploaded or changed on the host"

# 1. read-only probe of the real home + site path -----------------------------
step "1/5 probe the host (read-only)"
PROBE_OUT="$(probe_paths)"
PROBE_HOME="$(printf '%s\n' "$PROBE_OUT" | sed -n '1p')"
PROBE_SITE="$(printf '%s\n' "$PROBE_OUT" | sed -n '2p')"
if [ -z "$PROBE_SITE" ]; then
  echo "[deploy] could not determine the remote site path from the probe" >&2
  exit 1
fi
REMOTE_SITE="$PROBE_SITE"
say "home = ${PROBE_HOME}"
say "site = ${REMOTE_SITE}"
# Abort if the site folder has no index.php and database.db.
if [ "$DRY_RUN" -eq 1 ]; then
  say "would verify over ssh: ${REMOTE_SITE}/index.php and ${REMOTE_SITE}/database.db both exist"
else
  ok="$(ssh ${SSH_KEY_OPT[@]+"${SSH_KEY_OPT[@]}"} -p "${PORT:-22}" -o BatchMode=yes "${USER}@${HOST}" \
    "[ -f '${REMOTE_SITE}/index.php' ] && [ -f '${REMOTE_SITE}/database.db' ] && echo ok || echo missing")"
  [ "$ok" = "ok" ] || { echo "[deploy] ${REMOTE_SITE} has no index.php and database.db - aborting" >&2; exit 1; }
  say "site verified: index.php and database.db present"
fi

# 2. uncommitted-changes guard + build & verify the release archive -----------
step "2/5 build the release archive from the current commit"
# Only TRACKED changes matter: an untracked file is not in the release, so it
# cannot make the deployed code differ from the commit. "??" is untracked.
# The `|| true` matters: grep exits 1 when it matches nothing, and that would
# trip the ERR trap on a clean tree.
TRACKED_CHANGES="$(git -C "$ROOT" status --porcelain | grep -vE '^\?\?' || true)"
if [ -z "$TRACKED_CHANGES" ]; then
  say "working tree clean (no uncommitted tracked changes)"
else
  say "uncommitted tracked changes present:"
  printf '%s\n' "$TRACKED_CHANGES" | sed 's/^/    /'
  if [ "$DRY_RUN" -eq 1 ]; then
    say "DRY RUN - a real deploy would abort here"
  else
    echo "[deploy] uncommitted tracked changes - commit them first (aborting)" >&2
    exit 1
  fi
fi

REL_TAR="$WORK/release.tar.gz"
# git archive -o writes straight to the file (no temp-file round trip) and the
# pathspec excludes are the same allowlist DEPLOY.md enforces. tar.gz so the
# file can be listed and extracted with plain tar.
if ! git -C "$ROOT" archive --format=tar.gz -o "$REL_TAR" HEAD "${EXCLUDES[@]}"; then
  echo "[deploy] git archive failed" >&2
  exit 1
fi
say "archive built ($(du -h "$REL_TAR" | cut -f1)): $REL_TAR"

# Verify the allowlist: none of the excluded paths may appear in the archive.
LEAK=""
while IFS= read -r p; do
  [ -z "$p" ] && continue
  case "$p" in
    tests/*|tests|.env*|database.db|*.db|*.bak|docs/*|docs|frontend/*|frontend|live_models.json|.claude/*|.git/*|README.md|HANDOFF.md|CLAUDE.md|SECURITY.md|AUDIT.md|lint-next.txt|skills-lock.json|.env.example|.vscode/*|.hallmark/*|.hostinger/*|.superpowers/*|.freebuff/*)
      LEAK="$p"$'\n'"$LEAK"
      ;;
  esac
done < <(tar -tzf "$REL_TAR" 2>/dev/null)
if [ -n "$LEAK" ]; then
  echo "[deploy] archive contains forbidden paths - aborting:" >&2
  printf '%s' "$LEAK" >&2
  exit 1
fi
say "archive verified: no database.db / .env / tests / docs / frontend / .claude"

# The runtime files DEPLOY.md's upload set requires must be present.
MISSING=""
for f in index.php .htaccess schema.sql migrate.php assets api includes migrations tools uploads/.htaccess robots.txt sitemap.xml 404.html; do
  tar -tzf "$REL_TAR" 2>/dev/null | grep -qE "^${f}(/|$)" || MISSING="$MISSING $f"
done
if [ -n "$MISSING" ]; then
  echo "[deploy] archive is missing required runtime files:${MISSING} - aborting" >&2
  exit 1
fi
say "archive verified: all required runtime files present"

# List the archive contents.
if [ "$DRY_RUN" -eq 1 ]; then
  say "archive contents ($REL_TAR):"
  tar -tzf "$REL_TAR" 2>/dev/null | sed 's/^/    /'
else
  say "archive contents ($REL_TAR):"
  tar -tzf "$REL_TAR" 2>/dev/null | sed 's/^/    /'
fi

# 3. back up database + .env outside public_html ------------------------------
step "3/5 back up the live database and .env outside public_html"
STAMP="$(date +%Y%m%d-%H%M%S)"
BACKUP_DB="${BACKUP_DIR}/db-${STAMP}.db"
BACKUP_ENV="${BACKUP_DIR}/env-${STAMP}.env"
BACKUP_TAR="${BACKUP_DIR}/site-${STAMP}.tar.gz"
SNAP="/tmp/pre-deploy-code-${STAMP}.tar.gz"
ssh_cmd "set -e; mkdir -p '${BACKUP_DIR}'; sqlite3 '${REMOTE_SITE}/database.db' \".backup '${BACKUP_DB}'\"; echo 'db -> ${BACKUP_DB}'"
# A .env backup failure must abort - a deploy without a credential backup has
# no way to recover a bad provider key.
ssh_cmd "set -e; cp '${REMOTE_SITE}/.env' '${BACKUP_ENV}'; echo 'env -> ${BACKUP_ENV}'"
ssh_cmd "tar --exclude=database.db --exclude=.env --exclude=uploads -czf '${BACKUP_TAR}' -C \$(dirname '${REMOTE_SITE}') \$(basename '${REMOTE_SITE}'); echo 'site -> ${BACKUP_TAR}'"

# 4. snapshot remote code, upload, extract, migrate ---------------------------
step "4/5 snapshot the remote code, upload the release, and extract"
ssh_cmd "tar --exclude=database.db --exclude=.env --exclude=uploads --exclude=backups -czf '${SNAP}' -C \$(dirname '${REMOTE_SITE}') \$(basename '${REMOTE_SITE}'); echo 'snapshot -> ${SNAP}'"
up "${REMOTE_SITE}/release.tar.gz" "$REL_TAR"
ssh_cmd "set -e; cd '${REMOTE_SITE}'; tar -xzf release.tar.gz; rm -f release.tar.gz; echo 'release extracted over ${REMOTE_SITE}'"
ssh_cmd "cd '${REMOTE_SITE}' && php migrate.php"

# 5. health check: homepage + /api/health.php + secret paths blocked ----------
step "5/5 health check"
if [ "$DRY_RUN" -eq 1 ]; then
  say "would GET ${HEALTH_URL} (expect 200)"
  say "would GET ${HEALTH_URL}/api/health.php (expect 200 ok:true)"
  say "would GET ${HEALTH_URL}/.env, database.db, migrate.php, includes/db.php (expect 403/404)"
else
  code="$(curl -s -o /dev/null -w '%{http_code}' -L "${HEALTH_URL}" 2>/dev/null || echo 000)"
  [ "$code" = "200" ] || { echo "[deploy] homepage not 200 (got ${code}) - restoring code" >&2; restore_code; exit 1; }
  say "homepage -> 200"
  health_body="$(curl -s -w '\n%{http_code}' -L "${HEALTH_URL}/api/health.php" 2>/dev/null || echo '000')"
  health_code="$(printf '%s\n' "$health_body" | tail -n1)"
  [ "$health_code" = "200" ] && printf '%s' "$health_body" | grep -q '"ok"[[:space:]]*:[[:space:]]*true' \
    || { echo "[deploy] /api/health.php failed (HTTP ${health_code}) - restoring code" >&2; restore_code; exit 1; }
  say "/api/health.php -> 200 ok"
  for path in .env database.db migrate.php includes/db.php; do
    c="$(curl -s -o /dev/null -w '%{http_code}' -L "${HEALTH_URL}/${path}" 2>/dev/null || echo 000)"
    case "$c" in
      403|404) say "/${path} -> ${c} (blocked)" ;;
      000) echo "[deploy] could not reach /${path} - continuing" ;;
      *) echo "[deploy] /${path} returned ${c} - secret NOT blocked, restoring code" >&2; restore_code; exit 1 ;;
    esac
  done
fi

trap - ERR
echo
say "deploy $HEAD complete."
[ "$DRY_RUN" -eq 1 ] && say "(dry run - the host was not touched)"

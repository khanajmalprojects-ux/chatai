#!/usr/bin/env bash
# Nightly maintenance: Bradley-Terry refresh + per-key daily quota reset +
# migrate.php (idempotent). Runs the existing maintenance tools.
#
# Cron line (see docs/AUTOMATION.md):
#   5 0 * * * bash /path/to/public_html/scripts/cron/maintenance.sh >> /path/to/public_html/logs/maintenance.cron.log 2>&1
#
# Each step is logged on its own line so a failure is visible in the cron log
# without having to guess which tool blew up.

set -u

SITE="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$SITE" || exit 1

log() { printf '%s %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*"; }

overall=0

log "maintenance starting"

# 1. Bradley-Terry refresh - the heavy global fit that the leaderboard falls
#    back to per-request when this has not run.
if php tools/bt_refresh.php; then
  log "OK bt_refresh"
else
  log "FAIL bt_refresh"
  overall=1
fi

# 2. Per-key daily spend quota reset - starts each UTC day clean.
if php tools/api_key_reset.php; then
  log "OK api_key_reset"
else
  log "FAIL api_key_reset"
  overall=1
fi

# 3. Migrate - idempotent. Keeps the schema current when a deploy added
#    migrations that did not get applied on the host.
if php migrate.php; then
  log "OK migrate"
else
  log "FAIL migrate"
  overall=1
fi

log "maintenance complete (exit ${overall})"
exit "$overall"

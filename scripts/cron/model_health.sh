#!/usr/bin/env bash
# Model health check. Reports healthy / degraded / removed models; never disables
# in cron (--disable is a manual opt-in). A model is disabled only when the
# provider answers, repeatedly and consistently, that the model does not exist.
# A rate limit, a timeout, a 5xx or an auth error is reported but never
# disables anything - those are transient or configuration problems.
#
# Cron line (see docs/AUTOMATION.md):
#   30 4 * * * bash /path/to/public_html/scripts/cron/model_health.sh
#   >> /path/to/public_html/logs/model_health.cron.log 2>&1
#
# Set MODEL_HEALTH_DISABLE=1 to also disable confirmed-removed models
# (manual opt-in, not for cron).

set -u

SITE="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$SITE" || exit 1

log() { printf '%s %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*"; }

log "model health check starting"

# Cron always uses --dry-run; --disable is a manual opt-in.
php tools/model_health.php --dry-run
status=$?

if [ "$status" -ne 0 ]; then
  log "FAIL model health check exited ${status}"
  exit "$status"
fi

log "model health check complete"
exit 0

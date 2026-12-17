#!/usr/bin/env bash
# Site health check. Emails the owner when a check fails.
#
# Cron line (see docs/AUTOMATION.md):
#   */30 * * * * bash /path/to/public_html/scripts/cron/health_check.sh >> /path/to/public_html/logs/health_check.cron.log 2>&1
#
# Checks the homepage, the database, pending migrations, and that /.env,
# /database.db and /schema.sql are not readable over HTTP. On failure it
# emails CHATAIOPS_ALERT_EMAIL using the site's own SMTP settings.
#
# The email contains the check results only - no keys, no .env contents, no
# database rows.
#
# A free external uptime monitor (UptimeRobot, Better Stack, etc.) should
# watch the same URL from outside the host: a server that is down cannot
# email you that it is down.

set -u

SITE="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$SITE" || exit 1

log() { printf '%s %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*"; }

log "health check starting"

php tools/site_health.php
status=$?

if [ "$status" -ne 0 ]; then
  log "FAIL health check reported problems (exit ${status})"
  exit "$status"
fi

log "health check passed"
exit 0

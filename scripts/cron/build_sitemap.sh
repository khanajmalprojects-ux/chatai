#!/usr/bin/env bash
# Regenerate sitemap.xml with static pages + model pages that have ≥10 votes.
#
# Model pages are only indexed when they have enough battle history to be
# useful to searchers (≥10 votes). The static page list is preserved; model
# entries are appended after it.
#
# Delegates to tools/gen_sitemap.php (single source of truth for the page list
# and the ≥10-vote model filter).
#
# Cron line (see docs/AUTOMATION.md):
#   30 2 * * * bash /path/to/public_html/scripts/cron/build_sitemap.sh >> /path/to/public_html/logs/build_sitemap.cron.log 2>&1

set -u

SITE="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$SITE" || exit 1

log() { printf '%s %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*"; }

log "build sitemap starting"

php tools/gen_sitemap.php

status=$?
if [ "$status" -ne 0 ]; then
  log "FAIL build sitemap PHP step exited ${status}"
  exit "$status"
fi

log "build sitemap complete"
exit 0

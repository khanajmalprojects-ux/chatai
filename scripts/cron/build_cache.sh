#!/usr/bin/env bash
# Precompute leaderboard cache entries for all arenas + categories.
#
# Runs the expensive vote scan + bootstrap CI + Bradley-Terry fit once per
# arena/category so the first page load after a vote is fast. The cache key
# includes data_version + models_fingerprint, so entries are invalidated
# automatically when ratings change.
#
# Cron line (see docs/AUTOMATION.md):
#   15 2 * * * bash /path/to/public_html/scripts/cron/build_cache.sh >> /path/to/public_html/logs/build_cache.cron.log 2>&1

set -u

SITE="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$SITE" || exit 1

log() { printf '%s %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*"; }

log "build cache starting"

# Arena slugs from the registry.
ARENAS="text code webdev copilot vision search document image image-edit video agents audio"
CATEGORIES="overall coding creative reasoning"

overall=0

for arena in $ARENAS; do
  for category in $CATEGORIES; do
    log "precomputing leaderboard cache: arena=$arena category=$category"
    # Hit the leaderboard endpoint to populate the cache. The endpoint
    # computes and caches the board on a cache miss; this just triggers it.
    RESPONSE="$(curl -sS --max-time 120 \
      -H "Accept: application/json" \
      "http://127.0.0.1:8000/api/leaderboard.php?arena=${arena}&category=${category}" 2>/dev/null || true)"
    if [ -z "$RESPONSE" ]; then
      log "FAIL leaderboard cache empty for arena=$arena category=$category"
      overall=1
    fi
  done
done

log "build cache complete (exit ${overall})"
exit "$overall"

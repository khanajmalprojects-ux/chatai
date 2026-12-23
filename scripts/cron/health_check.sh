#!/usr/bin/env bash
# Health check cron for chataiopensource backend
# Calls the API health endpoint and logs the result.
# If the check fails (non‑200 or "ok":false) an alert is sent.

set -euo pipefail

# Configuration – adjust as needed
API_URL="https://api.chataiopensource.com/api/health.php"
LOG_DIR="${HOME}/health_logs"
ALERT_EMAIL="admin@chataiopensource.com"

mkdir -p "${LOG_DIR}"
TIMESTAMP="$(date -u +'%Y-%m-%dT%H:%M:%SZ')"

# Perform the request (quiet curl, follow redirects, timeout 10s)
RESPONSE=$(curl -s -m 10 -w "\n%{http_code}" "${API_URL}")
HTTP_CODE=$(printf "%s" "$RESPONSE" | tail -n1)
BODY=$(printf "%s" "$RESPONSE" | head -n -1)

# Log the raw response
echo "${TIMESTAMP} HTTP:${HTTP_CODE} BODY:${BODY}" >> "${LOG_DIR}/health_$(date -u +'%Y%m%d').log"

# Determine success – we expect 200 and a JSON with "ok":true
if [[ "${HTTP_CODE}" != "200" ]] || ! printf "%s" "$BODY" | grep -q '"ok":true'; then
    # Send a simple alert email (requires sendmail/postfix configured on host)
    SUBJECT="[ALERT] chataiopensource health check failed"
    MESSAGE="Health check at ${TIMESTAMP} failed. HTTP ${HTTP_CODE}. Response: ${BODY}"
    printf "%s\n" "Subject: ${SUBJECT}" "" "${MESSAGE}" | /usr/sbin/sendmail -t "${ALERT_EMAIL}" || true
fi

exit 0

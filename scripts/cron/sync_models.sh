#!/usr/bin/env bash
# Sync model candidates from providers into models_review_queue.
#
# Pulls the model list from OpenRouter (and any other configured provider),
# writes each candidate to models_review_queue with status "pending". Nothing
# auto-publishes: a human must explicitly approve each row before it lands in
# the models table.
#
# Cron line (see docs/AUTOMATION.md):
#   0 2 * * * bash /path/to/public_html/scripts/cron/sync_models.sh >> /path/to/public_html/logs/sync_models.cron.log 2>&1
#
# Set CHATAIOPS_OPENROUTER_API_KEY to fetch from OpenRouter. Without it the
# script exits 0 after logging "no provider keys configured".

set -u

SITE="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$SITE" || exit 1

log() { printf '%s %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*"; }

log "sync models starting"

OPENROUTER_KEY="${CHATAIOPS_OPENROUTER_API_KEY:-}"
if [ -z "$OPENROUTER_KEY" ]; then
  log "no CHATAIOPS_OPENROUTER_API_KEY configured - nothing to sync"
  exit 0
fi

# Fetch OpenRouter model list.
MODELS_JSON="$(curl -sS --max-time 30 \
  -H "Authorization: Bearer ${OPENROUTER_KEY}" \
  -H "HTTP-Referer: https://chataiopensource.com" \
  -H "X-Title: chataiopensource" \
  "https://openrouter.ai/api/v1/models" 2>/dev/null || true)"

if [ -z "$MODELS_JSON" ]; then
  log "FAIL OpenRouter returned empty response"
  exit 1
fi

# Count models in the response.
MODEL_COUNT="$(php -r '
$j = json_decode(file_get_contents("php://stdin"), true);
if (!is_array($j) || !isset($j["data"])) { echo "0"; exit; }
echo count($j["data"]);
' <<< "$MODELS_JSON")"

log "fetched ${MODEL_COUNT} models from OpenRouter"

# Write each candidate to models_review_queue.
php -r '
require_once "includes/db.php";
require_once "includes/env.php";

$json = json_decode(file_get_contents("php://stdin"), true);
if (!is_array($json) || !isset($json["data"])) { exit(1); }

$pdo = db();
$upsert = $pdo->prepare(
  "INSERT INTO models_review_queue
     (provider, model_id, name, provider_name, context_length,
      input_price_per_1m, output_price_per_1m, license, status)
   VALUES (:provider, :model_id, :name, :provider_name, :context_length,
           :input_price_per_1m, :output_price_per_1m, :license, :status)
   ON CONFLICT(provider, model_id) DO UPDATE SET
     name = excluded.name,
     provider_name = excluded.provider_name,
     context_length = excluded.context_length,
     input_price_per_1m = excluded.input_price_per_1m,
     output_price_per_1m = excluded.output_price_per_1m,
     license = excluded.license,
     status = CASE WHEN models_review_queue.status = "approved" THEN "approved" ELSE "pending" END";

foreach ($json["data"] as $m) {
  $id = $m["id"] ?? "";
  $name = $m["name"] ?? $id;
  $ctx = $m["context_length"] ?? null;
  $pricing = $m["pricing"] ?? [];
  $inp = isset($pricing["prompt"]) ? (float) $pricing["prompt"] : null;
  $out = isset($pricing["completion"]) ? (float) $pricing["completion"] : null;
  $arch = $m["architecture"] ?? [];
  $lic = $arch["license"] ?? null;

  $upsert->execute([
    ":provider" => "openrouter",
    ":model_id" => $id,
    ":name" => $name,
    ":provider_name" => $m["name"] ?? $id,
    ":context_length" => $ctx !== null ? (int) $ctx : null,
    ":input_price_per_1m" => $inp,
    ":output_price_per_1m" => $out,
    ":license" => $lic,
    ":status" => "pending",
  ]);
}

echo "Synced " . count($json["data"]) . " OpenRouter models to review queue.\n";
' <<< "$MODELS_JSON"

status=$?
if [ "$status" -ne 0 ]; then
  log "FAIL sync_models PHP step exited ${status}"
  exit "$status"
fi

log "sync models complete"
exit 0

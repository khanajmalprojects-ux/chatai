<?php
/**
 * POST /api/agent.php
 *
 * Runs an autonomous tool-use agent: a model works a goal by requesting tools
 * (web search, URL fetch, calculator, datetime) via the JSON-shim, sees each
 * result, and loops until it produces a final answer or hits the step budget.
 *
 * Request (JSON):
 *   { "prompt": "...", "model_id": 12|null, "system_prompt": "..."/null,
 *     "tools": ["web_search", ...]/null, "max_steps": 5|null }
 *
 * Response:
 *   { ok, answer, model, model_id, steps_used, steps: [ {step, tool, ok,
 *     output} ] }
 *
 * This is the building block for both the Agent Arena (two agents battle blind)
 * and the autonomous task mode inside chat.
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/llm.php';
require_once __DIR__ . '/../includes/tools.php';
require_once __DIR__ . '/../includes/agent.php';

require_method('POST');
require_proxy();

if (!rate_limit('agent_' . client_ip(), 15, 60)) {
    json_response(['error' => 'Rate limit exceeded. Please try again later.'], 429);
}

$data = request_json();
$prompt = validate_prompt($data['prompt'] ?? null, 8000);
if ($prompt === null) {
    json_error('A prompt is required.', 400);
}

$stream = !empty($data['stream']);

$model = null;
$candidates = [];
$modelId = validate_int($data['model_id'] ?? null, 1, 1000000);
if ($modelId !== null) {
    $candidate = fetch_model($modelId);
    if ($candidate === null || (int) $candidate['active'] !== 1 || !model_has_key($candidate)) {
        json_error('Model not available.', 404);
    }
    $candidates = [$candidate];
} else {
    $candidates = array_values(array_filter(
        fetch_ready_models(),
        static fn (array $m): bool => ($m['model_type'] ?? 'chat') === 'chat'
    ));
    if ($candidates === []) {
        json_error('No chat model is available for the agent.', 503);
    }
    usort($candidates, static fn (array $a, array $b): int => (float) ($b['elo_rating'] ?? 0) <=> (float) ($a['elo_rating'] ?? 0));
}

// Prefer models not currently in a provider circuit-breaker cooldown, then fall
// back across the next few warm candidates so one dead model does not fail the
// whole run.
require_once __DIR__ . '/../includes/provider_health.php';
$warm = [];
foreach ($candidates as $cand) {
    if (!health_is_open((int) $cand['id'])) {
        $warm[] = $cand;
    }
}
$tries = $warm !== [] ? $warm : $candidates;
$tries = array_slice($tries, 0, 3);

$maxSteps = max(1, min(15, (int) ($data['max_steps'] ?? env_int('CHATAIOPS_AGENT_MAX_STEPS', 5))));

$config = [
    'system_prompt' => $data['system_prompt'] ?? null,
    'tools' => is_array($data['tools'] ?? null) ? $data['tools'] : null,
    'tool_ctx' => ['internal' => true],
];

$sse = null;
$emitStep = null;
if ($stream) {
    header('Content-Type: text/event-stream; charset=utf-8');
    header('Cache-Control: no-cache');
    header('X-Accel-Buffering: no');
    @ini_set('display_errors', '0');
    while (ob_get_level() > 0) { @ob_end_flush(); }
    $sse = static function (string $event, array $data): void {
        echo 'event: ' . $event . "\n";
        echo 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
        @ob_flush();
        flush();
    };
    $emitStep = static function (array $entry) use ($sse): void {
        $sse('step', ['tool' => $entry['tool'] ?? '', 'step' => $entry['step'] ?? 0, 'ok' => $entry['ok'] ?? false]);
    };
}

$out = null;
$failedLast = null;
foreach ($tries as $tryModel) {
    $model = $tryModel;
    $out = agent_run($model, $prompt, $config, $maxSteps, $emitStep);
    if ($out['ok']) {
        break;
    }
    $failedLast = $out['error'] ?? null;
}

if ($out === null) {
    $out = ['ok' => false, 'answer' => '', 'steps' => [], 'error' => 'No model available.'];
}

$friendly = 'The agent could not reach a working model.'
    . ($failedLast !== null ? ' (' . mb_strimwidth((string) $failedLast, 0, 160, '…') . ')' : '')
    . ' Check that at least one chat model is active with a valid provider key, then try again.';

$payload = [
    'ok' => true,
    'answer' => $out['answer'] ?? '',
    'model' => $model !== null ? model_display_name($model) : 'agent',
    'model_id' => $model !== null ? (int) $model['id'] : 0,
    'steps_used' => $out['steps_used'] ?? count($out['steps'] ?? []),
    'steps' => $out['steps'] ?? [],
];

if (!$out['ok']) {
    $payload['ok'] = false;
    $payload['error'] = $friendly;
    if ($sse !== null) {
        $sse('done', $payload);
        exit;
    }
    json_error($friendly, 502);
}

if ($sse !== null) {
    $sse('done', $payload);
    exit;
}

json_response($payload);

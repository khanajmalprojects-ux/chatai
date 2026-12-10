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
$modelId = validate_int($data['model_id'] ?? null, 1, 1000000);
if ($modelId !== null) {
    $candidate = fetch_model($modelId);
    if ($candidate === null || (int) $candidate['active'] !== 1 || !model_has_key($candidate)) {
        json_error('Model not available.', 404);
    }
    $model = $candidate;
} else {
    $ready = array_values(array_filter(
        fetch_ready_models(),
        static fn (array $m): bool => ($m['model_type'] ?? 'chat') === 'chat'
    ));
    if ($ready === []) {
        json_error('No chat model is available for the agent.', 503);
    }
    usort($ready, static fn (array $a, array $b): int => (float) ($b['elo_rating'] ?? 0) <=> (float) ($a['elo_rating'] ?? 0));
    $model = $ready[0];
}

$maxSteps = max(1, min(15, (int) ($data['max_steps'] ?? env_int('CHATAIOPS_AGENT_MAX_STEPS', 5))));

$config = [
    'system_prompt' => $data['system_prompt'] ?? null,
    'tools' => is_array($data['tools'] ?? null) ? $data['tools'] : null,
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

$out = agent_run($model, $prompt, $config, $maxSteps, $emitStep);

$payload = [
    'ok' => true,
    'answer' => $out['answer'],
    'model' => model_display_name($model),
    'model_id' => (int) $model['id'],
    'steps_used' => $out['steps_used'] ?? count($out['steps']),
    'steps' => $out['steps'],
];

if (!$out['ok']) {
    $payload['ok'] = false;
    $payload['error'] = $out['error'] ?? 'unknown error';
    if ($sse !== null) {
        $sse('done', $payload);
        exit;
    }
    json_error('Model call failed: ' . ($out['error'] ?? 'unknown error'), 502);
}

if ($sse !== null) {
    $sse('done', $payload);
    exit;
}

json_response($payload);

<?php
/**
 * POST /api/agent_battle.php
 *
 * Agent Arena (blind, ranked). Picks two ready agent models, runs each as an
 * autonomous tool-using agent on the same goal, and stores the battle exactly
 * like api/chat.php's battle mode - so voting (api/vote.php), reveal
 * (api/reveal.php), the leaderboard, and the ad/chrome invariants all work
 * unchanged.
 *
 * Request (JSON):
 *   { "prompt": "...", "category": "overall"? }
 *
 * Response (blind - no agent/model id or name leaks before the vote):
 *   { ok, battle_id, mode: "battle", ranked: true, arena: "agents",
 *     turn: { index, prompt, response_a, response_b, error_a, error_b,
 *             steps_a, steps_b },
 *     model_a: { response, error }, model_b: { response, error },
 *     failed, degraded }
 *
 * Blindness is the same contract as chat battle mode: the two agent ids are
 * never returned, and api/vote.php authenticates via battle_id. An agent that
 * has no usable definition falls back to the default persona + full tool set,
 * so the arena never hard-fails on a missing agents row.
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/llm.php';
require_once __DIR__ . '/../includes/tools.php';
require_once __DIR__ . '/../includes/agent.php';

require_method('POST');
require_proxy();

if (!rate_limit('agent_battle_' . client_ip(), 15, 60)) {
    json_response(['error' => 'Rate limit exceeded. Please try again later.'], 429);
}

$data = request_json();
$prompt = validate_prompt($data['prompt'] ?? null, prompt_limit_for_arena('agents'));
if ($prompt === null) {
    json_error('A prompt is required.', 400);
}

$category = strtolower(trim((string) ($data['category'] ?? 'overall')));
if (!is_valid_category($category)) {
    $category = 'overall';
}

$ready = fetch_ready_models_for_arena('agents');
if (count($ready) < 2) {
    json_error('Need at least two ready agents for the Agent Arena. Configure ready agent models or keep the local demo agents active.', 500);
}

$pair = pick_two_random_models($ready);
if ($pair === null) {
    json_error('Need at least two ready agents for the Agent Arena.', 500);
}
[$modelA, $modelB] = $pair;

$maxSteps = max(1, min(15, env_int('CHATAIOPS_AGENT_MAX_STEPS', 5)));

try {
    $battle = agent_run_battle($modelA, $modelB, $prompt, $category, 'agents', $maxSteps);
} catch (Throwable $e) {
    json_error('Could not run the agent battle: ' . $e->getMessage(), 500);
}

$resultA = $battle['result_a'];
$resultB = $battle['result_b'];

json_response([
    'ok' => true,
    'battle_id' => $battle['battle_id'],
    'mode' => 'battle',
    'ranked' => true,
    'category' => $category,
    'arena' => 'agents',
    'turn' => [
        'index' => $battle['turn_index'],
        'prompt' => $prompt,
        'response_a' => $resultA['text'],
        'response_b' => $resultB['text'],
        'error_a' => $resultA['error'],
        'error_b' => $resultB['error'],
        'steps_a' => $battle['steps_a'],
        'steps_b' => $battle['steps_b'],
    ],
    'model_a' => ['response' => $resultA['text'], 'error' => $resultA['error']],
    'model_b' => ['response' => $resultB['text'], 'error' => $resultB['error']],
    'failed' => !($resultA['ok'] && $resultB['ok']),
    'degraded' => !($resultA['ok'] && $resultB['ok']),
]);

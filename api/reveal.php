<?php
/**
 * POST /api/reveal.php
 * { battle_id }
 *
 * Reveals which two models fought a battle. Only allowed once the battle has
 * actually been voted on - that is the contract that makes the blind comparison
 * meaningful, so the gate has to be exact.
 *
 * The previous gate was `winner_id IS NULL`, which is wrong for two of the four
 * outcomes: a `tie` records winner_id = NULL forever, and `both_bad` does too.
 * Both are completed, valid votes, so gating on winner_id locked those users
 * out of their own reveal and left the UI stuck on anonymous columns forever.
 * battle_is_voted() checks voted_at / winner_id / both_bad together and is the
 * single source of truth for "this battle is finished".
 */
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';

require_method('POST');
require_proxy();

if (!rate_limit('reveal_' . client_ip(), 60, 60)) {
    json_response(['error' => 'Rate limit exceeded. Please try again later.'], 429);
}

$input = request_json();
$battleId = isset($input['battle_id']) ? (int) $input['battle_id'] : 0;
if ($battleId <= 0) {
    json_response(['error' => 'Invalid battle_id'], 400);
}

$battle = fetch_battle($battleId);
if ($battle === null) {
    json_response(['error' => 'Battle not found'], 404);
}

if (!battle_is_voted($battle)) {
    json_response(['error' => 'Must vote before revealing models'], 403);
}

$modelA = fetch_model((int) $battle['model_a_id']);
$modelB = fetch_model((int) $battle['model_b_id']);

/** A deleted/deactivated model must not turn the reveal into a fatal. */
$describe = static function (?array $model, int $id): array {
    return [
        'id'           => $id,
        'name'         => $model['name'] ?? 'Unknown model',
        'provider'     => $model['provider'] ?? '',
        'org'          => $model['org'] ?? ($model['provider'] ?? ''),
        'organization' => $model['org'] ?? ($model['provider'] ?? ''),
        'license'      => $model['license'] ?? null,
    ];
};

json_response([
    'ok'     => true,
    'battle_id' => $battleId,
    'arena'  => (string) ($battle['arena_slug'] ?? 'text'),
    'model_a' => $describe($modelA, (int) $battle['model_a_id']),
    'model_b' => $describe($modelB, (int) $battle['model_b_id']),
]);

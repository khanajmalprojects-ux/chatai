<?php
/**
 * GET /api/battle.php?id=N
 *
 * Public, read-only endpoint for the battle replay page. Returns the battle
 * row, its turns, and model identities — but only after the vote is recorded.
 * Before the vote the model columns are masked, matching the rule
 * api/reveal.php enforces.
 */
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/media.php';

handle_cors();
require_method('GET');

$clientIp = get_client_ip();
if (!rate_limit('battle_get_' . $clientIp, 30, 60)) {
    json_response(['error' => 'Rate limit exceeded. Please try again later.'], 429);
}

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($id <= 0) {
    json_response(['error' => 'Invalid battle id'], 400);
}

$battle = fetch_battle($id);
if ($battle === null) {
    json_response(['error' => 'Battle not found'], 404);
}

$voted = battle_is_voted($battle);
$turns = fetch_battle_turns($id);

$describeModel = static function (?array $model, int $id): array {
    return [
        'id'       => $id,
        'name'     => $model['name'] ?? 'Unknown model',
        'provider' => $model['provider'] ?? '',
        'org'      => $model['org'] ?? ($model['provider'] ?? ''),
        'license'  => $model['license'] ?? null,
    ];
};

$payload = [
    'ok'         => true,
    'battle_id'  => $id,
    'voted'      => $voted,
    'arena'      => (string) ($battle['arena_slug'] ?? 'text'),
    'category'   => (string) ($battle['category'] ?? 'overall'),
    'prompt'     => (string) ($battle['prompt'] ?? ''),
    'turns'      => array_map(static function (array $t): array {
        return [
            'index'       => (int) $t['turn_index'],
            'prompt'      => (string) $t['prompt'],
            'response_a'  => (string) ($t['response_a'] ?? ''),
            'response_b'  => (string) ($t['response_b'] ?? ''),
            'error_a'     => $t['error_a'] ?? null,
            'error_b'     => $t['error_b'] ?? null,
            'images_a'    => array_values((array) ($t['images_a'] ?? [])),
            'images_b'    => array_values((array) ($t['images_b'] ?? [])),
        ];
    }, $turns),
];

if ($voted) {
    $modelA = fetch_model((int) $battle['model_a_id']);
    $modelB = fetch_model((int) $battle['model_b_id']);
    $payload['model_a'] = $describeModel($modelA, (int) $battle['model_a_id']);
    $payload['model_b'] = $describeModel($modelB, (int) $battle['model_b_id']);
    $payload['winner'] = (int) ($battle['winner_id'] ?? 0) === (int) $battle['model_a_id']
        ? 'a'
        : ((int) ($battle['winner_id'] ?? 0) === (int) $battle['model_b_id']
            ? 'b'
            : ((int) ($battle['both_bad'] ?? 0) === 1 ? 'both_bad' : 'tie'));
} else {
    $payload['model_a'] = ['id' => null, 'name' => 'Anonymous A', 'provider' => '', 'org' => '', 'license' => null];
    $payload['model_b'] = ['id' => null, 'name' => 'Anonymous B', 'provider' => '', 'org' => '', 'license' => null];
    $payload['winner'] = null;
}

json_response($payload);

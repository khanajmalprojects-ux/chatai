<?php
/**
 * POST /api/chat.php
 *
 * modes:
 *   battle     — two anonymous ready models (default)
 *   direct     — one chosen model
 *   sidebyside — two chosen models (names known; votes are unranked)
 *   max        — the best available router; the provider picks the model per
 *                request, so the answer is not attributable and is unranked
 */
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/llm.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/style.php';
require_once __DIR__ . '/../includes/arena.php';
require_once __DIR__ . '/../includes/media.php';
require_once __DIR__ . '/../includes/websearch.php';
require_once __DIR__ . '/../includes/imagegen.php';

require_method('POST');
require_proxy();

$clientIp = get_client_ip();
if (!rate_limit('chat_' . $clientIp, 20, 60)) {
    api_error('RATE_LIMIT', 'Rate limit exceeded. Please try again later.', 429, ['retry_after' => 60]);
}

$data = chatai_read_json_body();
// The cap is per-arena (the Document arena is the long-context arena) and
// matches the maxlength the composer templates render, so a prompt the UI
// accepts is never silently truncated here.
$prompt = chatai_sanitize_input((string) ($data['prompt'] ?? ''), prompt_limit_for_arena((string) ($data['arena'] ?? 'text')));
if ($prompt === '') {
    api_error('EMPTY_PROMPT', 'Prompt cannot be empty.', 400);
}

$mode = strtolower(trim((string) ($data['mode'] ?? 'battle')));
if (!in_array($mode, ['battle', 'direct', 'sidebyside', 'max'], true)) {
    $mode = 'battle';
}

$stream = !empty($data['stream']);

$category = strtolower(trim((string) ($data['category'] ?? 'overall')));
if (!is_valid_category($category)) {
    $category = 'overall';
}

// Arena: text (default), code, webdev, vision, search, image, image-edit,
// video, copilot. Unknown slugs degrade to text; capability gating happens
// against the ready pool below so an arena without models fails loudly.
$arena = arena_normalize($data['arena'] ?? 'text');

// Uploaded images claimed for this turn (orphan rows from api/upload.php).
$mediaIds = array_slice(
    array_values(array_unique(array_filter(array_map('intval', (array) ($data['media_ids'] ?? []))))),
    0,
    4
);

// LMArena-parity arena: text (default), code, webdev, vision, search, image,
// image-edit, video. Unknown slugs fall back to text; code/webdev force the
// matching text category so their leaderboards replay correctly.
if ($arena === 'code' && $category === 'overall') { $category = 'coding'; }

// Free-chat gate: free visitors get a per-IP cap; redeeming an access code
// (see includes/usage.php) lifts it. A signed-in premium user is unlimited on
// every device (portable). Battles run two models, so they count as two chats.
// This runs after validation and before any model work.
require_once __DIR__ . '/../includes/usage.php';
require_once __DIR__ . '/../includes/auth.php';
$authUser = auth_user();
$expectedChats = ($mode === 'battle' || $mode === 'sidebyside' || $arena === 'agents') ? 2 : 1;
$gate = usage_check($clientIp, $authUser['id'] ?? null);
if (!$gate['allowed']) {
    json_response([
        'error' => 'You have reached the free chat limit for this device (' . $gate['limit'] . ' chats). Redeem an access code on the support page, or donate $1 there to thank the developer and get 30 days of unlimited chats.',
        'usage' => $gate,
        'upgrade_url' => 'support.php',
    ], 429);
}

// Vision inputs: up to 4 data-URI / https images in JSON, or battle_media rows
// attached by api/upload.php on follow-up turns.
$images = [];
foreach (array_slice((array) ($data['images'] ?? []), 0, 4) as $img) {
    $normalised = llm_normalize_image_url($img);
    if ($normalised !== null) { $images[] = $normalised; }
}

// Composer style controls: temperature plus an optional system prompt. Resolved
// once here and applied to *both* models, so a battle compares two models under
// identical sampling settings - otherwise the vote would be meaningless.
$style = style_resolve($data);
$llmStyle = style_llm_args($style);

$pdo = get_db();
// Capability-strict pool: an arena without usable models fails loudly here
// instead of mid-battle.
$ready = fetch_ready_models_for_arena($arena);
if ($ready === [] && $arena === 'video') {
    json_response(['error' => 'The Video arena needs a video-capable model. Set CHATAIOPS_VIDEO_API_KEY and configure a video model.'], 501);
}
if ($ready === []) {
    json_response(['error' => 'No models are ready for the ' . (arena_get($arena)['label'] ?? $arena) . '. Add API keys to .env or keep the local demo models active.'], 500);
}

$history = [];
$historyB = [];
$battleId = isset($data['battle_id']) ? (int) $data['battle_id'] : 0;
$existing = $battleId > 0 ? fetch_battle($battleId) : null;

if ($existing !== null) {
    if (battle_is_voted($existing)) {
        json_response(['error' => 'This battle already has a vote. Start a new battle for another comparison.'], 409);
    }
    // The Agent Arena is single-turn by design: an agent works one goal with
    // tools, and the battle is a blind comparison of that one run. Re-running
    // the agents on a follow-up would compare a different goal to the first
    // turn, so a resume is refused clearly rather than silently miscompared.
    if (arena_normalize((string) ($existing['arena_slug'] ?? 'text')) === 'agents') {
        json_response(['error' => 'Agent battles are single-turn. Start a new battle for another goal.'], 400);
    }
    $modelA = fetch_model((int) $existing['model_a_id']);
    $modelB = fetch_model((int) $existing['model_b_id']);
    if ($modelA === null || $modelB === null) {
        json_response(['error' => 'Could not resume this battle.'], 404);
    }
    // The full history stays in the database; only the payload window goes
    // to the providers, so a long conversation cannot eat the whole context
    // or multiply free-tier spend every turn. See battle_history_window().
    $history = battle_history_window(battle_history_for_llm($battleId, PHP_INT_MAX, 'a'));
    $historyB = battle_history_window(battle_history_for_llm($battleId, PHP_INT_MAX, 'b'));
    $turnIndex = (int) ($existing['turns'] ?? 1) + 1;
    $category = (string) ($existing['category'] ?? 'overall');
    $arena = arena_normalize($existing['arena_slug'] ?? $arena);
    if ($turnIndex > 1 && ($existing['arena_slug'] ?? '') !== '' && in_array($existing['arena_slug'], ['vision', 'image-edit'], true)) {
        foreach (media_data_urls(media_prompt_inputs($battleId, 1)) as $u) { $images[] = $u; }
        $images = array_slice($images, 0, 4);
    }
    $mode = ((int) $existing['model_a_id'] === (int) $existing['model_b_id']) ? 'direct' : ($category === 'unranked' ? 'sidebyside' : 'battle');
} else {
    if ($mode === 'direct' || $mode === 'max') {
        if ($mode === 'max') {
            // The client asked for "the best available model", not a specific
            // one, so the router is chosen here rather than sent by the client.
            $router = pick_router_model($ready);
            if ($router === null) {
                json_response([
                    'error' => 'No router is configured for the ' . (arena_get($arena)['label'] ?? $arena) . '.',
                    'hint' => 'Configure a model with type "Router" (for example OpenRouter\'s openrouter/auto) and set its API key.',
                ], 501);
            }
            $modelA = $router;
        } else {
            $chosen = (int) ($data['model_id'] ?? $data['model_a_id'] ?? 0);
            $modelA = $chosen > 0 ? fetch_model($chosen) : $ready[array_rand($ready)];
        }
        if ($modelA === null || !model_has_key($modelA)) {
            json_response(['error' => 'That model is not available.'], 400);
        }
        if (!model_can_fight($modelA, $arena)) {
            json_response(['error' => 'That model cannot fight in the ' . (arena_get($arena)['label'] ?? $arena) . '.'], 400);
        }
        $modelB = $modelA;
        $turnIndex = 1;
        // A router's answer has no fixed model behind it, so there is nothing to
        // attach a vote to. Recorded unranked, same as Direct Chat.
        $category = 'unranked';
    } elseif ($mode === 'sidebyside') {
        $idA = (int) ($data['model_a_id'] ?? 0);
        $idB = (int) ($data['model_b_id'] ?? 0);
        $modelA = $idA > 0 ? fetch_model($idA) : null;
        $modelB = $idB > 0 ? fetch_model($idB) : null;
        if ($modelA === null || $modelB === null || (int) $modelA['id'] === (int) $modelB['id']) {
            json_response(['error' => 'Pick two different models for side-by-side.'], 400);
        }
        if (!model_has_key($modelA) || !model_has_key($modelB)) {
            json_response(['error' => 'One of those models is missing an API key.'], 400);
        }
        if (!model_can_fight($modelA, $arena) || !model_can_fight($modelB, $arena)) {
            json_response(['error' => 'One of those models cannot fight in the ' . (arena_get($arena)['label'] ?? $arena) . '.'], 400);
        }
        $turnIndex = 1;
        $category = 'unranked';
    } else {
        if (count($ready) < 2) {
            json_response(['error' => 'Need at least two ready models for Battle mode.'], 500);
        }
        $pair = pick_two_random_models($ready);
        if ($pair === null) {
            json_response(['error' => 'Need at least two ready models for Battle mode.'], 500);
        }
        [$modelA, $modelB] = $pair;
        $turnIndex = 1;
    }

    usage_record($clientIp, $expectedChats);

    // Agent Arena: both sides run as autonomous tool-using agents and the battle
    // is stored exactly like a normal ranked battle, so voting/reveal/share all
    // reuse the standard pipeline. Follow-ups are not supported for agents (each
    // battle is one goal, worked blind), so any battle_id here is ignored.
    if ($arena === 'agents') {
        require_once __DIR__ . '/../includes/agent.php';
        $maxSteps = max(1, min(15, env_int('CHATAIOPS_AGENT_MAX_STEPS', 5)));
        try {
            $agentBattle = agent_run_battle($modelA, $modelB, $prompt, $category, 'agents', $maxSteps);
        } catch (Throwable $e) {
            json_response(['error' => 'Could not run the agent battle: ' . $e->getMessage()], 500);
        }
        $ra = $agentBattle['result_a'];
        $rb = $agentBattle['result_b'];
        json_response([
            'ok' => true,
            'battle_id' => $agentBattle['battle_id'],
            'mode' => 'battle',
            'ranked' => true,
            'category' => $category,
            'arena' => 'agents',
            'style' => [
                'temperature' => $llmStyle['temperature'],
                'max_tokens' => $llmStyle['max_tokens'],
                'preset' => $style['preset'],
            ],
            'turn' => [
                'index' => $agentBattle['turn_index'],
                'prompt' => $prompt,
                'response_a' => $ra['text'],
                'response_b' => $rb['text'],
                'error_a' => $ra['error'],
                'error_b' => $rb['error'],
                'ms_a' => 0,
                'ms_b' => 0,
                'images_a' => [],
                'images_b' => [],
                'citations' => [],
                'steps_a' => $agentBattle['steps_a'],
                'steps_b' => $agentBattle['steps_b'],
            ],
            'citations' => [],
            'prompt' => $prompt,
            'model_a' => ['response' => $ra['text'], 'error' => $ra['error']],
            'model_b' => ['response' => $rb['text'], 'error' => $rb['error']],
            'substituted' => false,
            'failed' => !($ra['ok'] && $rb['ok']),
            'degraded' => !($ra['ok'] && $rb['ok']),
            'retry_after' => 0,
        ]);
    }

    try {
        if ($mode === 'direct') {
            $battleId = start_battle($modelA, $modelA, $prompt, $category, $llmStyle['temperature'], $llmStyle['max_tokens'], $style['preset'], $style['prompt'], $arena);
        } else {
            $battleId = start_battle($modelA, $modelB, $prompt, $category, $llmStyle['temperature'], $llmStyle['max_tokens'], $style['preset'], $style['prompt'], $arena);
        }
    } catch (Throwable $e) {
        json_response(['error' => 'Could not create the battle: ' . $e->getMessage()], 500);
    }
}

// Claim orphan uploads (api/upload.php) into this battle turn, then build the
// provider-side data URLs. Claimable orphans only - never another battle's.
if ($mediaIds !== [] && $battleId > 0) {
    try {
        foreach (media_data_urls(media_claim_orphans($mediaIds, $battleId, $turnIndex)) as $u) {
            $images[] = $u;
        }
        $images = array_slice($images, 0, 4);
    } catch (Throwable $e) {
        error_log('Battle media claim failed: ' . $e->getMessage());
    }
}

// Snapshot the pair the battle row was created with, so the retry loop below
// can tell whether it had to swap a failing model out and rewrite the row.
$existingA = (int) $modelA['id'];
$existingB = (int) $modelB['id'];

// Search arena: ground both sides on identical sources (fairness). Stored once
// per battle turn; failures degrade to ungrounded rather than 500ing.
$searchResults = [];
$system = $style['system'];
if ($arena === 'search' && $turnIndex === 1) {
    try {
        $found = websearch_query($prompt, 5);
        $searchResults = $found['results'] ?? [];
        $block = websearch_grounding_block($searchResults);
        if ($block !== '') { $system = trim(($system !== null ? $system . "\n\n" : '') . $block); }
        // The operator's search key paid for this query - but only a PAID
        // provider costs anything. DuckDuckGo is free, so charging it would
        // inflate the operator's recorded spend and trip the global cap on
        // searches that cost nothing.
        $cost = websearch_paid_cost();
        if ($cost > 0 && $searchResults !== [] && function_exists('cost_guard_record')) {
            cost_guard_record($cost);
        }
    } catch (Throwable) { $searchResults = []; }
}

$isMediaArena = in_array($arena, ['image', 'image-edit', 'video'], true);

// Streaming is an opt-in path for text battles / direct and Max chat on the
// first turn. Media arenas (image/video), follow-up turns and agent battles
// stay on the blocking JSON response. When it runs it emits SSE token events and
// finishes with a "done" event carrying the normal payload.
$canStream = $stream && !$isMediaArena && $turnIndex === 1 && in_array($mode, ['battle', 'direct', 'max'], true);
$streamingDone = false;
// Blunt Battle only. It is the one mode where the two answers are unattributed
// until the vote, so it is the only mode in which generated text and the local
// mocks must not name the model that produced them. The local placeholders used
// to sign their own output, which handed the voter the answer before they voted
// and made the whole arena meaningless.
$anonymous = ($mode === 'battle');
// Media arenas call the real models first (image-capable providers return
// actual generations; the local demo returns its labelled placeholder) and
// fall back to the deterministic SVG placeholder only when generation fails,
// so the arena always stays votable.
$mediaFallback = static function (array $result, array $model, string $side) use ($prompt, $arena, $anonymous): array {
    if ($result['ok'] && ((string) ($result['text'] ?? '') !== '' || $result['images'] !== [])) {
        return $result;
    }
    return imagegen_mock_result($model, $prompt, $side, $arena, $anonymous);
};
// Streaming path: emit SSE token events as provider chunks arrive, then fall
// back to a blocking call for any side that did not actually stream (a provider
// that ignores "stream":true returns a plain JSON body, which the SSE reader
// intentionally yields nothing for).
if ($canStream) {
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
    $emitSide = static function (string $side) use ($sse): Closure {
        return static function (string $t) use ($side, $sse): void {
            if ($t !== '') { $sse('token', ['side' => $side, 'text' => $t]); }
        };
    };
    // Emit granular status events so the client can show real-time indicators
    // instead of a single generic "loading" state.
    $sse('queued', ['battle_id' => $battleId, 'mode' => $mode, 'arena' => $arena]);
    $sse('side_status', ['side' => 'a', 'status' => 'streaming']);
    $sse('side_status', ['side' => 'b', 'status' => 'streaming']);
    $blockingSide = static function (array $model, string $side) use ($prompt, $system, $history, $llmStyle, $images, $anonymous, $emitSide): array {
        $r = llm_call_one($model, $prompt, $system, $history, $llmStyle, $images, $anonymous);
        $text = (string) ($r['text'] ?? '');
        if ($text !== '') { $emitSide($side)($text); }
        return ['ok' => !empty($r['ok']), 'text' => $text, 'streamed' => true, 'error' => $r['error'] ?? null, 'status' => $r['status'] ?? 0, 'latency_ms' => $r['latency_ms'] ?? 0];
    };

    if ($mode === 'direct' || $mode === 'max') {
        $resultA = llm_call_stream($modelA, $prompt, $system, $history, $llmStyle, $images, $emitSide('a'));
        if (!$resultA['streamed'] && $resultA['text'] === '') {
            $resultA = $blockingSide($modelA, 'a');
        }
        $resultB = ['ok' => true, 'text' => '', 'error' => null, 'status' => 200, 'latency_ms' => 0];
    } else {
        $pair = llm_call_pair_stream($modelA, $modelB, $prompt, $system, $history, $llmStyle, $images, $emitSide('a'), $emitSide('b'));
        $resultA = $pair['a'];
        $resultB = $pair['b'];
        if (!$resultA['streamed'] && $resultA['text'] === '') { $resultA = $blockingSide($modelA, 'a'); }
        if (!$resultB['streamed'] && $resultB['text'] === '') { $resultB = $blockingSide($modelB, 'b'); }
    }
    $streamingDone = true;
}

// A router answers through the same single-call path as Direct Chat; only the
// choice of model differs. On a follow-up turn $mode has already been rewritten
// to 'direct' from the stored row, so this covers both.
if (!$streamingDone && ($mode === 'direct' || $mode === 'max')) {
    if ($isMediaArena) {
        $resultA = llm_call_one($modelA, $prompt, $system, $history, $llmStyle, $images, $anonymous);
        $resultA = $mediaFallback($resultA, $modelA, 'a');
    } else {
        $resultA = llm_call_one($modelA, $prompt, $system, $history, $llmStyle, $images, $anonymous);
    }
    $resultB = [
        'ok' => true,
        'text' => '',
        'error' => null,
        'status' => 200,
        'latency_ms' => 0,
        'raw' => '',
    ];
} elseif (!$streamingDone) {
    if ($isMediaArena) {
        [$resultA, $resultB] = llm_call_pair($modelA, $modelB, $prompt, $system, $history, $llmStyle, $historyB, $images, $anonymous);
        $resultA = $mediaFallback($resultA, $modelA, 'a');
        $resultB = $mediaFallback($resultB, $modelB, 'b');
    } else {
        [$resultA, $resultB] = llm_call_pair($modelA, $modelB, $prompt, $system, $history, $llmStyle, $historyB, $images, $anonymous);
    }
}

// Battle-mode failover budget: at most 3 attempts per side. The old
// $max_retries = 5 meant a provider that kept failing could burn 5 round-trips
// before giving up, which is well over the 1.5s target for a 429/timeout
// failover. 3 is enough to try a different provider and still fail fast.
$max_retries = 3;
$triedA = [(int) $modelA['id']];
$triedB = [(int) $modelB['id']];

// Direct mode is the one mode where the user named the model, so the app must
// answer with that model or not at all. Swapping in a random substitute is
// actively harmful here: direct.js labels the response panel with the model the
// user chose, so a substitute silently misattributes one model's answer to
// another. It also hides the real problem (a bad key, no credits) behind a
// plausible-looking response, which is much harder to diagnose than an error.
//
// Battle mode is the opposite case: the two models were never identified, so
// replacing a failed one is invisible to the user and keeps the arena usable.
//
// Only blind Battle mode may replace a model. In every other mode the model was
// chosen deliberately - by the user (direct, sidebyside) or because it is the
// arena's router (max) - so a substitute would answer under someone else's
// name, or silently turn "the best available model" into a random one.
//
// This is why the earlier `!== 'sidebyside'` test was not enough: 'max' is also
// a single deliberate model, and letting the retry loop run for it meant a
// router that failed (no credits, bad key) was quietly replaced by a random
// pick while the response still claimed to be Max.
$maySubstitute = ($mode === 'battle');

if ($turnIndex === 1 && $maySubstitute) {
    for ($i = 0; $i < 3; $i++) {
        if ($resultA['ok'] && $resultB['ok']) break;

        // Only retry a failure that another model could plausibly survive. A 401
        // means the key is wrong and a retry just burns the visitor's time; a 400
        // means the prompt itself is the problem, and sending it to a different
        // model will fail the same way. Those get reported, never retried.
        $canRetryA = !$resultA['ok']
            && health_is_retryable((int) ($resultA['status'] ?? 0), (string) ($resultA['error'] ?? ''));
        $canRetryB = !$resultB['ok']
            && health_is_retryable((int) ($resultB['status'] ?? 0), (string) ($resultB['error'] ?? ''));
        if (!$canRetryA && !$canRetryB) {
            break;
        }

        if ($canRetryA) {
            $alt = pick_fallback_model($modelA, $arena, array_merge($triedA, [(int) $modelB['id']]));
            if ($alt !== null) {
                $modelA = $alt;
                $triedA[] = (int) $modelA['id'];
                $sse('fallback_triggered', ['side' => 'a', 'from' => (int) $existingA, 'to' => (int) $modelA['id']]);
            }
        }
        if ($canRetryB) {
            $alt = pick_fallback_model($modelB, $arena, array_merge($triedB, [(int) $modelA['id']]));
            if ($alt !== null) {
                $modelB = $alt;
                $triedB[] = (int) $modelB['id'];
                $sse('fallback_triggered', ['side' => 'b', 'from' => (int) $existingB, 'to' => (int) $modelB['id']]);
            }
        }

        [$resultA, $resultB] = llm_call_pair($modelA, $modelB, $prompt, $system, $history, $llmStyle, $historyB, $images, $anonymous);
        if ($isMediaArena) {
            $resultA = $mediaFallback($resultA, $modelA, 'a');
            $resultB = $mediaFallback($resultB, $modelB, 'b');
        }
    }

    // Update the DB if models changed
    if ($battleId > 0 && ((int)$modelA['id'] !== (int)$existingA || (int)$modelB['id'] !== (int)$existingB)) {
        $pdo->prepare('UPDATE votes SET model_a_id = :a, model_b_id = :b WHERE id = :id')
            ->execute([':a' => (int)$modelA['id'], ':b' => (int)$modelB['id'], ':id' => $battleId]);
    }
}

// `substituted` is derived from the ids actually used, not from "did something go
// wrong", because a chosen model that simply failed was not replaced by anything
// and must not be reported as if it had been.
//
// This has to be computed *after* the retry loop, which is the only thing that can
// change the answer. It used to be computed before, which meant any substitution
// the loop performed was silently withheld from the client - the exact opposite
// of what the flag is for.
$substituted = ((int) $modelA['id'] !== (int) $existingA)
    || ((int) $modelB['id'] !== (int) $existingB);

try {
    append_battle_turn(
        $battleId,
        $turnIndex,
        $prompt,
        $resultA['ok'] ? (string) $resultA['text'] : null,
        $resultB['ok'] ? (string) $resultB['text'] : null,
        $resultA['ok'] ? null : (string) ($resultA['error'] ?? 'error'),
        $resultB['ok'] ? null : (string) ($resultB['error'] ?? 'error')
    );
    if ($resultA['ok'] && $resultA['text'] !== '') {
        log_conversation((int) $modelA['id'], $prompt, (string) $resultA['text']);
    }
    if ($mode !== 'direct' && $resultB['ok'] && $resultB['text'] !== '') {
        log_conversation((int) $modelB['id'], $prompt, (string) $resultB['text']);
    }
} catch (Throwable $e) {
    error_log('Battle persist failed: ' . $e->getMessage());
}

// Persist search citations (identical for both sides) and generated media.
try {
    if ($searchResults !== []) { media_store_citations($battleId, $turnIndex, $searchResults); }
    foreach (['a' => ($resultA['images'] ?? []), 'b' => ($resultB['images'] ?? [])] as $side => $urls) {
        foreach (array_slice((array) $urls, 0, 4) as $url) {
            media_attach_output($battleId, $turnIndex, $side, (string) $url, $isMediaArena ? 'image/png' : '');
        }
    }
} catch (Throwable $e) { error_log('Battle media persist failed: ' . $e->getMessage()); }

$imagesA = array_values((array) ($resultA['images'] ?? []));
$imagesB = array_values((array) ($resultB['images'] ?? []));
$publicA = [
    'response' => $resultA['text'] ?? '',
    'error' => $resultA['ok'] ? null : ($resultA['error'] ?? 'Model A failed.'),
    'latency_ms' => $resultA['latency_ms'] ?? 0,
    'images' => $imagesA,
];
$publicB = [
    'response' => $resultB['text'] ?? '',
    'error' => $resultB['ok'] ? null : ($resultB['error'] ?? 'Model B failed.'),
    'latency_ms' => $resultB['latency_ms'] ?? 0,
    'images' => $imagesB,
];

// Only a named mode (direct / side-by-side) exposes identities. In Battle mode
// the model ids must NEVER leave the server: api/models.php maps id -> name, so
// a single follow-up call would de-anonymise column A or B and let a script
// pre-commit a vote for the model it already prefers. Voting authenticates via
// battle_id, so the client never needs the ids.
$revealed = $mode !== 'battle';
if ($revealed) {
    $publicA['name'] = model_display_name($modelA);
    $publicA['provider'] = $modelA['provider'];
    $publicA['org'] = $modelA['org'] ?? $modelA['provider'];
    $publicA['id'] = (int) $modelA['id'];
    $publicB['name'] = model_display_name($modelB);
    $publicB['provider'] = $modelB['provider'];
    $publicB['org'] = $modelB['org'] ?? $modelB['provider'];
    $publicB['id'] = (int) $modelB['id'];
}

$payload = [
    'ok' => true,
    'battle_id' => $battleId,
    'mode' => $mode,
    'ranked' => $mode === 'battle',
    'category' => $category,
    // Echoed back so the client can keep the composer in step with what the
    // battle was actually run under - notably after a stale preset slug has
    // been quietly resolved to the default.
    'style' => [
        'temperature' => $llmStyle['temperature'],
        'max_tokens'  => $llmStyle['max_tokens'],
        'preset'      => $style['preset'],
    ],
    'arena' => $arena,
    'turn' => [
        'index' => $turnIndex,
        'prompt' => $prompt,
        'response_a' => $publicA['response'],
        'response_b' => $publicB['response'],
        'error_a' => $publicA['error'],
        'error_b' => $publicB['error'],
        'ms_a' => $publicA['latency_ms'],
        'ms_b' => $publicB['latency_ms'],
        'images_a' => $imagesA,
        'images_b' => $imagesB,
        'citations' => $searchResults,
    ],
    'citations' => $searchResults,
    'prompt' => $prompt,
    'model_a' => $publicA,
    'model_b' => $publicB,
    // In a blind battle this is informational only: if a model had to be
    // swapped out, the column is NOT the model the pool originally drew. The
    // client can use it to say so after the vote, when naming is allowed.
    'substituted' => $substituted,
    // Either side failing outright. Reported at the top level so the client does
    // not have to infer it from an empty response, and so a failure cannot be
    // mistaken for a model that simply answered briefly.
    //
    // This used to test side A only, so a battle where B died and A answered was
    // reported as a clean success with one empty column - which reads exactly
    // like a model that declined to reply, and gets counted as a real vote.
    'failed' => !($resultA['ok'] && $resultB['ok']),
    // True when at least one side never produced an answer. The client shows a
    // retry affordance for this rather than letting the visitor vote on a
    // half-empty battle, which would be a measurement error, not a preference.
    'degraded' => !($resultA['ok'] && $resultB['ok']),
    // How long the pool needs before the failed models are worth trying again.
    // Lets the client say "try again shortly" instead of an unexplained failure.
    'retry_after' => health_retry_after([$modelA, $modelB]),
];

// The bare ids stay out of a blind battle for the same reason the names do.
// They used to be returned unconditionally here, which quietly undid the
// anonymisation above: api/models.php maps id -> name, so one follow-up call
// was enough to work out which column is which and steer the vote. Voting
// authenticates with battle_id, so no client legitimately needs them.
if ($revealed) {
    $payload['model_a_id'] = (int) $modelA['id'];
    $payload['model_b_id'] = (int) $modelB['id'];
}

if ($canStream) {
    $sse('done', $payload);
    return;
}
json_response($payload);

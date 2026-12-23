<?php
declare(strict_types=1);

/**
 * GET /api/models.php
 *
 * No id  -> the whole model roster (used by search, direct, compare, admin).
 * id=NN  -> one model plus leaderboard-consistent rank, per-category Elo
 *           standings, and recent battles for model.php.
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/elo.php';
require_once __DIR__ . '/../includes/arena.php';
require_once __DIR__ . '/../includes/bt.php';
require_once __DIR__ . '/../includes/llm.php';
require_once __DIR__ . '/../includes/cache.php';

/* ------------------------------------------------------------------ *
 * Per-category standings and recent battles for the model page.
 *
 * Both replay completed votes in chronological order — the same rules the
 * leaderboard uses — so the numbers here always agree with api/leaderboard.php.
 * Rated vote: not both-bad, not unranked, not a self-battle.
 *
 * These must be declared before the first json_response() call below:
 * json_response() exits, and PHP does not hoist conditionally declared
 * functions, so definitions placed after it would never execute.
 * ------------------------------------------------------------------ */

if (!function_exists('model_completed_votes')) {
    /** @return list<array<string,mixed>> Completed votes, oldest first. */
    function model_completed_votes(object $pdo): array
    {
        $stmt = $pdo->query(
            'SELECT id, model_a_id, model_b_id, winner_id, both_bad, category, voted_at
               FROM votes
              WHERE voted_at IS NOT NULL OR winner_id IS NOT NULL OR both_bad = 1
              ORDER BY id ASC'
        );
        return $stmt === false ? [] : $stmt->fetchAll();
    }
}

if (!function_exists('model_is_rated_vote')) {
    function model_is_rated_vote(array $vote): bool
    {
        if ((int) ($vote['both_bad'] ?? 0) === 1) {
            return false;
        }
        if ((string) ($vote['category'] ?? 'overall') === 'unranked') {
            return false;
        }
        return (int) $vote['model_a_id'] !== (int) $vote['model_b_id'];
    }
}

if (!function_exists('model_vote_outcome')) {
    /** @return 'a'|'b'|'tie'|null */
    function model_vote_outcome(array $vote): ?string
    {
        $winner = $vote['winner_id'] === null ? null : (int) $vote['winner_id'];
        if ($winner === null) {
            return 'tie';
        }
        if ($winner === (int) $vote['model_a_id']) {
            return 'a';
        }
        if ($winner === (int) $vote['model_b_id']) {
            return 'b';
        }
        return null;
    }
}

if (!function_exists('cached_global_standings')) {
    /**
     * Replay every category's rated votes into a global standings map, cached by
     * data version. Same rules as the leaderboard: rated = not both-bad, not
     * unranked, not a self-battle; K=32; start 1000; floor 100.
     *
     * @return array<string,array<int,array{rating:float,wins:int,losses:int,ties:int,battles:int}>>
     */
    function cached_global_standings(object $pdo): array
    {
        $key = 'standings:' . data_version() . '|' . models_fingerprint();
        $cached = cache_get($key);
        if ($cached !== null && isset($cached['standings'])) {
            return $cached['standings'];
        }

        $ratedVotes = array_values(array_filter(
            model_completed_votes($pdo),
            'model_is_rated_vote'
        ));
        $standings = [];
        foreach ($ratedVotes as $vote) {
            $category = (string) ($vote['category'] ?? 'overall');
            $a = (int) $vote['model_a_id'];
            $b = (int) $vote['model_b_id'];
            $outcome = model_vote_outcome($vote);
            if ($outcome === null) {
                continue;
            }

            foreach ([$a, $b] as $mid) {
                $standings[$category][$mid] ??= ['rating' => 1000.0, 'wins' => 0, 'losses' => 0, 'ties' => 0, 'battles' => 0];
            }

            $expectedA = expected_score($standings[$category][$a]['rating'], $standings[$category][$b]['rating']);
            $actualA = $outcome === 'a' ? 1.0 : ($outcome === 'b' ? 0.0 : 0.5);
            $standings[$category][$a]['rating'] = max(100.0, round($standings[$category][$a]['rating'] + ELO_K_FACTOR() * ($actualA - $expectedA), 2));
            $standings[$category][$b]['rating'] = max(100.0, round($standings[$category][$b]['rating'] + ELO_K_FACTOR() * ((1.0 - $actualA) - (1.0 - $expectedA)), 2));
            $standings[$category][$a]['battles']++;
            $standings[$category][$b]['battles']++;
            if ($outcome === 'tie') {
                $standings[$category][$a]['ties']++;
                $standings[$category][$b]['ties']++;
            } elseif ($outcome === 'a') {
                $standings[$category][$a]['wins']++;
                $standings[$category][$b]['losses']++;
            } else {
                $standings[$category][$b]['wins']++;
                $standings[$category][$a]['losses']++;
            }
        }

        cache_set($key, ['standings' => $standings]);
        return $standings;
    }
}

if (!function_exists('model_category_standings')) {
    /**
     * Report the given model's record per category from the cached global
     * standings. Categories with no rated battles for this model are omitted.
     * Cached, so the per-category replay is not repeated on every page view.
     *
     * @return list<array{category:string,battles:int,wins:int,losses:int,ties:int,rating:float}>
     */
    function model_category_standings(object $pdo, array $modelRow, int $modelId): array
    {
        unset($modelRow); // reserved for future per-model filters

        $standings = cached_global_standings($pdo);
        $out = [];
        foreach ($standings as $category => $rows) {
            if (!isset($rows[$modelId])) {
                continue;
            }
            $row = $rows[$modelId];
            $out[] = [
                'category' => $category,
                'battles' => (int) $row['battles'],
                'wins' => (int) $row['wins'],
                'losses' => (int) $row['losses'],
                'ties' => (int) $row['ties'],
                'rating' => round((float) $row['rating'], 1),
            ];
        }
        return $out;
    }
}

if (!function_exists('model_recent_battles')) {
    /**
     * The model's most recent battles, each side's identity revealed because
     * the viewer asked for this model specifically (same policy as search).
     *
     * @return list<array<string,mixed>>
     */
    function model_recent_battles(object $pdo, int $modelId, int $limit = 10): array
    {
        $stmt = $pdo->prepare(
            'SELECT v.id, v.model_a_id, v.model_b_id, v.winner_id, v.prompt, v.category,
                    v.both_bad, v.turns, v.voted_at, v.timestamp,
                    ma.name AS model_a_name, mb.name AS model_b_name
               FROM votes v
               JOIN models ma ON ma.id = v.model_a_id
               JOIN models mb ON mb.id = v.model_b_id
              WHERE (v.model_a_id = :mid OR v.model_b_id = :mid)
                AND v.model_a_id <> v.model_b_id
              ORDER BY v.id DESC'
        );
        $stmt->execute([':mid' => $modelId]);
        $rows = $stmt->fetchAll();

        $out = [];
        foreach (array_slice($rows, 0, max(1, min(50, $limit))) as $row) {
            $aId = (int) $row['model_a_id'];
            $bId = (int) $row['model_b_id'];
            $outcome = model_vote_outcome($row);
            $won = null;
            if ($outcome === 'a') {
                $won = $aId === $modelId;
            } elseif ($outcome === 'b') {
                $won = $bId === $modelId;
            }
            $out[] = [
                'id' => (int) $row['id'],
                'prompt' => truncate((string) $row['prompt'], 160),
                'category' => (string) $row['category'],
                'turns' => (int) $row['turns'],
                'model_a' => ['id' => $aId, 'name' => (string) $row['model_a_name']],
                'model_b' => ['id' => $bId, 'name' => (string) $row['model_b_name']],
                'outcome' => $won === null ? 'tie' : ($won ? 'win' : 'loss'),
                'both_bad' => (int) $row['both_bad'] === 1,
                'voted_at' => $row['voted_at'],
                'timestamp' => $row['timestamp'],
            ];
        }
        return $out;
    }
}

/* ------------------------------------------------------------------ *
 * Request handling
 * ------------------------------------------------------------------ */

handle_cors();
require_method('GET');

$id = validate_int($_GET['id'] ?? null, 1, 1000000);
$q = strtolower(trim((string) ($_GET['q'] ?? '')));
$filterProvider = strtolower(trim((string) ($_GET['provider'] ?? '')));
$filterLicense = strtolower(trim((string) ($_GET['license'] ?? '')));
$filterType = strtolower(trim((string) ($_GET['model_type'] ?? '')));
$filterMaxPrice = isset($_GET['max_price']) && is_numeric($_GET['max_price']) ? (float) $_GET['max_price'] : null;
$filterMinContext = isset($_GET['min_context']) && is_numeric($_GET['min_context']) ? (int) $_GET['min_context'] : null;
$filterReady = isset($_GET['ready']) ? (int) $_GET['ready'] : null;
$pdo = get_db();

// Single model by ID
if ($id !== null) {
    $stmt = $pdo->prepare(
        'SELECT id, name, provider, org, license, params, context_length, release_date,
                elo_rating, bt_rating, wins, losses, ties, active,
                model_type, modalities, is_codename, codename_label,
                input_price_per_1M, output_price_per_1M, min_output_tokens, supports_vision, supports_search,
                api_endpoint, api_key_env_var
           FROM models
          WHERE id = :id
          LIMIT 1'
    );
    $stmt->execute([':id' => $id]);
    $m = $stmt->fetch();

    if ($m === false) {
        json_error('Model not found', 404);
    }

    $total = (int) $m['wins'] + (int) $m['losses'] + (int) $m['ties'];

    // Stored bt_rating is globally refit on every ranked vote (api/vote.php),
    // so it already matches the leaderboard's fit; unplayed models keep 1000.
    $liveBt = isset($m['bt_rating']) && $m['bt_rating'] !== null ? round((float) $m['bt_rating'], 1) : null;

    // Overall rank uses the same ordering as the leaderboard: Elo desc, name asc.
    $rank = 0;
    $totalModels = 0;
    $orderStmt = $pdo->query('SELECT id, name FROM models ORDER BY elo_rating DESC, name ASC');
    foreach ($orderStmt === false ? [] : $orderStmt->fetchAll() as $index => $row) {
        $totalModels++;
        if ((int) $row['id'] === $id) {
            $rank = $index + 1;
        }
    }

    $model = [
        'id' => (int) $m['id'],
        'name' => model_display_name($m),
        'is_codename' => ((int) ($m['is_codename'] ?? 0)) === 1,
        'provider' => $m['provider'],
        'org' => $m['org'] ?: $m['provider'],
        'organization' => $m['org'] ?: $m['provider'],
        'license' => $m['license'] ?: null,
        'params' => $m['params'] ?: null,
        'context_length' => $m['context_length'] !== null ? (int) $m['context_length'] : null,
        'release_date' => $m['release_date'] ?: null,
        'model_type' => (string) ($m['model_type'] ?? 'chat'),
        'modalities' => (string) ($m['modalities'] ?? 'text'),
        'supports_vision' => ((int) ($m['supports_vision'] ?? 0)) === 1,
        'supports_search' => ((int) ($m['supports_search'] ?? 0)) === 1,
        'min_output_tokens' => isset($m['min_output_tokens']) && $m['min_output_tokens'] !== null ? (int) $m['min_output_tokens'] : null,
        'input_price_per_1M' => $m['input_price_per_1M'] !== null ? (float) $m['input_price_per_1M'] : null,
        'output_price_per_1M' => $m['output_price_per_1M'] !== null ? (float) $m['output_price_per_1M'] : null,
        'elo_rating' => round((float) $m['elo_rating'], 1),
        'rating' => round((float) $m['elo_rating'], 1),
        'bt_rating' => $liveBt,
        'wins' => (int) $m['wins'],
        'losses' => (int) $m['losses'],
        'ties' => (int) $m['ties'],
        'total_battles' => $total,
        'win_rate' => $total > 0 ? round(((int) $m['wins'] / $total) * 100, 1) : 0.0,
        'active' => (int) $m['active'],
        'ready' => model_has_key($m) && (int) $m['active'] === 1,
        'rank' => $rank,
        'total_models' => $totalModels,
        'categories' => model_category_standings($pdo, $m, $id),
        'recent_battles' => model_recent_battles($pdo, $id),
    ];

    json_response(['ok' => true, 'model' => $model]);
}

// All models with optional search + arena filter
$arenaFilter = arena_normalize($_GET['arena'] ?? '');
$wantArena = isset($_GET['arena']) && $_GET['arena'] !== '' ? $arenaFilter : null;

// Cache the roster by data version + model fingerprint + the filter set that
// changes the output, so repeated roster loads (search, direct, compare) hit
// the file cache instead of re-scanning and re-filtering 77 models.
$rosterKey = 'models_roster:' . data_version() . '|' . models_fingerprint() . ':' . hash('sha256', json_encode([
    'q' => $q,
    'arena' => $wantArena,
    'provider' => $filterProvider,
    'license' => $filterLicense,
    'type' => $filterType,
    'max_price' => $filterMaxPrice,
    'min_context' => $filterMinContext,
    'ready' => $filterReady,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
$cached = cache_get($rosterKey);
if ($cached !== null && isset($cached['models'])) {
    json_response(['ok' => true, 'models' => $cached['models'], 'q' => $q]);
}

$modelCols = db_columns($pdo, 'models');
$hasMeta = in_array('modalities', $modelCols, true);
$stmt = $pdo->query(
    $hasMeta
    ? 'SELECT id, name, provider, org, license, params, context_length, release_date,
              elo_rating, bt_rating, wins, losses, ties, active,
              modalities, model_type, is_codename, codename_label,
              input_price_per_1M, output_price_per_1M, max_output_tokens, min_output_tokens, supports_vision, supports_search,
              api_endpoint, api_key_env_var
         FROM models
        ORDER BY elo_rating DESC, name ASC'
    : 'SELECT id, name, provider, org, license, params, context_length, release_date,
              elo_rating, wins, losses, ties, active
         FROM models
        ORDER BY elo_rating DESC, name ASC'
);
$out = [];
foreach ($stmt->fetchAll() as $m) {
    $displayName = model_display_name($m);
    $hay = strtolower(($displayName ?? '') . ' ' . ($m['provider'] ?? '') . ' ' . ($m['org'] ?? ''));
    if ($q !== '' && !str_contains($hay, $q)) {
        continue;
    }
    if ($wantArena !== null) {
        $mod = strtolower((string) ($m['modalities'] ?? 'text'));
        $needVision = $wantArena === 'vision';
        if ($needVision && !llm_is_local($m) && ((int) ($m['supports_vision'] ?? 0)) !== 1
            && !in_array(strtolower((string) ($m['provider'] ?? '')), ['openai', 'openrouter', 'google', 'gemini', 'together'], true)) {
            continue;
        }
        if (in_array($wantArena, ['image', 'image-edit', 'video'], true) && !llm_is_local($m)
            && !str_contains($mod, 'image') && !str_contains($mod, 'video')) {
            continue;
        }
    }
    $total = (int) $m['wins'] + (int) $m['losses'] + (int) $m['ties'];

    // Stored bt_rating is globally refit on every ranked vote (api/vote.php),
    // so it already matches the leaderboard's fit; unplayed models keep 1000.
    $liveBt = isset($m['bt_rating']) && $m['bt_rating'] !== null ? round((float) $m['bt_rating'], 1) : null;
    $ready = model_has_key($m) && (int) $m['active'] === 1;
    if ($filterProvider !== '' && strtolower((string) ($m['provider'] ?? '')) !== $filterProvider) {
        continue;
    }
    if ($filterLicense !== '' && !str_contains(strtolower((string) ($m['license'] ?? '')), $filterLicense)) {
        continue;
    }
    if ($filterType !== '' && strtolower((string) ($m['model_type'] ?? 'chat')) !== $filterType) {
        continue;
    }
    if ($filterMaxPrice !== null) {
        $price = $m['input_price_per_1M'] ?? null;
        if ($price !== null && (float) $price > $filterMaxPrice) {
            continue;
        }
    }
    if ($filterMinContext !== null) {
        $ctx = $m['context_length'] ?? null;
        if ($ctx !== null && (int) $ctx < $filterMinContext) {
            continue;
        }
    }
    if ($filterReady === 1 && !$ready) {
        continue;
    }
    if ($filterReady === 0 && $ready) {
        continue;
    }
    $out[] = [
        'id' => (int) $m['id'],
        'name' => $displayName,
        'is_codename' => ((int) ($m['is_codename'] ?? 0)) === 1,
        'provider' => $m['provider'],
        'org' => $m['org'] ?: $m['provider'],
        'organization' => $m['org'] ?: $m['provider'],
        'license' => $m['license'] ?: null,
        'params' => $m['params'] ?: null,
        'context_length' => $m['context_length'] !== null ? (int) $m['context_length'] : null,
        'release_date' => $m['release_date'] ?: null,
        'elo_rating' => round((float) $m['elo_rating'], 1),
        'rating' => round((float) $m['elo_rating'], 1),
        'bt_rating' => isset($m['bt_rating']) ? round((float) $m['bt_rating'], 1) : null,
        'modalities' => (string) ($m['modalities'] ?? 'text'),
        'model_type' => (string) ($m['model_type'] ?? 'chat'),
        'input_price_per_1M' => isset($m['input_price_per_1M']) && $m['input_price_per_1M'] !== null ? (float) $m['input_price_per_1M'] : null,
        'output_price_per_1M' => isset($m['output_price_per_1M']) && $m['output_price_per_1M'] !== null ? (float) $m['output_price_per_1M'] : null,
        'supports_vision' => (int) ($m['supports_vision'] ?? 0),
        'supports_search' => (int) ($m['supports_search'] ?? 0),
        'min_output_tokens' => isset($m['min_output_tokens']) && $m['min_output_tokens'] !== null ? (int) $m['min_output_tokens'] : null,
        'total_battles' => $total,
        'win_rate' => $total > 0 ? round(((int) $m['wins'] / $total) * 100, 1) : 0.0,
        'active' => (int) $m['active'],
        'ready' => $ready,
    ];
}

cache_set($rosterKey, ['models' => $out]);
json_response(['ok' => true, 'models' => $out, 'q' => $q]);

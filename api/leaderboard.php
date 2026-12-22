<?php
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/elo.php';
require_once __DIR__ . '/../includes/bt.php';
require_once __DIR__ . '/../includes/arena.php';

handle_cors();
require_method('GET');

if (!function_exists('ci_bootstrap')) {
    /**
     * 95% bootstrap confidence interval for an Elo rating, in the spirit of the
     * Chatbot Arena paper ("Judging LLM-as-a-Judge", Zheng et al. 2023): resample
     * the model's decided battles with replacement, recompute the rating for
     * every sample, and take the 2.5/97.5 percentiles. Each sampled game is
     * replayed against the opponent's current rating, so the interval reflects
     * opponent strength as well as the model's own record.
     *
     * @param array<int,array{model_a_id:int,model_b_id:int,winner_id:?int}> $ratedVotes
     * @param array<int,float> $ratingsById Current rating per model id.
     * @return array{low:float,high:float}|null Null when the model has no rated battles.
     */
    function ci_bootstrap(array $ratedVotes, int $modelId, array $ratingsById): ?array
    {
        $games = [];
        foreach ($ratedVotes as $vote) {
            $a = (int) $vote['model_a_id'];
            $b = (int) $vote['model_b_id'];
            if ($a !== $modelId && $b !== $modelId) {
                continue;
            }
            // Score from $modelId's perspective: 1 win, 0.5 tie, 0 loss.
            $score = $vote['winner_id'] === null
                ? 0.5
                : ((int) $vote['winner_id'] === $modelId ? 1.0 : 0.0);
            $opponent = $a === $modelId ? $b : $a;
            $games[] = ['score' => $score, 'opponentRating' => (float) ($ratingsById[$opponent] ?? 1000.0)];
        }
        if ($games === []) {
            return null;
        }

        $k = ELO_K_FACTOR();
        $n = count($games);
        // Sample count is env-configurable so a host can trade CI precision for
        // a faster first (uncached) compute. The cached board means this runs
        // once per data version, not per request.
        $sampleCount = max(1, min(500, env_int('CHATAIOPS_CI_SAMPLES', 200)));
        $samples = [];
        for ($r = 0; $r < $sampleCount; $r++) {
            $rating = 1000.0;
            for ($i = 0; $i < $n; $i++) {
                $g = $games[random_int(0, $n - 1)];
                $expected = 1.0 / (1.0 + pow(10.0, ($g['opponentRating'] - $rating) / 400.0));
                $rating += $k * ($g['score'] - $expected);
                if ($rating < 100.0) {
                    $rating = 100.0;
                }
            }
            $samples[] = $rating;
        }
        sort($samples);

        $last = count($samples) - 1;
        $low = round($samples[(int) floor(0.025 * $last)], 1);
        $high = round($samples[(int) ceil(0.975 * $last)], 1);

        // Ensure the actual rating lies within [low, high]
        $actualRating = $ratingsById[$modelId] ?? 1000.0;
        if ($low > $high) {
            // Swap if bounds are inverted due to rounding
            [$low, $high] = [$high, $low];
        }
        if ($actualRating < $low) {
            $low = round($actualRating, 1);
        }
        if ($actualRating > $high) {
            $high = round($actualRating, 1);
        }

        return [
            'low' => $low,
            'high' => $high,
        ];
    }
}

$pdo = get_db();
$q = strtolower(trim((string) ($_GET['q'] ?? '')));
$sort = $_GET['sort'] ?? 'elo';
$sort = in_array($sort, ['elo', 'value'], true) ? $sort : 'elo';
$arena = arena_normalize($_GET['arena'] ?? 'text');
$license = strtolower(trim((string) ($_GET['license'] ?? '')));
$maxPrice = isset($_GET['max_price']) && is_numeric($_GET['max_price']) ? (float) $_GET['max_price'] : null;
$minContext = isset($_GET['min_context']) && is_numeric($_GET['min_context']) ? (int) $_GET['min_context'] : null;
$requestedCategory = strtolower(trim((string) ($_GET['category'] ?? 'overall')));
$category = validate_choice($requestedCategory, array_column(fetch_categories(), 'slug'), 'category') ?? 'overall';

$modelCols = db_columns($pdo, 'models');
$hasPrice = in_array('input_price_per_1M', $modelCols, true);
$modelsStmt = $pdo->query(
    $hasPrice
    ? 'SELECT id, name, provider, org, license, params, context_length, release_date,
              elo_rating, wins, losses, ties, active, input_price_per_1M, output_price_per_1M,
              model_type, modalities, is_codename, codename_label, supports_vision, supports_search
         FROM models
        ORDER BY elo_rating DESC, name ASC'
    : 'SELECT id, name, provider, org, license, params, context_length, release_date,
              elo_rating, wins, losses, ties, active
         FROM models
        ORDER BY elo_rating DESC, name ASC'
);
$models = $modelsStmt === false ? [] : $modelsStmt->fetchAll();

// Show only models that can actually compete in this arena. LMArena lists only
// the eligible pool per arena (e.g. only model_type 'agent' rows in the Agent
// Arena), so an arena's board is never padded with models that can't fight
// there. "overall" text includes chat + router; agents includes only agents.
$models = array_values(array_filter(
    $models,
    static fn (array $m): bool => model_can_fight($m, $arena)
));

// Hide demo models (provider="Local", params="Demo") unless DEMO_MODELS=1 is set
if (env('DEMO_MODELS', '0') !== '1') {
    $models = array_values(array_filter(
        $models,
        static fn (array $m): bool => !(($m['provider'] ?? '') === 'Local' && ($m['params'] ?? '') === 'Demo')
    ));
}

require_once __DIR__ . '/../includes/cache.php';

// The expensive part of this endpoint - the full completed-vote scan, the
// per-model bootstrap confidence intervals, and (for category views) replaying
// category Elo from scratch - depends only on (arena, category) and the current
// data version. Cache the resulting board; the cheap q/license/price/context
// filters are still applied per request below.
$versionKey = data_version() . '|' . models_fingerprint();
// Bump this when board-building logic below changes (e.g. adding the
// model_can_fight arena filter). data_version and models_fingerprint only
// change on data edits, so a code edit alone would otherwise keep serving a
// stale cached board forever.
$codeRevision = 'v2';
$coreKey = 'leaderboard:' . $arena . ':' . $category . ':' . $codeRevision . ':' . $versionKey;
$cacheHit = false;
$core = cache_get($coreKey);
if ($core !== null && isset($core['rows'], $core['btVotes'], $core['decidedBattles'])) {
    $cacheHit = true;
    $rows = $core['rows'];
    $btVotes = $core['btVotes'];
    $decidedBattles = (int) $core['decidedBattles'];
}

if (!$cacheHit) {

$voteCols = db_columns($pdo, 'votes');
$hasArenaCol = $voteCols === [] || in_array('arena_slug', $voteCols, true);
$votesStmt = $pdo->query(
    $hasArenaCol
    ? 'SELECT id, model_a_id, model_b_id, winner_id, both_bad, category, arena_slug
         FROM votes
        WHERE voted_at IS NOT NULL OR winner_id IS NOT NULL OR both_bad = 1
        ORDER BY id ASC'
    : 'SELECT id, model_a_id, model_b_id, winner_id, both_bad, category
         FROM votes
        WHERE voted_at IS NOT NULL OR winner_id IS NOT NULL OR both_bad = 1
        ORDER BY id ASC'
);
$completedVotes = $votesStmt === false ? [] : $votesStmt->fetchAll();

$isRatedVote = static function (array $vote) use ($arena, $hasArenaCol): bool {
    if (((int) ($vote['both_bad'] ?? 0)) === 1) {
        return false;
    }
    if (((string) ($vote['category'] ?? 'overall')) === 'unranked') {
        return false;
    }
    if ($hasArenaCol && isset($vote['arena_slug']) && (string) $vote['arena_slug'] !== '' && (string) $vote['arena_slug'] !== $arena) {
        return false;
    }
    return (int) $vote['model_a_id'] !== (int) $vote['model_b_id'];
};
$ratedVotes = array_values(array_filter($completedVotes, $isRatedVote));

// A vote counts toward a model's "votes" column when it is rated AND the model
// actually took part (mirrors the CI population exactly).
$modelVotes = [];
foreach ($ratedVotes as $vote) {
    $modelVotes[(int) $vote['model_a_id']] = ($modelVotes[(int) $vote['model_a_id']] ?? 0) + 1;
    $modelVotes[(int) $vote['model_b_id']] = ($modelVotes[(int) $vote['model_b_id']] ?? 0) + 1;
}

// Current ratings by id, so the bootstrap can replay games against real
// opponent strength. Overall uses the stored rating; category replays use
// their own standings, set further down.
// Compute ratings only for models with recorded votes.
$ratingsById = [];
foreach ($models as $model) {
    $modelId = (int) $model['id'];
    if (isset($modelVotes[$modelId]) && $modelVotes[$modelId] > 0) {
        $ratingsById[$modelId] = (float) $model['elo_rating'];
    }
}

$modelTotal = static function (array $model): int {
    return (int) $model['wins'] + (int) $model['losses'] + (int) $model['ties'];
};
$winRate = static function (int $wins, int $total): float {
    return $total > 0 ? round(($wins / $total) * 100, 1) : 0.0;
};

// Configurable minimum votes threshold for ranking
$minVotesForRank = env_int('CHATAIOPS_MIN_VOTES_FOR_RANK', 10);

if ($category === 'overall') {
    $rankedModels = array_values(array_filter(
        $models,
        // Exclude active=0 models from the ranked leaderboard
        static fn (array $model): bool => ((int) $model['active']) === 1
    ));
    usort($rankedModels, static function (array $a, array $b): int {
        $rating = (float) $b['elo_rating'] <=> (float) $a['elo_rating'];
        return $rating !== 0 ? $rating : strcmp((string) $a['name'], (string) $b['name']);
    });

    $rows = [];
    foreach ($rankedModels as $model) {
        $total = $modelTotal($model);
        $id = (int) $model['id'];
        $votes = $modelVotes[$id] ?? 0;
        $provisional = $votes < $minVotesForRank;
        $ci = ci_bootstrap($ratedVotes, $id, $ratingsById);
        $rows[] = [
            'id' => $id,
            'name' => model_display_name($model),
            'is_codename' => ((int) ($model['is_codename'] ?? 0)) === 1,
            'provider' => $model['provider'],
            'org' => $model['org'] ?: $model['provider'],
            'organization' => $model['org'] ?: $model['provider'],
            'license' => $model['license'] ?: null,
            'params' => $model['params'] ?: null,
            'context_length' => $model['context_length'] !== null ? (int) $model['context_length'] : null,
            'release_date' => $model['release_date'] ?: null,
            'model_type' => (string) ($model['model_type'] ?? 'chat'),
            'modalities' => (string) ($model['modalities'] ?? 'text'),
            'supports_vision' => ((int) ($model['supports_vision'] ?? 0)) === 1,
            'supports_search' => ((int) ($model['supports_search'] ?? 0)) === 1,
            'rating' => round((float) $model['elo_rating'], 1),
            'rating_ci_low' => $provisional ? null : ($ci['low'] ?? null),
            'rating_ci_high' => $provisional ? null : ($ci['high'] ?? null),
            'input_price_per_1M' => isset($model['input_price_per_1M']) && $model['input_price_per_1M'] !== null ? (float) $model['input_price_per_1M'] : null,
            'output_price_per_1M' => isset($model['output_price_per_1M']) && $model['output_price_per_1M'] !== null ? (float) $model['output_price_per_1M'] : null,
            'votes' => $votes,
            'total_battles' => $total,
            'win_rate' => $winRate((int) $model['wins'], $total),
            'active' => (int) $model['active'],
            'provisional' => $provisional,
            'rank' => $provisional ? null : null, // Will be set after sorting
        ];
    }
        $decidedBattles = count($ratedVotes);
} else {
        $categoryVotes = array_values(array_filter(
            $ratedVotes,
            static fn (array $vote): bool => ((string) ($vote['category'] ?? 'overall')) === $category
        ));

        // Category replay ratings, used as opponent strength inside the CI.
        $categoryRatingsById = [];

    $standings = [];
    foreach ($categoryVotes as $vote) {
        $a = (int) $vote['model_a_id'];
        $b = (int) $vote['model_b_id'];
        $winner = $vote['winner_id'] === null ? null : (int) $vote['winner_id'];
        $outcome = $winner === null ? 'tie' : ($winner === $a ? 'a' : ($winner === $b ? 'b' : null));
        if ($outcome === null) {
            continue;
        }

        foreach ([$a, $b] as $id) {
            $standings[$id] ??= ['rating' => 1000.0, 'wins' => 0, 'losses' => 0, 'ties' => 0, 'battles' => 0];
        }

        $expectedA = expected_score($standings[$a]['rating'], $standings[$b]['rating']);
        $actualA = $outcome === 'a' ? 1.0 : ($outcome === 'b' ? 0.0 : 0.5);
        $standings[$a]['rating'] = max(100.0, round($standings[$a]['rating'] + ELO_K_FACTOR() * ($actualA - $expectedA), 2));
        $standings[$b]['rating'] = max(100.0, round($standings[$b]['rating'] + ELO_K_FACTOR() * ((1.0 - $actualA) - (1.0 - $expectedA)), 2));
        $standings[$a]['battles']++;
        $standings[$b]['battles']++;
        if ($outcome === 'tie') {
            $standings[$a]['ties']++;
            $standings[$b]['ties']++;
        } elseif ($outcome === 'a') {
            $standings[$a]['wins']++;
            $standings[$b]['losses']++;
        } else {
            $standings[$b]['wins']++;
            $standings[$a]['losses']++;
        }
    }

    foreach ($standings as $id => $standing) {
        $categoryRatingsById[$id] = (float) $standing['rating'];
    }

    $modelsById = [];
    foreach ($models as $model) {
        $modelsById[(int) $model['id']] = $model;
    }        $rows = [];
        foreach ($standings as $id => $standing) {
            if (!isset($modelsById[$id])) {
                continue;
            }
            $model = $modelsById[$id];
            $ci = ci_bootstrap($categoryVotes, $id, $categoryRatingsById);
            $rows[] = [
                'id' => $id,
                'name' => model_display_name($model),
                'is_codename' => ((int) ($model['is_codename'] ?? 0)) === 1,
                'provider' => $model['provider'],
                'org' => $model['org'] ?: $model['provider'],
                'organization' => $model['org'] ?: $model['provider'],
                'license' => $model['license'] ?: null,
                'params' => $model['params'] ?: null,
                'context_length' => $model['context_length'] !== null ? (int) $model['context_length'] : null,
                'release_date' => $model['release_date'] ?: null,
                'model_type' => (string) ($model['model_type'] ?? 'chat'),
                'modalities' => (string) ($model['modalities'] ?? 'text'),
                'supports_vision' => ((int) ($model['supports_vision'] ?? 0)) === 1,
                'supports_search' => ((int) ($model['supports_search'] ?? 0)) === 1,
                'rating' => round($standing['rating'], 1),
                'rating_ci_low' => $ci['low'] ?? null,
                'rating_ci_high' => $ci['high'] ?? null,
                'input_price_per_1M' => isset($model['input_price_per_1M']) && $model['input_price_per_1M'] !== null ? (float) $model['input_price_per_1M'] : null,
                'output_price_per_1M' => isset($model['output_price_per_1M']) && $model['output_price_per_1M'] !== null ? (float) $model['output_price_per_1M'] : null,
                'votes' => $standing['battles'],
                'total_battles' => $standing['battles'],
                'win_rate' => $winRate($standing['wins'], $standing['battles']),
                'active' => (int) $model['active'],
            ];
        }
    usort($rows, static function (array $a, array $b): int {
        $rating = (float) $b['rating'] <=> (float) $a['rating'];
        return $rating !== 0 ? $rating : strcmp((string) $a['name'], (string) $b['name']);
    });
    $decidedBattles = count($categoryVotes);
}

    // Keep the Bradley-Terry input alongside the board so the per-request fit
    // below reproduces exactly what the uncached path used.
    $btVotes = isset($categoryVotes) && $category !== 'overall' ? $categoryVotes : $ratedVotes;
    cache_set($coreKey, [
        'rows' => $rows,
        'btVotes' => $btVotes,
        'decidedBattles' => $decidedBattles,
    ]);
}

if ($q !== '') {
    $rows = array_values(array_filter($rows, static function (array $row) use ($q): bool {
        $hay = strtolower($row['name'] . ' ' . $row['provider'] . ' ' . ($row['organization'] ?? ''));
        return str_contains($hay, $q);
    }));
}

// LMArena-parity filters: license, max price, min context.
if ($license !== '') {
    $rows = array_values(array_filter($rows, static function (array $row) use ($license): bool {
        return str_contains(strtolower((string) ($row['license'] ?? '')), $license);
    }));
}
if ($maxPrice !== null) {
    // A ceiling of 0 is the "Free only" option, which makes a definite claim, so
    // it must only match models with a recorded price of exactly zero. Letting
    // unknown-priced models through there is how a paid model ends up sitting in
    // a list labelled "free only".
    //
    // For a real ceiling (max_price > 0) an unknown price is kept: we cannot
    // prove the model is over budget, and hiding most of the roster behind a
    // data gap is worse. The count of unknowns is reported back so the UI can
    // say so instead of implying the list is exhaustive.
    $requireKnownPrice = $maxPrice <= 0.0;
    $rows = array_values(array_filter($rows, static function (array $row) use ($maxPrice, $requireKnownPrice): bool {
        $price = $row['input_price_per_1M'] ?? null;
        if ($price === null || $price === '') {
            return !$requireKnownPrice;
        }
        return (float) $price <= $maxPrice;
    }));
}
if ($minContext !== null) {
    $rows = array_values(array_filter($rows, static function (array $row) use ($minContext): bool {
        if (!isset($row['context_length']) || $row['context_length'] === null) { return true; }
        return (int) $row['context_length'] >= $minContext;
    }));
}

// "Value" sort: rank by quality per dollar of input price (Elo / $ per 1M
// input tokens). Models without a known price sort below all priced models, so
// the list never implies a value ranking for unknown-priced entries. Uses a
// blended per-1M cost (input + output) so a cheap output model can win on value.
if ($sort === 'value') {
    usort($rows, static function (array $a, array $b): int {
        $cost = static function (array $row): ?float {
            $in = $row['input_price_per_1M'] ?? null;
            $out = $row['output_price_per_1M'] ?? null;
            if ($in === null || $in === '' || $out === null || $out === '') {
                return null;
            }
            return (float) $in + (float) $out;
        };
        $ca = $cost($a);
        $cb = $cost($b);
        $va = $ca !== null ? (float) $a['rating'] / max(0.01, $ca) : null;
        $vb = $cb !== null ? (float) $b['rating'] / max(0.01, $cb) : null;
        // Known-price models always beat unknown-price ones.
        if ($va === null && $vb === null) {
            return strcmp((string) $a['name'], (string) $b['name']);
        }
        if ($va === null) { return 1; }
        if ($vb === null) { return -1; }
        $cmp = $vb <=> $va;
        return $cmp !== 0 ? $cmp : strcmp((string) $a['name'], (string) $b['name']);
    });
}

// Bradley-Terry ratings fitted over the same rated votes (null when no votes).
// $btVotes comes from the cached board (or was just computed and cached above);
// the fit itself runs per request over the filtered model ids, exactly as the
// uncached path did.
$btIds = array_map(static fn (array $r): int => (int) $r['id'], $rows);
try {
    $btRatings = bt_ratings_from_votes($btVotes, $btIds);
} catch (Throwable) { $btRatings = []; }
foreach ($rows as &$row) {
    $id = (int) $row['id'];
    $row['bt_rating'] = $btRatings[$id] ?? null;
}
unset($row);

$legacy = [];
foreach ($rows as $index => $row) {
    $legacy[] = [
        'id' => $row['id'],
        'rank' => $index + 1,
        'name' => $row['name'],
        'provider' => $row['provider'],
        'org' => $row['organization'],
        'license' => $row['license'] ?? '—',
        'params' => $row['params'] ?? '—',
        'context_length' => $row['context_length'],
        'release_date' => $row['release_date'] ?? '—',
        'elo_rating' => $row['rating'],
        'rating_ci_low' => $row['rating_ci_low'],
        'rating_ci_high' => $row['rating_ci_high'],
        'votes' => $row['votes'],
        'total' => $row['total_battles'],
        'win_rate' => $row['win_rate'] . '%',
        'active' => $row['active'],
    ];
}

$cats = fetch_categories();
if ($cats === []) {
    $cats = [
        ['slug' => 'overall', 'label' => 'Overall', 'sort_order' => 1],
        ['slug' => 'coding', 'label' => 'Coding', 'sort_order' => 10],
        ['slug' => 'math', 'label' => 'Math', 'sort_order' => 20],
        ['slug' => 'creative', 'label' => 'Creative Writing', 'sort_order' => 50],
    ];
}

$allVotesStmt = $pdo->query('SELECT COUNT(*) AS n FROM votes');
$storedVotes = (int) (($allVotesStmt === false ? [] : $allVotesStmt->fetch())['n'] ?? 0);

$countScalar = static function (string $sql) use ($pdo): int {
    $stmt = $pdo->query($sql);
    $row = $stmt === false ? false : $stmt->fetch();
    return $row === false ? 0 : (int) ((array) $row)['n'] ?? 0;
};
$dataset = [
    'battles' => $storedVotes,
    'voted' => $decidedBattles,
    'turns' => $countScalar('SELECT COUNT(*) AS n FROM battle_turns'),
    'feedback' => $countScalar('SELECT COUNT(*) AS n FROM vote_feedback'),
    'models' => (int) count($rows),
    'categories' => count($cats),
    'by_category' => [],
];

$ratings = array_map(static fn (array $row): float => (float) $row['rating'], $rows);
$activeRows = array_filter($rows, static fn (array $row): bool => $row['active'] === 1);
$stats = [
    'total_models' => count($rows),
    'active_models' => count($activeRows),
    // Corrected: total_battles = all battles started (dataset.battles),
    // total_votes = decided battles (dataset.voted).
    'total_battles' => $dataset['battles'],
    'total_votes' => $dataset['voted'],
    'top_rating' => $ratings === [] ? 0.0 : round(max($ratings), 1),
    'top_model' => $rows[0]['name'] ?? null,
    'average_rating' => $ratings === [] ? 0.0 : round(array_sum($ratings) / count($ratings), 1),
    'models_without_price' => count(array_filter(
        $rows,
        static fn (array $row): bool => ($row['input_price_per_1M'] ?? null) === null
    )),
];

try {
    $catRows = $pdo->query(
        "SELECT c.label AS label, c.slug AS slug, COUNT(v.id) AS total
           FROM categories c
           LEFT JOIN votes v ON v.category = c.slug
          GROUP BY c.slug
          ORDER BY total DESC, c.sort_order ASC"
    )->fetchAll();
    foreach ($catRows as $crow) {
        $dataset['by_category'][] = [
            'label' => (string) $crow['label'],
            'slug' => (string) $crow['slug'],
            'total' => (int) $crow['total'],
        ];
    }
} catch (Throwable) { /* leave by_category empty */ }

jsonResponse([
    'ok' => true,
    'category' => $category,
    'arena' => $arena,
    'arenas' => fetch_arenas(),
    'categories' => $cats,
    'models' => $rows,
    'stats' => $stats,
    'dataset' => $dataset,
    'leaderboard' => $legacy,
    // Echoed so the client renders the active filter set instead of guessing it
    // from its own controls, which can drift when a param is clamped or dropped.
    'filters' => [
        'q' => $q,
        'license' => $license,
        'max_price' => $maxPrice,
        'min_context' => $minContext,
        'sort' => $sort,
        // Whether this slice was narrowed to models with a known price only.
        'price_known_only' => $maxPrice !== null && $maxPrice <= 0.0,
    ],
]);

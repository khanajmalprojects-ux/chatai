<?php
declare(strict_types=1);

/**
 * chataiopensource - Bradley-Terry ratings (LMArena parity).
 *
 * LMArena ranks with Bradley-Terry (logistic) + bootstrap CIs rather than plain
 * Elo. We keep Elo (K=32) as the stored primary rating so existing votes and
 * the replay in includes/elo.php are untouched, and compute BT on read:
 *
 *     P(A beats B) = 1 / (1 + exp(s_A - s_B)),   s_i = log-strength
 *
 * Fitted by the minorization-maximization (MM) algorithm from Hunter (2004),
 * "Mm vs. ML": for each model
 *
 *     s_i = log( W_i / sum_{j != i} C_ij / (P_ij + P_ji) )
 *
 * where W_i is i's points (ties split 0.5/0.5) and C_ij is how many games i
 * played against j. C_ij matters: it is the difference between Bradley-Terry
 * and a naive win-rate. If a model beat three strong opponents it must outrank
 * a model that beat three weak ones with an identical record, and only the
 * pairing count produces that.
 *
 * Strengths are only identifiable up to a constant, so each sweep is centred
 * (mean 0) and the result is mapped onto an Elo-like 1000-centred scale, which
 * keeps BT and Elo directly comparable in the leaderboard.
 */

if (!function_exists('bt_scale')) {
    /** Elo scale divisor: 400 points per e-fold of strength, matching Elo. */
    function bt_scale(): float
    {
        return 400.0;
    }
}

if (!function_exists('bt_base')) {
    /** Ratings are centred here so BT and Elo share an origin. */
    function bt_base(): float
    {
        return 1000.0;
    }
}

if (!function_exists('bt_expected')) {
    /** P(A beats B) from two displayed ratings (used by the UI's "expected"). */
    function bt_expected(float $ratingA, float $ratingB): float
    {
        return 1.0 / (1.0 + pow(10.0, ($ratingB - $ratingA) / bt_scale()));
    }
}

if (!function_exists('bt_fit')) {
    /**
     * Fit BT strengths from a set of rated votes.
     *
     * @param list<array{model_a_id?:mixed,model_b_id?:mixed,winner_id?:mixed}> $ratedVotes
     *        Already filtered to ranked, decided, self-vote-free battles.
     * @param list<int|string> $modelIds Models to score; pairings with anyone
     *        outside this list are ignored so callers can score a filtered
     *        leaderboard slice.
     * @return array<int,float> model id => BT rating centred on 1000.
     */
    function bt_fit(array $ratedVotes, array $modelIds, int $iterations = 200, float $tolerance = 1e-8, float $prior = 0.5): array
    {
        $ids = [];
        foreach ($modelIds as $id) {
            $ids[(int) $id] = (int) $id;
        }
        $ids = array_values($ids);
        if ($ids === []) {
            return [];
        }

        // Aggregate once: W[i] = points, G[i][j] = games between i and j.
        // Aggregating up front turns the O(iterations * votes) inner loop into
        // O(iterations * active_pairs), which matters once there are ~1M votes.
        $wins = array_fill_keys($ids, 0.0);
        $games = []; // "i:j" (i<j) => number of games, symmetric by construction
        $seen = [];  // id => true, models that actually played
        foreach ($ratedVotes as $vote) {
            $a = (int) ($vote['model_a_id'] ?? 0);
            $b = (int) ($vote['model_b_id'] ?? 0);
            if ($a === $b || !isset($wins[$a], $wins[$b])) {
                continue;
            }
            $winner = ($vote['winner_id'] ?? null) === null ? null : (int) $vote['winner_id'];
            $wins[$a] += $winner === null ? 0.5 : ($winner === $a ? 1.0 : 0.0);
            $wins[$b] += $winner === null ? 0.5 : ($winner === $b ? 1.0 : 0.0);
            $key = $a < $b ? "$a:$b" : "$b:$a";
            $games[$key] = ($games[$key] ?? 0) + 1;
            $seen[$a] = true;
            $seen[$b] = true;
        }
        if ($games === []) {
            // Nothing to fit: everyone is average.
            return array_fill_keys($ids, bt_base());
        }

        // Only models that actually played get a strength. A model with no
        // games has an undefined value; including it would drag the centroid
        // around and let the number of unrated entries shift every rating.
        $played = array_values(array_filter($ids, static fn (int $id): bool => isset($seen[$id])));

        // $playedIds is a plain list for the mean; $strength is keyed by id.
        $strength = array_fill_keys($played, 0.0);

        for ($it = 0; $it < $iterations; $it++) {
            $num = $wins;
            $den = array_fill_keys($played, 0.0);
            foreach ($games as $key => $n) {
                [$i, $j] = explode(':', $key);
                $i = (int) $i;
                $j = (int) $j;
                $pi = 1.0 / (1.0 + exp(-($strength[$i] - $strength[$j])));
                $pj = 1.0 - $pi;
                $sum = $pi + $pj;
                if ($sum <= 0.0) {
                    continue;
                }
                $den[$i] += $n / $sum;
                $den[$j] += $n / $sum;
            }

            $next = [];
            foreach ($played as $id) {
                $w = $wins[$id];
                $d = $den[$id];
                if ($d > 0.0) {
                    // Add-alpha smoothing on BOTH sides. Without it a model that
                    // has not won yet sends log() to -INF (or explodes to +INF
                    // after centring), which is a real failure mode with sparse
                    // data: one unlucky model in the pool would shift every
                    // other model's rating because the strengths are only
                    // identifiable up to a common constant. The prior is
                    // symmetric, so a dominant model is bounded above too, and
                    // it vanishes as games accumulate (500 games moves the
                    // rating by under 0.1).
                    $next[$id] = log(($w + $prior) / ($d + $prior));
                } else {
                    $next[$id] = $strength[$id];
                }
            }

            // Identifiability: centre the mean to zero each sweep.
            $mean = array_sum($next) / count($next);
            $delta = 0.0;
            foreach ($next as $id => $value) {
                $value -= $mean;
                $delta = max($delta, abs($value - $strength[$id]));
                $next[$id] = $value;
            }
            $strength = $next;
            if ($delta < $tolerance) {
                break;
            }
        }

        $out = [];
        foreach ($ids as $id) {
            $s = $strength[$id] ?? 0.0;
            $out[$id] = round(bt_base() + (bt_scale() / log(10)) * $s, 1);
        }
        return $out;
    }
}

if (!function_exists('bt_ratings_from_votes')) {
    /**
     * @param list<array<string,mixed>> $ratedVotes Already filtered rated votes.
     * @param list<int|string> $modelIds
     * @return array<int,float>
     */
    function bt_ratings_from_votes(array $ratedVotes, array $modelIds): array
    {
        return bt_fit($ratedVotes, $modelIds);
    }
}

if (!function_exists('bt_rated_votes')) {
    /**
     * Rated votes for BT/Elo replays: completed, not both-bad, not unranked,
     * not a self-battle. One rule everywhere so the leaderboard, model page
     * and post-vote refresh always agree.
     *
     * @return list<array<string,mixed>>
     */
    function bt_rated_votes(object $pdo): array
    {
        $stmt = $pdo->query(
            'SELECT id, model_a_id, model_b_id, winner_id, both_bad, category, arena_slug
               FROM votes
              WHERE voted_at IS NOT NULL OR winner_id IS NOT NULL OR both_bad = 1
              ORDER BY id ASC'
        );
        $out = [];
        foreach ($stmt === false ? [] : $stmt->fetchAll() as $vote) {
            if (((int) ($vote['both_bad'] ?? 0)) === 1) {
                continue;
            }
            if (((string) ($vote['category'] ?? 'overall')) === 'unranked') {
                continue;
            }
            if ((int) $vote['model_a_id'] === (int) $vote['model_b_id']) {
                continue;
            }
            $out[] = $vote;
        }
        return $out;
    }
}

if (!function_exists('bt_refresh_models')) {
    /**
     * Refit Bradley-Terry over rated votes and persist bt_rating for the given
     * models. Called after each ranked vote so the stored column tracks the
     * leaderboard without a cron job. Never throws: scoring must not break
     * voting. Aggregation up front keeps this cheap deep into six figures of
     * votes, at which point it belongs in a background job.
     *
     * @param list<array<string,mixed>> $ratedVotes Already filtered rated votes.
     * @param list<int> $modelIds
     */
    function bt_refresh_models(object $pdo, array $ratedVotes, array $modelIds): void
    {
        try {
            $ratings = bt_fit($ratedVotes, $modelIds);
            if ($ratings === []) {
                return;
            }
            $update = $pdo->prepare('UPDATE models SET bt_rating = ? WHERE id = ?');
            foreach ($ratings as $id => $rating) {
                $update->execute([$rating, $id]);
            }
        } catch (Throwable $e) {
            error_log('BT refresh failed: ' . $e->getMessage());
        }
    }
}

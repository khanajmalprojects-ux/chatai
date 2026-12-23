<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

/**
 * chataiopensource - Elo rating maths.
 *
 * expected_score(ra, rb) = 1 / (1 + 10 ^ ((rb - ra) / 400))
 * update_rating(r, e, a, k) = r + k * (a - e)
 *
 * Score for model A: 1 = A wins, 0.5 = tie, 0 = A loses.
 */

if (!function_exists('ELO_DEFAULT_RATING')) {
    /** Initial rating assigned to a brand new model. */
    function ELO_DEFAULT_RATING(): float
    {
        return 1000.0;
    }
}

if (!function_exists('ELO_K_FACTOR')) {
    /** K-factor, fixed at 32 by the project spec. */
    function ELO_K_FACTOR(): float
    {
        return 32.0;
    }
}

if (!function_exists('expected_score')) {
    /**
     * Probability that the player rated $ratingA beats a player rated $ratingB.
     */
    function expected_score(float $ratingA, float $ratingB): float
    {
        return 1.0 / (1.0 + pow(10.0, ($ratingB - $ratingA) / 400.0));
    }
}

if (!function_exists('actual_score')) {
    /**
     * Score earned by model A. $outcome is one of: 'a', 'b', 'tie'.
     *
     * @return float|null null when $outcome is not recognised
     */
    function actual_score(string $outcome): ?float
    {
        return match (strtolower(trim($outcome))) {
            'a'     => 1.0,
            'b'     => 0.0,
            'tie'   => 0.5,
            default => null,
        };
    }
}

if (!function_exists('update_rating')) {
    /**
     * Standard Elo K-factor update.
     */
    function update_rating(float $rating, float $expected, float $actual, ?float $k = null): float
    {
        $k ??= ELO_K_FACTOR();
        return $rating + $k * ($actual - $expected);
    }
}

if (!function_exists('k_factor')) {
    /**
     * Single source of truth for the K-factor.
     *
     * Provisional scaling (a larger K for models with few games) was tried and
     * removed: the spec fixes K at 32, and api/vote.php passes 32 explicitly to
     * update_rating(). Returning anything else here would make apply_elo_vote()
     * and api/vote.php disagree on the same vote. Keep this in lockstep with
     * ELO_K_FACTOR() and the literal in api/vote.php.
     */
    function k_factor(int $gamesPlayed): float
    {
        return ELO_K_FACTOR();
    }
}

if (!function_exists('elo_replay_standings')) {
    /**
     * Rebuild per-model Elo standings from one already-filtered vote set.
     *
     * @param array<int,array{model_a_id:int|string,model_b_id:int|string,winner_id:int|string|null}> $votes
     * @return array<int,array{rating:float,wins:int,losses:int,ties:int,battles:int}>
     */
    function elo_replay_standings(array $votes): array
    {
        $standings = [];
        foreach ($votes as $vote) {
            if (!is_array($vote)) {
                continue;
            }

            $modelAId = (int) ($vote['model_a_id'] ?? 0);
            $modelBId = (int) ($vote['model_b_id'] ?? 0);
            if ($modelAId <= 0 || $modelBId <= 0 || $modelAId === $modelBId) {
                continue;
            }

            $winnerId = ($vote['winner_id'] ?? null) === null ? null : (int) $vote['winner_id'];
            $outcome = $winnerId === null
                ? 'tie'
                : ($winnerId === $modelAId ? 'a' : ($winnerId === $modelBId ? 'b' : null));
            if ($outcome === null) {
                continue;
            }

            foreach ([$modelAId, $modelBId] as $modelId) {
                $standings[$modelId] ??= [
                    'rating' => ELO_DEFAULT_RATING(),
                    'wins' => 0,
                    'losses' => 0,
                    'ties' => 0,
                    'battles' => 0,
                ];
            }

            $actualA = actual_score($outcome);
            if ($actualA === null) {
                continue;
            }
            $expectedA = expected_score($standings[$modelAId]['rating'], $standings[$modelBId]['rating']);
            $standings[$modelAId]['rating'] = max(
                100.0,
                round(update_rating($standings[$modelAId]['rating'], $expectedA, $actualA), 2)
            );
            $standings[$modelBId]['rating'] = max(
                100.0,
                round(update_rating($standings[$modelBId]['rating'], 1.0 - $expectedA, 1.0 - $actualA), 2)
            );
            $standings[$modelAId]['battles']++;
            $standings[$modelBId]['battles']++;

            if ($outcome === 'tie') {
                $standings[$modelAId]['ties']++;
                $standings[$modelBId]['ties']++;
            } elseif ($outcome === 'a') {
                $standings[$modelAId]['wins']++;
                $standings[$modelBId]['losses']++;
            } else {
                $standings[$modelBId]['wins']++;
                $standings[$modelAId]['losses']++;
            }
        }

        return $standings;
    }
}

if (!function_exists('apply_elo_vote')) {
    /**
     * Compute both models' new ratings for a single vote.
     *
     * @param array{id:int,elo_rating:float|int|string,wins:int,losses:int,ties:int} $modelA
     * @param array{id:int,elo_rating:float|int|string,wins:int,losses:int,ties:int} $modelB
     * @param string $outcome 'a' | 'b' | 'tie' from model A's perspective.
     * @return array{rating_a:float,rating_b:float,delta_a:float,delta_b:float,expected_a:float,expected_b:float,actual_a:float,actual_b:float,winner_id:?int,k_a:float,k_b:float}
     */
    function apply_elo_vote(array $modelA, array $modelB, string $outcome): array
    {
        $ratingA = (float) $modelA['elo_rating'];
        $ratingB = (float) $modelB['elo_rating'];
        $actualA = actual_score($outcome);
        if ($actualA === null) {
            throw new InvalidArgumentException('Unknown vote outcome: ' . $outcome);
        }
        $actualB = 1.0 - $actualA;

        $gamesA = (int) $modelA['wins'] + (int) $modelA['losses'] + (int) $modelA['ties'];
        $gamesB = (int) $modelB['wins'] + (int) $modelB['losses'] + (int) $modelB['ties'];

        $expectedA = expected_score($ratingA, $ratingB);
        $expectedB = 1.0 - $expectedA;

        $newA = max(100.0, round(update_rating($ratingA, $expectedA, $actualA, k_factor($gamesA)), 2));
        $newB = max(100.0, round(update_rating($ratingB, $expectedB, $actualB, k_factor($gamesB)), 2));

        $winnerId = match ($outcome) {
            'a'     => (int) $modelA['id'],
            'b'     => (int) $modelB['id'],
            default => null,
        };

        return [
            'rating_a'   => $newA,
            'rating_b'   => $newB,
            'delta_a'    => round($newA - $ratingA, 2),
            'delta_b'    => round($newB - $ratingB, 2),
            'expected_a' => round($expectedA, 4),
            'expected_b' => round($expectedB, 4),
            'actual_a'   => $actualA,
            'actual_b'   => $actualB,
            'winner_id'  => $winnerId,
            'k_a'        => k_factor($gamesA),
            'k_b'        => k_factor($gamesB),
        ];
    }
}

if (!function_exists('process_vote')) {
    /**
     * Back-compat wrapper for the original api/ layer, which expected
     * ['model_a' => ['new_elo' => float, 'elo_change' => float], 'model_b' => [...]]
     * or ['error' => string] on failure.
     *
     * IMPORTANT: this deliberately does NOT open a transaction and does NOT
     * insert into `votes` - api/vote.php already owns both. It only reads the
     * two models inside the caller's transaction and writes the new ratings,
     * so the vote row and the Elo change commit or roll back together.
     *
     * @param int $modelAId
     * @param int $modelBId
     * @param string $winner 'a' | 'b' | 'tie' from model A's perspective
     * @return array{model_a?:array{new_elo:float,elo_change:float},model_b?:array{new_elo:float,elo_change:float},error?:string}
     */
    function process_vote(int $modelAId, int $modelBId, string $winner): array
    {
        if ($modelAId === $modelBId) {
            return ['error' => 'A battle needs two different models.'];
        }
        if (actual_score($winner) === null) {
            return ['error' => 'Vote must be one of: a, b, tie.'];
        }

        try {
            $stmt = db()->prepare('SELECT id, elo_rating, wins, losses, ties FROM models WHERE id IN (:a, :b)');
            $stmt->execute([':a' => $modelAId, ':b' => $modelBId]);
        } catch (Throwable $e) {
            return ['error' => 'Could not read the models table: ' . $e->getMessage()];
        }

        $rows = [];
        foreach ($stmt->fetchAll() as $row) {
            $rows[(int) $row['id']] = $row;
        }
        if (!isset($rows[$modelAId], $rows[$modelBId])) {
            return ['error' => 'One or both models no longer exist.'];
        }

        try {
            $elo = apply_elo_vote($rows[$modelAId], $rows[$modelBId], $winner);
        } catch (Throwable $e) {
            return ['error' => 'Elo calculation failed: ' . $e->getMessage()];
        }

        $countersA = vote_counters($rows[$modelAId], $winner === 'a' ? 'win' : ($winner === 'b' ? 'loss' : 'tie'));
        $countersB = vote_counters($rows[$modelBId], $winner === 'b' ? 'win' : ($winner === 'a' ? 'loss' : 'tie'));

        $update = db()->prepare(
            'UPDATE models
                SET elo_rating = :elo, wins = :wins, losses = :losses, ties = :ties
              WHERE id = :id'
        );

        try {
            $update->execute([
                ':elo' => $elo['rating_a'], ':wins' => $countersA['wins'],
                ':losses' => $countersA['losses'], ':ties' => $countersA['ties'],
                ':id' => $modelAId,
            ]);
            $update->execute([
                ':elo' => $elo['rating_b'], ':wins' => $countersB['wins'],
                ':losses' => $countersB['losses'], ':ties' => $countersB['ties'],
                ':id' => $modelBId,
            ]);
        } catch (Throwable $e) {
            return ['error' => 'Could not update Elo ratings: ' . $e->getMessage()];
        }

        return [
            'model_a' => ['new_elo' => $elo['rating_a'], 'elo_change' => $elo['delta_a']],
            'model_b' => ['new_elo' => $elo['rating_b'], 'elo_change' => $elo['delta_b']],
        ];
    }
}

if (!function_exists('elo_from_history')) {
    /**
     * Recompute every rating from scratch by replaying votes oldest-first.
     * Used to repair ratings after manual edits.
     *
     * @return array<int,float> model id => rating
     */
    function elo_from_history(PDO $pdo): array
    {
        $stmt = $pdo->query('SELECT id, elo_rating FROM models');
        $ratings = [];
        foreach ($stmt === false ? [] : $stmt->fetchAll() as $row) {
            $ratings[(int) $row['id']] = (float) $row['elo_rating'];
        }

        $votes = $pdo->query('SELECT model_a_id, model_b_id, winner_id FROM votes ORDER BY id ASC');
        foreach ($votes === false ? [] : $votes->fetchAll() as $vote) {
            $a = (int) $vote['model_a_id'];
            $b = (int) $vote['model_b_id'];
            if (!isset($ratings[$a], $ratings[$b])) {
                continue;
            }
            $winner = $vote['winner_id'] === null ? null : (int) $vote['winner_id'];
            $outcome = $winner === null ? 'tie' : ($winner === $a ? 'a' : 'b');

            $expectedA = expected_score($ratings[$a], $ratings[$b]);
            $actualA = actual_score($outcome) ?? 0.5;
            $ratings[$a] = max(100.0, round($ratings[$a] + ELO_K_FACTOR() * ($actualA - $expectedA), 2));
            $ratings[$b] = max(100.0, round($ratings[$b] + ELO_K_FACTOR() * ((1.0 - $actualA) - (1.0 - $expectedA)), 2));
        }

        return $ratings;
    }
}

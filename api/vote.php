<?php
/**
 * POST /api/vote.php
 * { battle_id, winner: a|b|tie|both_bad }
 *
 * Battles must first be created by api/chat.php. Model IDs, prompts, and
 * responses are read from that battle row rather than trusted from the vote
 * request.
 */
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/elo.php';
require_once __DIR__ . '/../includes/bt.php';
require_once __DIR__ . '/../includes/helpers.php';

require_method('POST');
require_proxy();

if (!rate_limit('vote_' . client_ip(), 30, 60)) {
    api_error('RATE_LIMIT', 'Rate limit exceeded. Please try again later.', 429, ['retry_after' => 60]);
}

$data = chatai_read_json_body();
$winner = strtolower(trim((string) ($data['winner'] ?? $data['vote'] ?? '')));
if (!in_array($winner, ['a', 'b', 'tie', 'both_bad'], true)) {
    api_error('INVALID_WINNER', 'Winner must be "a", "b", "tie", or "both_bad".', 400);
}

$pdo = get_db();
$battleId = (int) ($data['battle_id'] ?? 0);
if ($battleId <= 0) {
    api_error('MISSING_BATTLE_ID', 'A battle_id from api/chat.php is required.', 400);
}
$battle = fetch_battle($battleId);
if ($battle === null) {
    api_error('BATTLE_NOT_FOUND', 'Battle not found.', 404);
}

$modelAId = (int) $battle['model_a_id'];
$modelBId = (int) $battle['model_b_id'];
if ($modelAId <= 0 || $modelBId <= 0 || $modelAId === $modelBId) {
    api_error('NOT_VOTABLE', 'This battle does not contain two votable models.', 400);
}
if (battle_is_voted($battle)) {
    api_error('ALREADY_VOTED', 'This battle has already been voted on.', 409);
}
$ranked = (($battle['category'] ?? 'overall') !== 'unranked');

// Per-IP vote integrity controls. Run before the claim so we can reject
// early without touching the DB when the cap is already exceeded.
$ipHash = hash('sha256', client_ip() . env('CHATAIOPS_VOTE_SALT', 'chataiopensource-vote-salt-change-me'));
$integrity = vote_integrity_check($ipHash, $modelAId, $modelBId);
if (!$integrity['allowed']) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(429);
    header('Retry-After: 86400');
    header('X-Vote-Remaining: ' . max(0, $integrity['remaining']));
    header('X-Vote-Reset: ' . (time() + 86400));
    echo json_encode([
        'ok' => false,
        'error' => $integrity['reason'] ?? 'daily vote cap reached',
        'ranked' => $ranked,
    ]);
    exit;
}

// A battle with no usable response on either side must not be votable: it would
// let a script farm Elo by voting on battles whose models errored out, and the
// vote would be recorded against a pair the user never actually compared.
$hasResponse = false;
$turnStmt = $pdo->prepare(
    "SELECT 1 FROM battle_turns
      WHERE battle_id = :id
        AND ((response_a IS NOT NULL AND TRIM(response_a) <> '')
          OR (response_b IS NOT NULL AND TRIM(response_b) <> ''))
      LIMIT 1"
);
$turnStmt->execute([':id' => $battleId]);
if ($turnStmt->fetch() !== false) {
    $hasResponse = true;
}
if (!$hasResponse) {
    api_error('NO_RESPONSES', 'This battle has no responses to compare yet.', 409);
}

$bothBad = $winner === 'both_bad' ? 1 : 0;
$eloWinner = $winner === 'both_bad' ? 'tie' : $winner;
$applyElo = $ranked && $modelAId !== $modelBId && $winner !== 'both_bad';

$winnerId = null;
if ($eloWinner === 'a') {
    $winnerId = $modelAId;
} elseif ($eloWinner === 'b') {
    $winnerId = $modelBId;
}

// Unique per-attempt claim token. Written by the same UPDATE that marks the
// battle voted, then read back after commit. See migrations/20260929_vote_token.php
// for why the guarded UPDATE alone cannot be verified on the sqlite3-CLI
// fallback (statements are buffered until commit, so rowCount() is unusable and
// CURRENT_TIMESTAMP only has 1-second resolution).
$claimToken = bin2hex(random_bytes(16));

$newA = 0.0;
$newB = 0.0;
$deltaA = 0.0;
$deltaB = 0.0;
$voteId = $battleId;

$pdo->beginTransaction();
try {
    // Re-read the model rows *inside* the transaction. The pre-flight read above
    // happened before we held the claim, so its ratings may already be stale;
    // Elo is computed from whatever is current at the moment we win the row.
    $stmt = $pdo->prepare('SELECT id, name, provider, org, license, elo_rating, wins, losses, ties, is_codename, codename_label FROM models WHERE id = ?');
    $stmt->execute([$modelAId]);
    $modelA = $stmt->fetch();
    $stmt->execute([$modelBId]);
    $modelB = $stmt->fetch();
    if (!$modelA || !$modelB) {
        // Do not exit with the transaction still open: json_response() calls
        // exit(), which would leave a PDO transaction dangling until the
        // connection closes. Roll back explicitly and report after.
        $pdo->rollBack();
        api_error('MODEL_NOT_FOUND', 'One or both models were not found.', 404);
    }

    // Claim the row. The WHERE clause is the compare-and-swap: it only matches a
    // row that is still unvoted, so of two concurrent requests exactly one
    // writes a token and the other writes nothing. (battle_is_voted() alone was
    // only ever a pre-flight check - two requests could both pass it.)
    //
    // `winner_id IS NULL` and `both_bad = 0` are both needed: a `tie` leaves
    // winner_id NULL forever, so voted_at is the only reliable "has a vote"
    // marker, and both_bad must be 0 for an untouched row.
    $claim = $pdo->prepare(
        'UPDATE votes
            SET winner_id = :winner_id,
                both_bad = :both_bad,
                voted_at = CURRENT_TIMESTAMP,
                vote_token = :token
          WHERE id = :id
            AND vote_token IS NULL
            AND voted_at IS NULL
            AND winner_id IS NULL
            AND both_bad = 0'
    );
    $claim->execute([
        ':winner_id' => $winnerId,
        ':both_bad'  => $bothBad,
        ':token'     => $claimToken,
        ':id'        => $battleId,
    ]);

    if ($applyElo) {
        $elo = apply_elo_vote($modelA, $modelB, $eloWinner);
        $newA = $elo['rating_a'];
        $newB = $elo['rating_b'];
        $deltaA = $elo['delta_a'];
        $deltaB = $elo['delta_b'];
        $winnerId = $elo['winner_id'];

        $countersA = vote_counters($modelA, $eloWinner === 'a' ? 'win' : ($eloWinner === 'b' ? 'loss' : 'tie'));
        $countersB = vote_counters($modelB, $eloWinner === 'b' ? 'win' : ($eloWinner === 'a' ? 'loss' : 'tie'));

        $update = $pdo->prepare('UPDATE models SET elo_rating = ?, wins = ?, losses = ?, ties = ? WHERE id = ?');
        $update->execute([$newA, $countersA['wins'], $countersA['losses'], $countersA['ties'], $modelAId]);
        $update->execute([$newB, $countersB['wins'], $countersB['losses'], $countersB['ties'], $modelBId]);
    } else {
        // Unranked / both_bad: still report the current ratings so the client's
        // reveal panel can show them.
        $newA = (float) $modelA['elo_rating'];
        $newB = (float) $modelB['elo_rating'];
    }

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    api_error('VOTE_FAILED', 'Failed to record vote: ' . $e->getMessage(), 500);
}

// Post-commit arbitration. Only now is the write visible and the token readable.
$persisted = fetch_battle($battleId);
if ($persisted === null) {
    api_error('VOTE_FAILED', 'The vote could not be saved. Please try again.', 500);
}
$persistedToken = (string) ($persisted['vote_token'] ?? '');
if ($persistedToken === '') {
    // Our UPDATE wrote nothing and nobody else's is visible: the row is still
    // unclaimed. Treat as a transient failure rather than a lost race.
    api_error('VOTE_FAILED', 'The vote could not be saved. Please try again.', 500);
}
if (!hash_equals($claimToken, $persistedToken)) {
    // Another request claimed this battle first. Its vote stands; ours is a
    // no-op. Report 409 and, importantly, do NOT report our ratings as the new
    // ones - the other vote's deltas are the real ones.
    api_error('ALREADY_VOTED', 'This battle has already been voted on.', 409, [
        'success' => false,
        'battle_id' => $battleId,
    ]);
}

// Invalidate leaderboard/standings caches. Runs after the claim is settled so
// a lost race (answered 409 above) never clears the cache for a vote that did
// not land.
bump_data_version();

// Record the vote in the integrity table (post-commit, so we never block voting).
vote_integrity_record($ipHash, $modelAId, $modelBId);

$displayA = model_display_name($modelA);
$displayB = model_display_name($modelB);

$message = match ($winner) {
    'a' => 'Response A was the better answer.',
    'b' => 'Response B was the better answer.',
    'tie' => 'The responses were judged equally good.',
    'both_bad' => 'Both responses were flagged as unusable and excluded from the ratings.',
};

json_response([
    'ok' => true,
    'success' => true,
    'ranked' => $applyElo,
    'winner' => $winner,
    'message' => $message,
    'battle_id' => $battleId,
    'vote_id' => (int) $voteId,
    'model_a' => [
        'id' => $modelAId,
        'name' => $displayA,
        'provider' => $modelA['provider'],
        'org' => $modelA['org'] ?: $modelA['provider'],
        'organization' => $modelA['org'] ?: $modelA['provider'],
        'license' => $modelA['license'] ?: null,
        'rating' => round($newA, 1),
        'delta' => round($deltaA, 1),
        'elo_rating' => round($newA, 1),
        'elo_change' => round($deltaA, 1),
        'elo_diff' => round($deltaA, 1),
    ],
    'model_b' => [
        'id' => $modelBId,
        'name' => $displayB,
        'provider' => $modelB['provider'],
        'org' => $modelB['org'] ?: $modelB['provider'],
        'organization' => $modelB['org'] ?: $modelB['provider'],
        'license' => $modelB['license'] ?: null,
        'rating' => round($newB, 1),
        'delta' => round($deltaB, 1),
        'elo_rating' => round($newB, 1),
        'elo_change' => round($deltaB, 1),
        'elo_diff' => round($deltaB, 1),
    ],
]);

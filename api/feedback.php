<?php
/**
 * POST /api/feedback.php   { battle_id, reasons: ["more_coherent", ...] }
 * GET  /api/feedback.php?battle_id=N
 *
 * The "why did you pick that one?" step LMArena shows after a vote. It enriches
 * the dataset and never affects a rating: nothing here touches models.elo_rating
 * or the vote itself.
 *
 * Reasons are looked up by slug against the vote_reasons table and filtered to
 * the set that makes sense for how the battle was actually decided, so a client
 * cannot attach a "cut off / incomplete" reason to a normal win. The battle id is
 * resolved to its own row, so the client never gets to say which reasons apply.
 *
 * Writes are idempotent (INSERT OR IGNORE against a UNIQUE(vote_id,
 * reason_slug)), so a client retrying a request that timed out does not create
 * duplicate rows.
 */
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/style.php';

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    json_error('Method not allowed. Use GET or POST.', 405);
}
require_proxy();

if (!rate_limit('feedback_' . client_ip(), 30, 60)) {
    json_error('Rate limit exceeded. Please try again later.', 429);
}

$pdo = get_db();

// Both verbs need a battle id; POST reads it from the body, GET from the query.
$rawId = $method === 'GET'
    ? ($_GET['battle_id'] ?? null)
    : (chatai_read_json_body()['battle_id'] ?? null);

$battleId = (int) $rawId;
if ($battleId <= 0) {
    json_error('A positive battle_id is required.', 400);
}

$battle = fetch_battle($battleId);
if ($battle === null) {
    json_error('Battle not found.', 404);
}

// Feedback describes a decision, so there has to have been one. An unvoted
// battle is rejected rather than silently recorded, otherwise a stray request
// could attach reasons to a battle that is still open.
if (!battle_is_voted($battle)) {
    json_error('You can only give feedback on a battle you have already voted on.', 409);
}

$context = style_feedback_context($battle);
$outcome = match ($context) {
    'both_bad' => 'both_bad',
    'tie'      => 'tie',
    default    => 'winner',
};
$available = style_feedback_reasons($outcome);

if ($method === 'GET') {
    $stmt = $pdo->prepare('SELECT reason_slug FROM vote_feedback WHERE vote_id = ? ORDER BY reason_slug');
    $stmt->execute([$battleId]);
    $selected = array_map('strval', array_column($stmt->fetchAll(), 'reason_slug'));

    json_response([
        'ok'       => true,
        'battle_id'=> $battleId,
        'context'  => $context,
        'outcome'  => $outcome,
        'reasons'  => $available,
        'selected' => $selected,
    ]);
}

/* ------------------------------------------------------------------ *
 * POST
 * ------------------------------------------------------------------ */

$data = chatai_read_json_body();
$rawReasons = $data['reasons'] ?? ($data['reason'] ?? []);
if (is_string($rawReasons)) {
    // Accept a single reason as a bare string; the UI sends a list.
    $rawReasons = [$rawReasons];
}
if (!is_array($rawReasons)) {
    json_error('reasons must be an array of reason slugs.', 400);
}
if (count($rawReasons) > 20) {
    json_error('Too many reasons in one request.', 400);
}

// Only reasons that exist *and* apply to this outcome are accepted. Unknown
// slugs are dropped rather than rejected so a stale client build still records
// the reasons it does know about.
$allowed = array_column($available, 'slug');
$accepted = [];
$rejected = [];
foreach ($rawReasons as $raw) {
    if (!is_scalar($raw) || is_bool($raw)) {
        continue;
    }
    $slug = strtolower(trim((string) $raw));
    if ($slug === '') {
        continue;
    }
    if (in_array($slug, $accepted, true)) {
        continue; // Collapse duplicates before they reach the UNIQUE index.
    }
    if (in_array($slug, $allowed, true)) {
        $accepted[] = $slug;
    } else {
        $rejected[] = $slug;
    }
}

if ($accepted === []) {
    json_error('None of those reasons apply to this vote.', 400, [
        'rejected' => $rejected,
        'allowed'  => $allowed,
    ]);
}

try {
    $insert = $pdo->prepare(
        'INSERT OR IGNORE INTO vote_feedback (vote_id, reason_slug) VALUES (:vote, :slug)'
    );
    $pdo->beginTransaction();
    foreach ($accepted as $slug) {
        $insert->execute([':vote' => $battleId, ':slug' => $slug]);
    }
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    json_error('Could not save the feedback: ' . $e->getMessage(), 500);
}

// Re-read rather than trusting the buffered writes, for the same reason
// api/vote.php verifies its own post-condition: on the CliSqlite fallback the
// statements are only flushed at commit().
$stmt = $pdo->prepare('SELECT reason_slug FROM vote_feedback WHERE vote_id = ? ORDER BY reason_slug');
$stmt->execute([$battleId]);
$saved = array_map('strval', array_column($stmt->fetchAll(), 'reason_slug'));

json_response([
    'ok'        => true,
    'success'   => true,
    'battle_id' => $battleId,
    'context'   => $context,
    'saved'     => $saved,
    'rejected'  => $rejected,
]);

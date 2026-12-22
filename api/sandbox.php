<?php
/**
 * Coding Sandbox API.
 *
 * POST /api/sandbox.php
 *   Build (or iterate on) a sandbox project with two agents.
 *   Body: { prompt, followup?, session_id?, model_a?, model_b? }
 *   Returns a session id and, per side, the file tree (with contents), the
 *   agent step transcript, and whether the project is a demo fill (synthetic).
 *
 * POST /api/sandbox.php?action=vote
 *   Record a vote for a session. Body: { session_id, winner: a|b|tie|both_bad }
 *   One vote per session; a second vote is rejected with 409.
 *
 * GET /api/sandbox.php?session_id=...&reveal=1
 *   Reveal the two models that built a session. Gated server-side: the
 *   identities are returned only when a vote row exists for the session.
 *
 * The sandbox is standalone: it does not create a `votes` row and does not
 * feed the Elo leaderboard. Votes are persisted in `sandbox_votes`. Model
 * identities are kept off the build response so a viewer stays blind until
 * they decide, and the reveal gate is enforced here, not in the browser.
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/llm.php';
require_once __DIR__ . '/../includes/agent.php';
require_once __DIR__ . '/../includes/sandbox.php';

if (!function_exists('sandbox_resolve_model')) {
    /**
     * @return array<string,mixed>|null
     */
    function sandbox_resolve_model($id, string $demoApiId): ?array
    {
        $idInt = is_numeric($id) ? (int) $id : null;
        if ($idInt !== null) {
            $row = db_row(
                "SELECT * FROM models WHERE id = :id AND active = 1 AND model_type = 'agent' LIMIT 1",
                [':id' => $idInt]
            );
            if ($row !== null) {
                return $row;
            }
        }
        return db_row(
            "SELECT * FROM models WHERE api_model_id = :a AND active = 1 AND model_type = 'agent' LIMIT 1",
            [':a' => $demoApiId]
        ) ?: null;
    }
}

if (!function_exists('sandbox_side_payload')) {
    /**
     * Run one side of a sandbox build. Returns the side payload with files,
     * steps, and synthetic flag.
     *
     * @param array<string,mixed> $model
     * @return array{files:list<array<string,mixed>>,steps:list<array<string,mixed>>,synthetic:bool,answer:string,error:?string}
     */
    function sandbox_side_payload(string $session, string $side, array $model, string $goal, ?string $memory = null, ?callable $onStep = null): array
    {
        $memNote = ($memory !== null && $memory !== '')
            ? "\n\n=== Project memory (current state; read this before changing anything) ===\n{$memory}"
            : '';
        $config = [
            'system_prompt' => sandbox_agent_system_prompt() . "\n\n(You are side {$side}. Build only your own project.)" . $memNote,
            'tools' => ['sb_write_file', 'sb_read_file', 'sb_list_dir', 'sb_search', 'sb_validate'],
            'max_output' => 4000,
            'tool_ctx' => ['sandbox_session' => $session, 'sandbox_side' => $side, 'internal' => true],
        ];

        $out = agent_run($model, $goal, $config, 6, $onStep);
        $steps = $out['steps'];
        $answer = $out['ok'] ? (string) $out['answer'] : '';
        $error = $out['ok'] ? null : ($out['error'] ?? 'Agent failed.');

        // A real agent that wrote files wins. Otherwise (local demo model, an
        // agent that only talks, or a failure) we fill the project with a
        // deterministic demo build so the preview always renders.
        if (sandbox_list_files($session, $side) === []) {
            $demo = sandbox_demo_build($goal);
            foreach ($demo['files'] as [$path, $content]) {
                sandbox_write($session, $side, $path, $content);
            }
            $steps = $demo['steps'];
            $synthetic = true;
            if ($answer === '') {
                $answer = 'Built a demo project (' . count($demo['files']) . ' files).';
            }
            if ($error !== null) {
                $error = 'Real agent unavailable; demo project shown.';
            }
        } else {
            $synthetic = false;
        }

        $files = [];
        foreach (sandbox_list_files($session, $side) as $f) {
            $files[] = [
                'path' => $f['path'],
                'size' => $f['size'],
                'content' => (string) sandbox_read($session, $side, $f['path']),
            ];
        }

        // Auto-verify: run the project validator over the finished tree and
        // make it the final step in the trace, so the build always ends with an
        // honest "did it pass?" signal rather than just an agent's claim.
        $verifySummary = sandbox_validate_project($session, $side);
        $problems = 0;
        foreach (explode("\n", $verifySummary) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $pos = strpos($line, ': ');
            if ($pos === false) {
                $problems++; // a line with no "path: status" shape is not clean
                continue;
            }
            if (trim(substr($line, $pos + 2)) !== 'ok') {
                $problems++;
            }
        }
        $verifyOk = $problems === 0;
        $steps[] = [
            'tool' => 'sb_validate',
            'args' => (string) json_encode(['project' => true]),
            'ok' => $verifyOk,
            'output' => 'Auto-verify: ' . ($verifyOk ? 'all files pass sanity checks.' : $problems . ' file(s) need attention.') . "\n" . $verifySummary,
        ];

        return [
            'files' => $files,
            'steps' => $steps,
            'synthetic' => $synthetic,
            'answer' => $answer,
            'error' => $error,
            'verify' => [
                'ok' => $verifyOk,
                'summary' => $verifySummary,
            ],
        ];
    }
}

// Reveal: called after a vote to name the two models that built a session.
// Gated server-side. Before Phase 0 this returned the identities for any
// valid session id, so the "blind until you vote" rule was enforced only by
// the browser choosing not to ask. Now a vote row must exist first.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && isset($_GET['reveal'])) {
    require_method('GET');
    require_proxy();
    if (!rate_limit('sandbox_reveal_' . client_ip(), 60, 60)) {
        json_error('Rate limit exceeded. Please try again later.', 429);
    }
    $sessionId = (string) ($_GET['session_id'] ?? '');
    if (!preg_match('/^[0-9a-f]{16}$/', $sessionId)) {
        json_error('A valid session id is required.', 400);
    }
    $session = db_row('SELECT * FROM sandbox_sessions WHERE id = :id LIMIT 1', [':id' => $sessionId]);
    if ($session === null) {
        json_error('Session not found.', 404);
    }
    $vote = db_row('SELECT id FROM sandbox_votes WHERE session_id = :id LIMIT 1', [':id' => $sessionId]);
    if ($vote === null) {
        json_error('Vote required before reveal.', 403);
    }
    $name = static function ($id): string {
        if ($id === null) {
            return 'Unknown agent';
        }
        $row = db_row('SELECT name, provider FROM models WHERE id = :id LIMIT 1', [':id' => (int) $id]);
        return $row === null ? 'Unknown agent' : (string) ($row['name'] ?? 'Unknown agent');
    };
    json_response([
        'ok' => true,
        'a' => ['name' => $name($session['model_a_id'] ?? null)],
        'b' => ['name' => $name($session['model_b_id'] ?? null)],
    ]);
}

// Vote: persist the visitor's verdict server-side. One vote per session.
// The session must exist and must have produced files on at least one side,
// so a script cannot farm votes against sessions nobody built.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (($_GET['action'] ?? '') === 'vote' || (($_POST['action'] ?? '') === 'vote'))) {
    require_method('POST');
    require_proxy();
    if (!rate_limit('sandbox_vote_' . client_ip(), 20, 3600)) {
        json_error('Rate limit exceeded. Please try again later.', 429);
    }
    $voteBody = json_decode((string) file_get_contents('php://input'), true);
    $voteBody = is_array($voteBody) ? $voteBody : [];
    $voteSessionId = (string) ($voteBody['session_id'] ?? '');
    $winner = strtolower(trim((string) ($voteBody['winner'] ?? '')));
    if (!preg_match('/^[0-9a-f]{16}$/', $voteSessionId)) {
        json_error('A valid session id is required.', 400);
    }
    if (!in_array($winner, ['a', 'b', 'tie', 'both_bad'], true)) {
        json_error('Winner must be "a", "b", "tie", or "both_bad".', 400);
    }
    $voteSession = db_row('SELECT * FROM sandbox_sessions WHERE id = :id LIMIT 1', [':id' => $voteSessionId]);
    if ($voteSession === null) {
        json_error('Session not found.', 404);
    }
    $existingVote = db_row('SELECT id FROM sandbox_votes WHERE session_id = :id LIMIT 1', [':id' => $voteSessionId]);
    if ($existingVote !== null) {
        json_error('This session has already been voted on.', 409);
    }
    $fileCount = (int) (db_row(
        'SELECT COUNT(*) AS n FROM sandbox_files WHERE session_id = :id',
        [':id' => $voteSessionId]
    )['n'] ?? 0);
    if ($fileCount === 0) {
        json_error('This session has no build to vote on.', 400);
    }
    db_exec(
        'INSERT INTO sandbox_votes (session_id, winner) VALUES (:id, :w)',
        [':id' => $voteSessionId, ':w' => $winner]
    );
    json_response(['ok' => true, 'session_id' => $voteSessionId, 'winner' => $winner]);
}

require_method('POST');
require_proxy();

// A build runs two agents. Without a limit one visitor can burn the
// operator's provider quota by looping builds, so this is capped per IP.
if (!rate_limit('sandbox_build_' . client_ip(), 10, 3600)) {
    json_error('Rate limit exceeded. Please try again later.', 429);
}

$body = json_decode((string) file_get_contents('php://input'), true);
$body = is_array($body) ? $body : [];

$sessionId = (string) ($body['session_id'] ?? '');
$followup = trim((string) ($body['followup'] ?? ''));
$prompt = validate_prompt((string) ($body['prompt'] ?? ''));
if ($prompt === null && $followup !== '' && $sessionId !== '') {
    $prompt = validate_prompt($followup, 6000);
}
if ($prompt === null) {
    json_error('A non-empty prompt is required.', 422);
}
$modelARequest = $body['model_a'] ?? null;
$modelBRequest = $body['model_b'] ?? null;

$existingSession = null;
if ($sessionId !== '' && preg_match('/^[0-9a-f]{16}$/', $sessionId)) {
    $existingSession = db_row(
        'SELECT * FROM sandbox_sessions WHERE id = :id LIMIT 1',
        [':id' => $sessionId]
    );
    if ($existingSession === null) {
        json_error('Session not found.', 404);
    }
}

// Resolve the two agent models (stored session ids win unless new ones come in).
$modelAId = is_numeric($modelARequest) ? (int) $modelARequest : (isset($existingSession['model_a_id']) ? (int) $existingSession['model_a_id'] : null);
$modelBId = is_numeric($modelBRequest) ? (int) $modelBRequest : (isset($existingSession['model_b_id']) ? (int) $existingSession['model_b_id'] : null);
$modelA = sandbox_resolve_model($modelAId, 'agent-alpha');
$modelB = sandbox_resolve_model($modelBId, 'agent-beta');
if ($modelA === null || $modelB === null) {
    json_error('No agent models are available. Seed at least two agent models (or run the agent migration) first.', 422);
}

$goal = $followup !== '' ? $followup : $prompt;
$newSession = false;
if ($existingSession === null) {
    $sessionId = sandbox_new_session($prompt, $modelA['id'] ?? null, $modelB['id'] ?? null);
    $newSession = true;
} elseif ($followup !== '') {
    db_exec(
        'UPDATE sandbox_sessions SET prompt = :p WHERE id = :id',
        [':p' => clean_text($goal, 6000), ':id' => $sessionId]
    );
}

$memA = sandbox_project_summary($sessionId, 'a');
$memB = sandbox_project_summary($sessionId, 'b');
$sideA = sandbox_side_payload($sessionId, 'a', $modelA, $goal, $memA);
$sideB = sandbox_side_payload($sessionId, 'b', $modelB, $goal, $memB);

json_response([
    'ok' => true,
    'session_id' => $sessionId,
    'prompt' => $goal,
    'new_session' => $newSession,
    'sides' => ['a' => $sideA, 'b' => $sideB],
]);

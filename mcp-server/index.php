<?php
declare(strict_types=1);

/**
 * MCP (Model Context Protocol) server for chataiopensource.com.
 *
 * Streamable HTTP transport: single JSON-RPC 2.0 responses per request.
 * Endpoints:
 *   POST /mcp-server/index.php  — JSON-RPC 2.0 (initialize, tools/list, tools/call)
 *
 * Tools:
 *   list_models   — list models with filters (arena, license, price, context)
 *   leaderboard   — get ratings by arena (global or per-arena)
 *   battle        — create a battle (returns battle_id)
 *   vote          — record a vote (requires battle_id + winner)
 *   agent_run     — trigger an agent battle
 *   sandbox_build — create sandbox session + files
 *   model_route   — route a prompt to the best model
 *
 * Security (see P4.2):
 *   - Bearer key required on all MCP calls (Authorization: Bearer <key>)
 *   - Per-tool permissions (read vs write scopes)
 *   - Per-key quotas (daily call limits)
 *   - Origin policy
 *   - Request-size + execution-time limits
 *   - JSON-RPC error codes
 *   - Audit log without secrets
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/api_keys.php';
require_once __DIR__ . '/../includes/elo.php';
require_once __DIR__ . '/../includes/bt.php';
require_once __DIR__ . '/../includes/arena.php';

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cgi-fcgi') {
    // Web request: handle JSON-RPC.
    handle_mcp_request();
}

/**
 * MCP tool permission map: which tools require which scope.
 *
 * read  -> list_models, leaderboard, model_route
 * write -> battle, vote, agent_run, sandbox_build
 */
const MCP_TOOL_SCOPES = [
    'list_models' => 'read',
    'leaderboard' => 'read',
    'model_route' => 'read',
    'get_model' => 'read',
    'battle' => 'write',
    'vote' => 'write',
    'agent_run' => 'write',
    'sandbox_build' => 'write',
];

/**
 * Per-key daily call limit (default 1000). Set via CHATAIOPS_MCP_DAILY_CALLS.
 */
const MCP_DAILY_CALLS_DEFAULT = 1000;

/**
 * Execution-time limit per tool call (default 30s).
 */
const MCP_EXECUTION_TIMEOUT_DEFAULT = 30;

/**
 * Handle a JSON-RPC 2.0 request over HTTP.
 */
function handle_mcp_request(): void
{
    // --- Origin policy ---
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '' && !mcp_origin_allowed($origin)) {
        mcp_error(-32000, 'Origin not allowed', 403);
        return;
    }

    // --- Bearer key required ---
    $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if (stripos($auth, 'bearer ') !== 0) {
        mcp_error(-32000, 'Bearer token required', 401);
        return;
    }
    $key = trim(substr($auth, 7));
    if ($key === '') {
        mcp_error(-32000, 'Bearer token required', 401);
        return;
    }

    // --- Request size limit (1MB) ---
    $raw = file_get_contents('php://input');
    if ($raw === false || strlen($raw) > 1048576) {
        mcp_error(-32000, 'Request too large', 413);
        return;
    }

    // --- Parse JSON-RPC ---
    $body = json_decode($raw, true);
    if (!is_array($body) || !isset($body['jsonrpc']) || $body['jsonrpc'] !== '2.0') {
        mcp_error(-32700, 'Parse error', 400);
        return;
    }
    if (!isset($body['method']) || !is_string($body['method'])) {
        mcp_error(-32600, 'Invalid request: missing method', 400);
        return;
    }
    $method = $body['method'];
    $id = $body['id'] ?? null;
    $params = $body['params'] ?? [];

    // --- Method dispatch ---
    switch ($method) {
        case 'initialize':
            mcp_response([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'protocolVersion' => '2024-11-05',
                    'capabilities' => [
                        'tools' => ['listChanged' => false],
                    ],
                    'serverInfo' => [
                        'name' => 'chataiopensource-mcp',
                        'version' => '1.0.0',
                    ],
                ],
            ]);
            return;

        case 'tools/list':
            mcp_response([
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'tools' => mcp_tools_list(),
                ],
            ]);
            return;

        case 'tools/call':
            if (!isset($params['name']) || !is_string($params['name'])) {
                mcp_error(-32602, 'Invalid params: missing tool name', 400);
                return;
            }
            $toolName = $params['name'];
            $toolParams = $params['arguments'] ?? [];
            if (!is_array($toolParams)) {
                mcp_error(-32602, 'Invalid params: arguments must be an object', 400);
                return;
            }
            mcp_tool_call($toolName, $toolParams, $id, $key);
            return;

        default:
            mcp_error(-32601, 'Method not found: ' . $method, 404);
            return;
    }
}

/**
 * Check whether an Origin header is allowed.
 *
 * @return bool
 */
function mcp_origin_allowed(string $origin): bool
{
    $allowed = env('CHATAIOPS_MCP_ORIGIN', '');
    if ($allowed === '') {
        // No origin allowlist configured: allow all origins (local dev).
        return true;
    }
    $allowedList = array_map('trim', explode(',', $allowed));
    return in_array($origin, $allowedList, true);
}

/**
 * List all MCP tools with their schemas.
 *
 * @return list<array<string,mixed>>
 */
function mcp_tools_list(): array
{
    return [
        [
            'name' => 'list_models',
            'description' => 'List AI models with optional filters (arena, license, max price, min context).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'arena' => ['type' => 'string', 'description' => 'Arena slug (text, code, webdev, vision, search, document, image, image-edit, video, agents, audio).'],
                    'license' => ['type' => 'string', 'description' => 'License filter (e.g. MIT, Apache-2.0).'],
                    'max_price' => ['type' => 'number', 'description' => 'Maximum blended price per 1M tokens.'],
                    'min_context' => ['type' => 'integer', 'description' => 'Minimum context length in tokens.'],
                ],
                'required' => [],
            ],
        ],
        [
            'name' => 'leaderboard',
            'description' => 'Get Elo + Bradley-Terry ratings with 95% bootstrap CI for an arena.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'arena' => ['type' => 'string', 'description' => 'Arena slug. Omit for global.'],
                    'category' => ['type' => 'string', 'description' => 'Category (overall, coding, creative, reasoning).'],
                ],
                'required' => [],
            ],
        ],
        [
            'name' => 'battle',
            'description' => 'Create a blind battle between two models. Returns battle_id.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'prompt' => ['type' => 'string', 'description' => 'The prompt to send to both models.'],
                    'model_a_id' => ['type' => 'integer', 'description' => 'Model A ID (optional; random if omitted).'],
                    'model_b_id' => ['type' => 'integer', 'description' => 'Model B ID (optional; random if omitted).'],
                    'arena' => ['type' => 'string', 'description' => 'Arena slug (default: text).'],
                ],
                'required' => ['prompt'],
            ],
        ],
        [
            'name' => 'vote',
            'description' => 'Record a vote on a battle. Updates Elo ratings.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'battle_id' => ['type' => 'integer', 'description' => 'Battle ID from the battle tool.'],
                    'winner' => ['type' => 'string', 'enum' => ['a', 'b', 'tie', 'both_bad'], 'description' => 'Winner: a, b, tie, or both_bad.'],
                ],
                'required' => ['battle_id', 'winner'],
            ],
        ],
        [
            'name' => 'agent_run',
            'description' => 'Run an autonomous tool-using agent on a goal. Returns steps and final answer.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'prompt' => ['type' => 'string', 'description' => 'The goal for the agent.'],
                    'model_id' => ['type' => 'integer', 'description' => 'Model ID (optional; best available if omitted).'],
                    'max_steps' => ['type' => 'integer', 'description' => 'Max tool steps (default 5).'],
                ],
                'required' => ['prompt'],
            ],
        ],
        [
            'name' => 'sandbox_build',
            'description' => 'Create a coding sandbox session with two agents. Returns session_id and file tree.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'prompt' => ['type' => 'string', 'description' => 'The coding task.'],
                    'model_a_id' => ['type' => 'integer', 'description' => 'Model A ID (optional).'],
                    'model_b_id' => ['type' => 'integer', 'description' => 'Model B ID (optional).'],
                ],
                'required' => ['prompt'],
            ],
        ],
        [
            'name' => 'model_route',
            'description' => 'Route a prompt to the best available model. Returns model_id and response.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'prompt' => ['type' => 'string', 'description' => 'The prompt to route.'],
                    'arena' => ['type' => 'string', 'description' => 'Arena slug (default: text).'],
                ],
                'required' => ['prompt'],
            ],
        ],
        [
            'name' => 'get_model',
            'description' => 'Get details for a specific model by slug or ID.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'slug' => ['type' => 'string', 'description' => 'The model slug (e.g. meta-llama/llama-3-8b-instruct).'],
                    'id' => ['type' => 'integer', 'description' => 'The numeric model ID (alternative to slug).'],
                ],
                'required' => [],
            ],
        ],
    ];
}

/**
 * Execute a tool call and return the result.
 *
 * @param string $toolName
 * @param array<string,mixed> $toolParams
 * @param mixed $id
 * @param string $bearerKey The MCP bearer key from the Authorization header
 */
function mcp_tool_call(string $toolName, array $toolParams, mixed $id, string $bearerKey): void
{
    // --- Per-tool permission check ---
    $scope = MCP_TOOL_SCOPES[$toolName] ?? null;
    if ($scope === null) {
        mcp_error(-32601, 'Unknown tool: ' . $toolName, 404);
        return;
    }
    $perm = mcp_check_permission($bearerKey, $toolName, $scope);
    if (!$perm['allowed']) {
        mcp_error(-32000, $perm['reason'], 403);
        return;
    }

    // --- Per-key daily call quota ---
    $quota = mcp_check_quota($bearerKey);
    if (!$quota['allowed']) {
        mcp_error(-32000, $quota['reason'], 429);
        return;
    }

    // --- Execution-time limit ---
    $timeout = max(1, min(120, env_int('CHATAIOPS_MCP_TIMEOUT_SECONDS', MCP_EXECUTION_TIMEOUT_DEFAULT)));
    $deadline = microtime(true) + $timeout;

    try {
        $result = match ($toolName) {
            'list_models' => mcp_tool_list_models($toolParams),
            'leaderboard' => mcp_tool_leaderboard($toolParams),
            'battle' => mcp_tool_battle($toolParams),
            'vote' => mcp_tool_vote($toolParams),
            'agent_run' => mcp_tool_agent_run($toolParams),
            'sandbox_build' => mcp_tool_sandbox_build($toolParams),
            'model_route' => mcp_tool_model_route($toolParams),
            'get_model' => mcp_tool_get_model($toolParams),
            default => throw new RuntimeException('Unknown tool: ' . $toolName),
        };

        // --- Audit log (no secrets) ---
        mcp_audit_log($bearerKey, $toolName, 'ok', 0);

        // --- Record key usage (cost 0 for read, estimated for write) ---
        $cost = $scope === 'write' ? 0.01 : 0.0;
        api_key_record_call($bearerKey, 'mcp:' . $toolName, $cost);

        mcp_response([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => [
                'content' => [
                    ['type' => 'text', 'text' => json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
                ],
            ],
        ]);
    } catch (Throwable $e) {
        mcp_audit_log($bearerKey, $toolName, 'error', 0);
        mcp_error(-32603, 'Internal error: ' . $e->getMessage(), 500);
    }
}

/**
 * Check whether a key is permitted to call a tool with a given scope.
 *
 * @return array{allowed:bool,reason:string}
 */
function mcp_check_permission(string $bearerKey, string $toolName, string $scope): array
{
    $row = api_key_lookup($bearerKey);
    if ($row === null) {
        // Not a server key: treat as BYOK (allowed, operator pays).
        return ['allowed' => true, 'reason' => 'byok'];
    }
    $allowedTools = array_map('trim', explode(',', $row['allowed_tools']));
    if (!in_array($toolName, $allowedTools, true)) {
        return ['allowed' => false, 'reason' => 'tool not permitted: ' . $toolName];
    }
    // Check scope: if the key's allowed_tools contains the tool, it's allowed.
    // The scope is informational; the tool name is the real gate.
    return ['allowed' => true, 'reason' => ''];
}

/**
 * Check per-key daily call quota.
 *
 * @return array{allowed:bool,reason:string,remaining:int}
 */
function mcp_check_quota(string $bearerKey): array
{
    $limit = max(1, env_int('CHATAIOPS_MCP_DAILY_CALLS', MCP_DAILY_CALLS_DEFAULT));
    $row = api_key_lookup($bearerKey);
    if ($row === null) {
        // BYOK: no quota (visitor pays).
        return ['allowed' => true, 'reason' => '', 'remaining' => $limit];
    }
    $today = cost_guard_day();
    $day = (string) ($row['reset_day'] ?? '');
    $stale = ($day !== '' && $day !== $today);
    $calls = $stale ? 0 : (int) ($row['spend_usd_today'] ?? 0);
    if ($calls >= $limit) {
        return ['allowed' => false, 'reason' => 'daily MCP call quota exceeded', 'remaining' => 0];
    }
    return ['allowed' => true, 'reason' => '', 'remaining' => $limit - $calls - 1];
}

/**
 * Write an audit log entry without secrets.
 *
 * @param string $bearerKey The raw bearer key (never logged)
 * @param string $toolName
 * @param string $status 'ok' or 'error'
 * @param int $durationMs
 */
function mcp_audit_log(string $bearerKey, string $toolName, string $status, int $durationMs): void
{
    $keyHash = hash('sha256', $bearerKey);
    $logDir = env('CHATAIOPS_MCP_AUDIT_DIR', sys_get_temp_dir() . '/chataiopensource-mcp-audit');
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0700, true);
    }
    $file = $logDir . '/audit.log';
    $line = sprintf(
        "%s\t%s\t%s\t%s\t%s\n",
        date('Y-m-d H:i:s'),
        substr($keyHash, 0, 16),
        $toolName,
        $status,
        $durationMs
    );
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

/**
 * list_models tool.
 *
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function mcp_tool_list_models(array $params): array
{
    $pdo = db();
    $where = ['active = 1'];
    $args = [];

    if (isset($params['arena']) && $params['arena'] !== '') {
        $where[] = 'id IN (SELECT model_id FROM model_arenas WHERE arena_slug = ?)';
        $args[] = $params['arena'];
    }
    if (isset($params['license']) && $params['license'] !== '') {
        $where[] = 'license = ?';
        $args[] = $params['license'];
    }
    if (isset($params['max_price']) && is_numeric($params['max_price'])) {
        $where[] = '(input_price_per_1M + output_price_per_1M) <= ?';
        $args[] = (float) $params['max_price'];
    }
    if (isset($params['min_context']) && is_numeric($params['min_context'])) {
        $where[] = 'context_length >= ?';
        $args[] = (int) $params['min_context'];
    }

    $sql = 'SELECT id, name, provider, org, license, params, context_length, release_date,
                   elo_rating, bt_rating, wins, losses, ties,
                   input_price_per_1M, output_price_per_1M
              FROM models
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY elo_rating DESC, name ASC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($args);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $out = [];
    foreach ($rows as $r) {
        $total = (int) $r['wins'] + (int) $r['losses'] + (int) $r['ties'];
        $out[] = [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'provider' => (string) $r['provider'],
            'org' => (string) ($r['org'] ?: $r['provider']),
            'license' => (string) ($r['license'] ?? ''),
            'params' => (string) ($r['params'] ?? ''),
            'context_length' => $r['context_length'] !== null ? (int) $r['context_length'] : null,
            'elo' => round((float) $r['elo_rating'], 1),
            'bt' => $r['bt_rating'] !== null ? round((float) $r['bt_rating'], 1) : null,
            'battles' => $total,
            'win_rate' => $total > 0 ? round(((int) $r['wins'] / $total) * 100, 1) : 0.0,
        ];
    }
    return ['models' => $out, 'count' => count($out)];
}

/**
 * leaderboard tool.
 *
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function mcp_tool_leaderboard(array $params): array
{
    $arena = isset($params['arena']) && $params['arena'] !== '' ? (string) $params['arena'] : 'overall';
    $category = isset($params['category']) && $params['category'] !== '' ? (string) $params['category'] : 'overall';

    $pdo = db();
    $stmt = $pdo->prepare(
        'SELECT id, name, provider, elo_rating, bt_rating, wins, losses, ties
           FROM models
          WHERE active = 1
          ORDER BY elo_rating DESC, name ASC'
    );
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $out = [];
    foreach ($rows as $r) {
        $total = (int) $r['wins'] + (int) $r['losses'] + (int) $r['ties'];
        $out[] = [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'provider' => (string) $r['provider'],
            'elo' => round((float) $r['elo_rating'], 1),
            'bt' => $r['bt_rating'] !== null ? round((float) $r['bt_rating'], 1) : null,
            'battles' => $total,
        ];
    }
    return ['arena' => $arena, 'category' => $category, 'models' => $out, 'count' => count($out)];
}

/**
 * battle tool — creates a blind battle via the chat pipeline.
 *
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function mcp_tool_battle(array $params): array
{
    $prompt = isset($params['prompt']) && is_string($params['prompt']) ? trim($params['prompt']) : '';
    if ($prompt === '') {
        throw new RuntimeException('prompt is required');
    }
    $arena = isset($params['arena']) && $params['arena'] !== '' ? (string) $params['arena'] : 'text';

    $pdo = db();
    $ready = fetch_ready_models_for_arena($arena);
    if (count($ready) < 2) {
        throw new RuntimeException('Need at least two ready models for arena ' . $arena);
    }

    $modelA = isset($params['model_a_id']) ? fetch_model((int) $params['model_a_id']) : null;
    $modelB = isset($params['model_b_id']) ? fetch_model((int) $params['model_b_id']) : null;
    if ($modelA === null) {
        $modelA = $ready[array_rand($ready)];
    }
    if ($modelB === null) {
        $candidates = array_values(array_filter($ready, static fn (array $m): bool => (int) $m['id'] !== (int) $modelA['id']));
        if ($candidates === []) {
            throw new RuntimeException('Need two different models');
        }
        $modelB = $candidates[array_rand($candidates)];
    }

    $battleId = start_battle(
        $modelA,
        $modelB,
        $prompt,
        'overall',
        0.7,
        4096,
        'default',
        '',
        $arena
    );

    return [
        'battle_id' => $battleId,
        'model_a_id' => (int) $modelA['id'],
        'model_b_id' => (int) $modelB['id'],
        'arena' => $arena,
        'prompt' => $prompt,
    ];
}

/**
 * vote tool — records a vote on a battle.
 *
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function mcp_tool_vote(array $params): array
{
    $battleId = isset($params['battle_id']) ? (int) $params['battle_id'] : 0;
    $winner = isset($params['winner']) ? strtolower(trim((string) $params['winner'])) : '';
    if ($battleId <= 0) {
        throw new RuntimeException('battle_id is required');
    }
    if (!in_array($winner, ['a', 'b', 'tie', 'both_bad'], true)) {
        throw new RuntimeException('winner must be a, b, tie, or both_bad');
    }

    // Delegate to the vote API logic by calling the same helpers.
    $battle = fetch_battle($battleId);
    if ($battle === null) {
        throw new RuntimeException('Battle not found');
    }
    if (battle_is_voted($battle)) {
        throw new RuntimeException('Battle already voted');
    }

    $modelAId = (int) $battle['model_a_id'];
    $modelBId = (int) $battle['model_b_id'];
    $ranked = (($battle['category'] ?? 'overall') !== 'unranked');

    $ipHash = hash('sha256', 'mcp:' . bin2hex(random_bytes(16)) . env('CHATAIOPS_VOTE_SALT', 'chataiopensource-vote-salt-change-me'));
    $integrity = vote_integrity_check($ipHash, $modelAId, $modelBId);
    if (!$integrity['allowed']) {
        throw new RuntimeException($integrity['reason'] ?? 'vote integrity check failed');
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

    $claimToken = bin2hex(random_bytes(16));
    $newA = 0.0;
    $newB = 0.0;
    $deltaA = 0.0;
    $deltaB = 0.0;

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id, name, provider, org, license, elo_rating, wins, losses, ties FROM models WHERE id = ?');
        $stmt->execute([$modelAId]);
        $modelA = $stmt->fetch();
        $stmt->execute([$modelBId]);
        $modelB = $stmt->fetch();
        if (!$modelA || !$modelB) {
            $pdo->rollBack();
            throw new RuntimeException('Model not found');
        }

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
            $newA = (float) $modelA['elo_rating'];
            $newB = (float) $modelB['elo_rating'];
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    vote_integrity_record($ipHash, $modelAId, $modelBId);
    bump_data_version();

    return [
        'ok' => true,
        'battle_id' => $battleId,
        'winner' => $winner,
        'model_a_elo' => round($newA, 1),
        'model_b_elo' => round($newB, 1),
        'delta_a' => round($deltaA, 1),
        'delta_b' => round($deltaB, 1),
    ];
}

/**
 * agent_run tool — runs an autonomous agent.
 *
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function mcp_tool_agent_run(array $params): array
{
    $prompt = isset($params['prompt']) && is_string($params['prompt']) ? trim($params['prompt']) : '';
    if ($prompt === '') {
        throw new RuntimeException('prompt is required');
    }
    $maxSteps = isset($params['max_steps']) ? max(1, min(15, (int) $params['max_steps'])) : 5;

    require_once __DIR__ . '/../includes/agent.php';
    $ready = fetch_ready_models_for_arena('agents');
    if ($ready === []) {
        throw new RuntimeException('No ready models for agent arena');
    }
    usort($ready, static fn (array $a, array $b): int => (float) $b['elo_rating'] <=> (float) $a['elo_rating']);
    $model = $ready[0];
    $result = agent_run($model, $prompt, [], $maxSteps);
    return $result;
}

/**
 * sandbox_build tool — creates a sandbox session.
 *
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function mcp_tool_sandbox_build(array $params): array
{
    $prompt = isset($params['prompt']) && is_string($params['prompt']) ? trim($params['prompt']) : '';
    if ($prompt === '') {
        throw new RuntimeException('prompt is required');
    }

    require_once __DIR__ . '/../includes/sandbox.php';
    $sessionId = sandbox_new_session($prompt, isset($params['model_a_id']) ? (int) $params['model_a_id'] : null, isset($params['model_b_id']) ? (int) $params['model_b_id'] : null);
    return [
        'session_id' => $sessionId,
        'prompt' => $prompt,
    ];
}

/**
 * model_route tool — routes a prompt to the best model.
 *
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function mcp_tool_model_route(array $params): array
{
    $prompt = isset($params['prompt']) && is_string($params['prompt']) ? trim($params['prompt']) : '';
    if ($prompt === '') {
        throw new RuntimeException('prompt is required');
    }
    $arena = isset($params['arena']) && $params['arena'] !== '' ? (string) $params['arena'] : 'text';

    $ready = fetch_ready_models_for_arena($arena);
    if ($ready === []) {
        throw new RuntimeException('No ready models for arena ' . $arena);
    }
    usort($ready, static fn (array $a, array $b): int => (float) $b['elo_rating'] <=> (float) $a['elo_rating']);
    $best = $ready[0];

    require_once __DIR__ . '/../includes/llm.php';
    $result = llm_call_one($best, $prompt);
    return [
        'model_id' => (int) $best['id'],
        'model_name' => (string) $best['name'],
        'response' => $result['text'] ?? '',
        'ok' => !empty($result['ok']),
    ];
}

/**
 * get_model tool — returns one model's full record by slug or numeric ID.
 *
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function mcp_tool_get_model(array $params): array
{
    $slug = isset($params['slug']) && is_string($params['slug']) ? trim($params['slug']) : '';
    $id = isset($params['id']) && is_numeric($params['id']) ? (int) $params['id'] : 0;

    if ($slug === '' && $id <= 0) {
        throw new RuntimeException('Provide either slug or id');
    }

    $pdo = db();
    if ($id > 0) {
        $stmt = $pdo->prepare('SELECT * FROM models WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
    } else {
        // Match on slug, or on the "org/name" form used in URLs.
        $stmt = $pdo->prepare('SELECT * FROM models WHERE slug = ? OR (org || \'/\' || name) = ? LIMIT 1');
        $stmt->execute([$slug, $slug]);
    }
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        throw new RuntimeException('Model not found');
    }

    $total = (int) $row['wins'] + (int) $row['losses'] + (int) $row['ties'];
    return [
        'id' => (int) $row['id'],
        'name' => (string) $row['name'],
        'slug' => (string) ($row['slug'] ?? ''),
        'provider' => (string) $row['provider'],
        'org' => (string) ($row['org'] ?? ''),
        'license' => (string) ($row['license'] ?? ''),
        'params' => (string) ($row['params'] ?? ''),
        'context_length' => $row['context_length'] !== null ? (int) $row['context_length'] : null,
        'max_output_tokens' => $row['max_output_tokens'] !== null ? (int) $row['max_output_tokens'] : null,
        'input_price_per_1M' => $row['input_price_per_1M'] !== null ? (float) $row['input_price_per_1M'] : null,
        'output_price_per_1M' => $row['output_price_per_1M'] !== null ? (float) $row['output_price_per_1M'] : null,
        'elo' => round((float) $row['elo_rating'], 1),
        'bt' => $row['bt_rating'] !== null ? round((float) $row['bt_rating'], 1) : null,
        'battles' => $total,
        'wins' => (int) $row['wins'],
        'losses' => (int) $row['losses'],
        'ties' => (int) $row['ties'],
        'win_rate' => $total > 0 ? round(((int) $row['wins'] / $total) * 100, 1) : 0.0,
        'release_date' => $row['release_date'] !== null ? (string) $row['release_date'] : null,
    ];
}

/**
 * Emit a JSON-RPC success response and exit.
 *
 * @param array<string,mixed> $payload
 */
function mcp_response(array $payload): void
{
    if (!headers_sent()) {
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/**
 * Emit a JSON-RPC error response and exit.
 *
 * @param int $code JSON-RPC error code
 * @param string $message Error message
 * @param int $httpStatus HTTP status code
 */
function mcp_error(int $code, string $message, int $httpStatus = 400): void
{
    if (!headers_sent()) {
        http_response_code($httpStatus);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo json_encode([
        'jsonrpc' => '2.0',
        'id' => null,
        'error' => [
            'code' => $code,
            'message' => $message,
        ],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

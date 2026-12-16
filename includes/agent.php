<?php
declare(strict_types=1);

require_once __DIR__ . '/env.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/llm.php';
require_once __DIR__ . '/tools.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/arena.php';

/**
 * chataiopensource - shared autonomous-agent runner.
 *
 * Runs one model as a tool-using agent: it sees a goal + a tool list, may
 * request tools via the JSON-shim (see includes/tools.php), receives each
 * result, and loops until it produces a final answer or hits the step budget.
 *
 * Used by both the single-agent endpoint (api/agent.php) and the Agent Arena's
 * blind battle endpoint (api/agent_battle.php), so a battle and a single agent
 * behave identically.
 */

if (!function_exists('agent_run')) {
    /**
     * @param array<string,mixed> $model A `models` row (model_type 'agent' or 'chat').
     * @param array<string,mixed> $config Agent config: system_prompt, tools (list), max_output.
     * @return array{ok:bool,answer:string,steps:list<array<string,mixed>>,error:?string}
     */
    function agent_run(array $model, string $goal, array $config = [], int $maxSteps = 5, ?callable $onStep = null): array
    {
        $baseSystem = trim((string) ($config['system_prompt'] ?? ''));
        if ($baseSystem === '') {
            $baseSystem = 'You are a helpful agent. Work toward the user\'s goal using your tools when they would help.';
        }
        $tools = isset($config['tools']) && is_array($config['tools']) ? $config['tools'] : null;
        $system = $baseSystem . "\n\n" . tool_prompt_block($tools);

        $maxSteps = max(1, min(15, $maxSteps));
        $history = [];
        $currentPrompt = $goal;
        $transcript = [];
        $stepsUsed = 0;

        for ($step = 1; $step <= $maxSteps; $step++) {
            $stepsUsed = $step;
            $result = llm_call_one($model, $currentPrompt, $system, $history);
            if (!$result['ok']) {
                return [
                    'ok' => false,
                    'answer' => '',
                    'steps' => $transcript,
                    'error' => $result['error'] ?? 'Model call failed.',
                ];
            }
            $text = trim((string) $result['text']);
            if ($text === '') {
                return [
                    'ok' => false,
                    'answer' => '',
                    'steps' => $transcript,
                    'error' => 'The model returned an empty response.',
                ];
            }

            $call = parse_tool_call($text);
            if ($call === null) {
                return [
                    'ok' => true,
                    'answer' => $text,
                    'steps' => $transcript,
                    'error' => null,
                ];
            }

            $toolCtx = isset($config['tool_ctx']) && is_array($config['tool_ctx'])
                ? $config['tool_ctx'] : [];
            // The key that authorises the tool call. A BYOK key is the
            // visitor's own; otherwise it is the server key for this model.
            // tool_execute() refuses a tool the key is not granted.
            $toolCtx['api_key'] = llm_api_key($model);
            $exec = tool_execute($call['tool'], $call['args'], ['max_output' => (int) ($config['max_output'] ?? 4000)] + $toolCtx);
            $entry = [
                'step' => $step,
                'tool' => $call['tool'],
                'args' => clean_text((string) json_encode($call['args'], JSON_UNESCAPED_SLASHES), 800),
                'ok' => $exec['ok'],
                'output' => truncate(clean_text($exec['ok'] ? $exec['output'] : $exec['error'], 6000), 1200),
            ];
            $transcript[] = $entry;
            if (is_callable($onStep)) {
                $onStep($entry);
            }

            $history[] = ['role' => 'assistant', 'content' => clean_text($text, 6000)];
            $history[] = ['role' => 'user', 'content' => tool_result_message($exec)];
            $currentPrompt = 'Continue. Use another tool if needed, otherwise reply with your final answer.';
        }

        return [
            'ok' => true,
            'answer' => 'The agent ran out of steps before producing a final answer.',
            'steps' => $transcript,
            'error' => null,
            'steps_used' => $stepsUsed,
        ];
    }
}

if (!function_exists('agent_default_system_prompt')) {
    /** A sensible default agent persona for the Agent Arena. */
    function agent_default_system_prompt(): string
    {
        return 'You are a capable autonomous agent. You may use your tools to gather '
            . 'up-to-date information, fetch pages, or do math. Work toward the goal '
            . 'efficiently, then give a complete, well-structured final answer.';
    }
}

if (!function_exists('agent_definition_for_model')) {
    /**
     * Resolve an agent definition (agents row) for a model row.
     *
     * The battles are stored by model id, but the agent definition (persona,
     * tool list) lives in the `agents` table keyed by model_id. Fall back to a
     * default persona + full tool set when no definition row exists yet (e.g. a
     * battle created before the migration, or an agent added via admin with no
     * agents row), so the arena never hard-fails on a missing definition.
     *
     * @param array<string,mixed> $model
     * @return array{system_prompt:string,tools:?list<string>}
     */
    function agent_definition_for_model(array $model): array
    {
        $system = agent_default_system_prompt();
        $tools = null;
        try {
            $stmt = db()->prepare('SELECT system_prompt, tools FROM agents WHERE model_id = :id AND active = 1 LIMIT 1');
            $stmt->execute([':id' => (int) $model['id']]);
            $row = $stmt->fetch();
            if ($row !== false) {
                $prompt = trim((string) ($row['system_prompt'] ?? ''));
                if ($prompt !== '') {
                    $system = $prompt;
                }
                $decoded = json_decode((string) ($row['tools'] ?? '[]'), true);
                if (is_array($decoded) && $decoded !== []) {
                    $tools = array_values(array_filter($decoded, 'is_string'));
                }
            }
        } catch (Throwable) {
        }
        return ['system_prompt' => $system, 'tools' => $tools];
    }
}

if (!function_exists('agent_store_steps')) {
    /**
     * Persist an agent's tool-use transcript for a battle side.
     *
     * Best-effort: a failure to store the transcript must never fail the battle
     * or the vote, so any Throwable is swallowed.
     *
     * @param int $battleId
     * @param int $turnIndex
     * @param 'a'|'b' $side
     * @param list<array<string,mixed>> $steps
     */
    function agent_store_steps(int $battleId, int $turnIndex, string $side, array $steps): void
    {
        if ($steps === []) {
            return;
        }
        $side = $side === 'b' ? 'b' : 'a';
        try {
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare(
                    'INSERT INTO agent_steps (battle_id, turn_index, side, step, tool, args_json, ok, output)
                     VALUES (:battle_id, :turn_index, :side, :step, :tool, :args_json, :ok, :output)'
                );
                foreach (array_values($steps) as $i => $step) {
                    $stmt->execute([
                        ':battle_id' => $battleId,
                        ':turn_index' => $turnIndex,
                        ':side' => $side,
                        ':step' => (int) $i + 1,
                        ':tool' => clean_text((string) ($step['tool'] ?? ''), 80),
                        ':args_json' => clean_text((string) ($step['args'] ?? '[]'), 2000),
                        ':ok' => ((bool) ($step['ok'] ?? false)) ? 1 : 0,
                        ':output' => clean_text((string) ($step['output'] ?? ''), 20000),
                    ]);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        } catch (Throwable) {
        }
    }
}

if (!function_exists('agent_run_battle')) {
    /**
     * Run a blind Agent-Arena battle: two agents work the same goal, each with
     * its own definition, and the results are persisted as a battle + turn.
     *
     * Mirrors the shared path in api/chat.php (start_battle -> run -> append
     * turn) but drives each side through agent_run() so tool use is captured.
     * The agent ids/names are never returned here - victory anonymity is
     * enforced by the caller returning only the blind turn payload.
     *
     * @param array<string,mixed> $modelA
     * @param array<string,mixed> $modelB
     * @param string $prompt
     * @param string $category
     * @param string $arena
     * @param int $maxSteps
     * @return array{battle_id:int,turn_index:int,result_a:array,result_b:array,steps_a:list<array>,steps_b:list<array>}
     */
    function agent_run_battle(array $modelA, array $modelB, string $prompt, string $category = 'overall', string $arena = 'agents', int $maxSteps = 5): array
    {
        require_once __DIR__ . '/db.php';
        $arena = arena_normalize($arena);

        $defA = agent_definition_for_model($modelA);
        $defB = agent_definition_for_model($modelB);
        $configA = [
            'system_prompt' => $defA['system_prompt'],
            'tools' => $defA['tools'],
            'max_output' => 4000,
            'tool_ctx' => ['internal' => true],
        ];
        $configB = [
            'system_prompt' => $defB['system_prompt'],
            'tools' => $defB['tools'],
            'max_output' => 4000,
            'tool_ctx' => ['internal' => true],
        ];

        $battleId = start_battle($modelA, $modelB, $prompt, $category, null, null, 'default', '', $arena);

        $outA = agent_run($modelA, $prompt, $configA, $maxSteps);
        $outB = agent_run($modelB, $prompt, $configB, $maxSteps);

        $responseA = $outA['ok'] ? $outA['answer'] : null;
        $responseB = $outB['ok'] ? $outB['answer'] : null;
        $errorA = $outA['ok'] ? null : ($outA['error'] ?? 'Agent failed.');
        $errorB = $outB['ok'] ? null : ($outB['error'] ?? 'Agent failed.');

        append_battle_turn($battleId, 1, $prompt, $responseA, $responseB, $errorA, $errorB);
        agent_store_steps($battleId, 1, 'a', $outA['steps']);
        agent_store_steps($battleId, 1, 'b', $outB['steps']);

        if ($responseA !== null && $responseA !== '') {
            log_conversation((int) $modelA['id'], $prompt, $responseA);
        }
        if ($responseB !== null && $responseB !== '') {
            log_conversation((int) $modelB['id'], $prompt, $responseB);
        }

        $resultA = [
            'ok' => $outA['ok'],
            'text' => (string) $responseA,
            'error' => $errorA,
            'latency_ms' => 0,
            'images' => [],
            'steps' => $outA['steps'],
        ];
        $resultB = [
            'ok' => $outB['ok'],
            'text' => (string) $responseB,
            'error' => $errorB,
            'latency_ms' => 0,
            'images' => [],
            'steps' => $outB['steps'],
        ];

        return [
            'battle_id' => $battleId,
            'turn_index' => 1,
            'result_a' => $resultA,
            'result_b' => $resultB,
            'steps_a' => $outA['steps'],
            'steps_b' => $outB['steps'],
        ];
    }
}

if (!function_exists('agent_fetch_steps')) {
    /**
     * Fetch an agent's recorded tool-use steps for a battle side.
     *
     * @return list<array<string,mixed>>
     */
    function agent_fetch_steps(int $battleId, int $turnIndex, string $side): array
    {
        try {
            $stmt = db()->prepare(
                'SELECT step, tool, args_json, ok, output FROM agent_steps
                  WHERE battle_id = :id AND turn_index = :turn AND side = :side
                  ORDER BY step ASC'
            );
            $stmt->execute([':id' => $battleId, ':turn' => $turnIndex, ':side' => $side]);
            return $stmt->fetchAll();
        } catch (Throwable) {
            return [];
        }
    }
}

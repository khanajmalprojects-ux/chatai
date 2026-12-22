<?php
declare(strict_types=1);

require_once __DIR__ . '/env.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/websearch.php';
require_once __DIR__ . '/sandbox.php';
require_once __DIR__ . '/api_keys.php';

/**
 * chataiopensource - tool registry and executor for the agent layer.
 *
 * Tools are the capabilities an agent can call while working a goal. They are
 * surfaced to the model as a structured list (see tool_prompt_block()), and the
 * model requests one by emitting a JSON call of the form:
 *
 *   {"tool": "web_search", "args": {"query": "..."}}
 *
 * This JSON-shim is provider-agnostic: it works on any OpenAI-compatible chat
 * endpoint (and the local demo models) without relying on vendor-specific
 * function-calling support. Tool execution never receives `.env` secrets, and
 * every handler is sandboxed (SSRF-guarded URL fetch, whitelisted arithmetic,
 * bounded output).
 */

if (!function_exists('tool_registry')) {
    /**
     * @return array<string,array{name:string,description:string,parameters:array,handler:callable}>
     */
    function tool_registry(): array
    {
        static $registry = null;
        if ($registry !== null) {
            return $registry;
        }
        $registry = [
            'web_search' => [
                'name' => 'web_search',
                'description' => 'Search the web for current information. Use when you need facts, news, or anything after your training cutoff.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'The search query.'],
                        'count' => ['type' => 'integer', 'description' => 'Number of results to return (1-8, default 5).'],
                    ],
                    'required' => ['query'],
                ],
                'handler' => static function (array $args, array $ctx): array {
                    $query = trim((string) ($args['query'] ?? ''));
                    if ($query === '') {
                        return ['ok' => false, 'error' => 'Search query is empty.'];
                    }
                    $count = isset($args['count']) && is_numeric($args['count'])
                        ? (int) $args['count'] : 5;
                    $fetch = isset($ctx['websearch_fetch']) && is_callable($ctx['websearch_fetch'])
                        ? $ctx['websearch_fetch'] : null;
                    $found = websearch_query($query, max(1, min(8, $count)), $fetch);
                    $results = $found['results'] ?? [];
                    if ($results === []) {
                        return ['ok' => false, 'error' => 'No search results returned.'];
                    }
                    $lines = [];
                    foreach (array_values($results) as $i => $row) {
                        $title = trim((string) ($row['title'] ?? ''));
                        $url = trim((string) ($row['url'] ?? ''));
                        $snippet = trim((string) ($row['snippet'] ?? ($row['content'] ?? '')));
                        $lines[] = '[' . ($i + 1) . '] ' . ($title !== '' ? $title : $url)
                            . ($url !== '' ? ' (' . $url . ')' : '')
                            . ($snippet !== '' ? "\n    " . $snippet : '');
                    }
                    return ['ok' => true, 'output' => implode("\n", $lines)];
                },
            ],
            'url_fetch' => [
                'name' => 'url_fetch',
                'description' => 'Fetch and read the text content of a public http(s) web page.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'url' => ['type' => 'string', 'description' => 'The http(s) URL to fetch.'],
                    ],
                    'required' => ['url'],
                ],
                'handler' => static function (array $args, array $ctx): array {
                    $url = validate_url($args['url'] ?? null);
                    if ($url === null) {
                        return ['ok' => false, 'error' => 'URL is invalid or not http(s).'];
                    }
                    if (!tool_url_host_is_public($url)) {
                        return ['ok' => false, 'error' => 'URL points at a private or reserved network address.'];
                    }
                    if (!function_exists('curl_init')) {
                        return ['ok' => false, 'error' => 'cURL is not available.'];
                    }
                    $ch = curl_init();
                    curl_setopt_array($ch, [
                        CURLOPT_URL => $url,
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_TIMEOUT => 15,
                        CURLOPT_CONNECTTIMEOUT => 8,
                        CURLOPT_FOLLOWLOCATION => true,
                        CURLOPT_MAXREDIRS => 3,
                        CURLOPT_HTTPHEADER => ['User-Agent: chataiopensource-agent/1.0'],
                        CURLOPT_SSL_VERIFYPEER => true,
                        CURLOPT_SSL_VERIFYHOST => 2,
                    ]);
                    $body = curl_exec($ch);
                    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                    curl_close($ch);
                    if (!is_string($body) || $body === '') {
                        return ['ok' => false, 'error' => 'Failed to fetch the URL (HTTP ' . $status . ').'];
                    }
                    if ($status < 200 || $status >= 300) {
                        return ['ok' => false, 'error' => 'Fetch returned HTTP ' . $status . '.'];
                    }
                    // Strip tags and cut to a bounded size.
                    $text = trim(strip_tags($body));
                    $text = preg_replace('/\s+/u', ' ', $text) ?? '';
                    $text = truncate(clean_text($text, 60000), (int) ($ctx['max_output'] ?? 4000));
                    return ['ok' => true, 'output' => $text !== '' ? $text : '(Page contained no readable text.)'];
                },
            ],
            'calculator' => [
                'name' => 'calculator',
                'description' => 'Evaluate a safe arithmetic expression (numbers, + - * / and parentheses).',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'expression' => ['type' => 'string', 'description' => 'The arithmetic expression to evaluate.'],
                    ],
                    'required' => ['expression'],
                ],
                'handler' => static function (array $args, array $ctx): array {
                    $expr = trim((string) ($args['expression'] ?? ''));
                    if ($expr === '' || strlen($expr) > 200) {
                        return ['ok' => false, 'error' => 'Expression is missing or too long.'];
                    }
                    if (preg_match('/[^0-9a+\-*\/().\s]/', $expr)) {
                        return ['ok' => false, 'error' => 'Expression contains unsupported characters.'];
                    }
                    preg_match_all('/\d+(?:\.\d+)?|[+\-*\/().]/', $expr, $m);
                    $tokens = $m[0];
                    if ($tokens === []) {
                        return ['ok' => false, 'error' => 'Expression contains no numbers.'];
                    }
                    try {
                        $value = tool_calc_impl($tokens);
                    } catch (Throwable $e) {
                        return ['ok' => false, 'error' => 'Could not evaluate expression: ' . $e->getMessage()];
                    }
                    return ['ok' => true, 'output' => (string) $value];
                },
            ],
            'current_datetime' => [
                'name' => 'current_datetime',
                'description' => 'Get the current date and time (useful for time-sensitive reasoning).',
                'parameters' => ['type' => 'object', 'properties' => [], 'required' => []],
                'handler' => static function (array $args, array $ctx): array {
                    $tz = env('CHATAIOPS_APP_TIMEZONE', 'UTC');
                    try {
                        $dt = new DateTimeImmutable('now', new DateTimeZone(is_string($tz) && $tz !== '' ? $tz : 'UTC'));
                    } catch (Throwable) {
                        $dt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
                    }
                    return ['ok' => true, 'output' => $dt->format('Y-m-d H:i:s P (T)')];
                },
            ],
            'sb_write_file' => [
                'name' => 'sb_write_file',
                'description' => 'Create or overwrite a file in the sandbox project. Use this to build the project.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => 'Project-relative path, e.g. index.html or src/app.js.'],
                        'content' => ['type' => 'string', 'description' => 'The full file contents.'],
                    ],
                    'required' => ['path', 'content'],
                ],
                'handler' => static function (array $args, array $ctx): array {
                    $session = (string) ($ctx['sandbox_session'] ?? '');
                    $side = (string) ($ctx['sandbox_side'] ?? 'a');
                    if ($session === '') {
                        return ['ok' => false, 'error' => 'Sandbox session is not available.'];
                    }
                    $path = (string) ($args['path'] ?? '');
                    $content = (string) ($args['content'] ?? '');
                    $res = sandbox_write($session, $side, $path, $content);
                    if (!$res['ok']) {
                        return $res;
                    }
                    $issues = sandbox_validate_content($path, $content);
                    $note = $issues === [] ? 'validation ok' : 'validation: ' . implode('; ', $issues);
                    return ['ok' => true, 'output' => sprintf('Wrote %s (%d bytes). %s', $path, strlen($content), $note)];
                },
            ],
            'sb_read_file' => [
                'name' => 'sb_read_file',
                'description' => 'Read a file from the sandbox project.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => 'Project-relative path.'],
                    ],
                    'required' => ['path'],
                ],
                'handler' => static function (array $args, array $ctx): array {
                    $session = (string) ($ctx['sandbox_session'] ?? '');
                    $side = (string) ($ctx['sandbox_side'] ?? 'a');
                    if ($session === '') {
                        return ['ok' => false, 'error' => 'Sandbox session is not available.'];
                    }
                    $content = sandbox_read($session, $side, (string) ($args['path'] ?? ''));
                    if ($content === null) {
                        return ['ok' => false, 'error' => 'File not found or path is invalid.'];
                    }
                    return ['ok' => true, 'output' => $content];
                },
            ],
            'sb_list_dir' => [
                'name' => 'sb_list_dir',
                'description' => 'List all files currently in the sandbox project.',
                'parameters' => ['type' => 'object', 'properties' => [], 'required' => []],
                'handler' => static function (array $args, array $ctx): array {
                    $session = (string) ($ctx['sandbox_session'] ?? '');
                    $side = (string) ($ctx['sandbox_side'] ?? 'a');
                    if ($session === '') {
                        return ['ok' => false, 'error' => 'Sandbox session is not available.'];
                    }
                    $files = sandbox_list_files($session, $side);
                    if ($files === []) {
                        return ['ok' => true, 'output' => '(project is empty)'];
                    }
                    $lines = [];
                    foreach ($files as $f) {
                        $lines[] = sprintf('%s (%d bytes)', $f['path'], $f['size']);
                    }
                    return ['ok' => true, 'output' => implode("\n", $lines)];
                },
            ],
            'sb_search' => [
                'name' => 'sb_search',
                'description' => 'Search the sandbox project for a string. Returns path:line: match lines.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Text to search for (case-insensitive).'],
                    ],
                    'required' => ['query'],
                ],
                'handler' => static function (array $args, array $ctx): array {
                    $session = (string) ($ctx['sandbox_session'] ?? '');
                    $side = (string) ($ctx['sandbox_side'] ?? 'a');
                    if ($session === '') {
                        return ['ok' => false, 'error' => 'Sandbox session is not available.'];
                    }
                    $hits = sandbox_search($session, $side, (string) ($args['query'] ?? ''));
                    return ['ok' => true, 'output' => $hits !== '' ? $hits : '(no matches)'];
                },
            ],
            'sb_validate' => [
                'name' => 'sb_validate',
                'description' => 'Run lightweight syntax checks on the sandbox project (or one file). Returns any issues found.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => 'Optional single file to validate; omit to validate the whole project.'],
                    ],
                    'required' => [],
                ],
                'handler' => static function (array $args, array $ctx): array {
                    $session = (string) ($ctx['sandbox_session'] ?? '');
                    $side = (string) ($ctx['sandbox_side'] ?? 'a');
                    if ($session === '') {
                        return ['ok' => false, 'error' => 'Sandbox session is not available.'];
                    }
                    $path = (string) ($args['path'] ?? '');
                    if ($path !== '') {
                        $content = sandbox_read($session, $side, $path);
                        if ($content === null) {
                            return ['ok' => false, 'error' => 'File not found or path is invalid.'];
                        }
                        $issues = sandbox_validate_content($path, $content);
                        $out = $path . ': ' . ($issues === [] ? 'ok' : implode('; ', $issues));
                    } else {
                        $out = sandbox_validate_project($session, $side);
                    }
                    return ['ok' => true, 'output' => $out];
                },
            ],
        ];
        return $registry;
    }
}

if (!function_exists('tool_url_host_is_public')) {
    /**
     * Block SSRF to private/reserved/link-local hosts. Accepts a validated
     * http(s) URL. Best-effort: if the host can't be resolved we conservatively
     * allow it (cURL still enforces http(s) via validate_url and redirect caps).
     */
    function tool_url_host_is_public(string $url): bool
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        if ($host === '') {
            return false;
        }
        $host = strtolower(rtrim($host, '.'));
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return false;
        }
        $ip = filter_var($host, FILTER_VALIDATE_IP);
        if ($ip === false) {
            $resolved = gethostbyname($host);
            $ip = ($resolved !== '' && $resolved !== $host) ? filter_var($resolved, FILTER_VALIDATE_IP) : false;
        }
        if ($ip !== false) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return false;
            }
        }
        return true;
    }
}

if (!function_exists('tool_calc_impl')) {
    /** The actual evaluator, written without closure self-reference pitfalls. */
    function tool_calc_impl(array $tokens): float
    {
        $pos = 0;
        $n = count($tokens);

        $accept = static function (string $tok) use (&$pos, &$tokens): bool {
            if ($pos < count($tokens) && $tokens[$pos] === $tok) {
                $pos++;
                return true;
            }
            return false;
        };

        // Named recursion via a bindable function table.
        $primary = null;
        $term = null;
        $expr = null;

        $primary = static function () use (&$pos, &$tokens, &$expr, &$primary): float {
            if ($pos >= count($tokens)) {
                throw new RuntimeException('unexpected end of expression');
            }
            $tok = $tokens[$pos];
            if ($tok === '(') {
                $pos++;
                $val = $expr();
                if ($pos >= count($tokens) || $tokens[$pos] !== ')') {
                    throw new RuntimeException('missing closing parenthesis');
                }
                $pos++;
                return $val;
            }
            if (is_numeric($tok)) {
                $pos++;
                return (float) $tok;
            }
            throw new RuntimeException('unexpected token: ' . $tok);
        };

        $term = static function () use (&$pos, &$tokens, &$primary, &$term): float {
            $val = $primary();
            while ($pos < count($tokens)) {
                $tok = $tokens[$pos];
                if ($tok === '*') {
                    $pos++;
                    $val *= $primary();
                } elseif ($tok === '/') {
                    $pos++;
                    $den = $primary();
                    if ($den == 0.0) { throw new RuntimeException('division by zero'); }
                    $val /= $den;
                } else {
                    break;
                }
            }
            return $val;
        };

        $expr = static function () use (&$pos, &$tokens, &$term, &$expr): float {
            $val = $term();
            while ($pos < count($tokens)) {
                $tok = $tokens[$pos];
                if ($tok === '+') {
                    $pos++;
                    $val += $term();
                } elseif ($tok === '-') {
                    $pos++;
                    $val -= $term();
                } else {
                    break;
                }
            }
            return $val;
        };

        $result = $expr();
        if ($pos !== $n) {
            throw new RuntimeException('trailing tokens in expression');
        }
        return $result;
    }
}

if (!function_exists('tool_prompt_block')) {
    /**
     * Build the system-prompt tool list the model sees, so it can request
     * tools via the JSON-shim.
     */
    function tool_prompt_block(?array $tools = null): string
    {
        $tools ??= array_keys(tool_registry());
        $lines = [];
        foreach ($tools as $name) {
            $def = tool_registry()[$name] ?? null;
            if ($def === null) {
                continue;
            }
            $params = $def['parameters']['properties'] ?? [];
            $required = $def['parameters']['required'] ?? [];
            $paramStr = [];
            foreach ($params as $key => $schema) {
                $type = (string) ($schema['type'] ?? 'string');
                $desc = (string) ($schema['description'] ?? '');
                $paramStr[] = $key . ' (' . $type . '): ' . $desc;
            }
            $lines[] = '- ' . $name . ': ' . $def['description']
                . ($paramStr !== [] ? ' Args: ' . implode('; ', $paramStr) : '')
                . ($required !== [] ? ' Required: ' . implode(', ', $required) : '');
        }
        return "You have access to the following tools:\n" . implode("\n", $lines)
            . "\n\nTo use a tool, reply with ONLY a JSON object of the exact form "
            . "{\"tool\": \"<tool name>\", \"args\": {<arguments>}}. "
            . "Otherwise reply with your final answer in normal text.";
    }
}

if (!function_exists('parse_tool_call')) {
    /**
     * Extract a tool call from a model response. Understands a bare JSON object
     * or a JSON object inside ```json fences.
     *
     * The parser scans for the first JSON object that (a) is syntactically
     * valid and (b) decodes to an array carrying a `tool` string key. This
     * handles nested argument objects ({"tool":"web_search","args":{...}}),
     * which a character-class regex cannot. It never trusts content after a
     * closing brace, so trailing prose is harmless.
     *
     * @return array{tool:string,args:array}|null
     */
    function parse_tool_call(string $text): ?array
    {
        $text = trim($text);
        // Strip code fences.
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $text, $m)) {
            $text = trim($m[1]);
        }
        if ($text === '') {
            return null;
        }

        $length = strlen($text);
        // Scan from each '{' that looks like the start of a JSON object. Bail
        // quickly: we only ever try a bounded number of real candidates.
        $maxAttempts = 8;
        $attempts = 0;
        for ($i = 0; $i < $length && $attempts < $maxAttempts; $i++) {
            if ($text[$i] !== '{') {
                continue;
            }
            $attempts++;
            // Walk with a depth counter to a balanced closing brace or a hard cap.
            $depth = 0;
            $j = $i;
            for (; $j < $length && $j - $i < 4000; $j++) {
                $ch = $text[$j];
                if ($ch === '{') {
                    $depth++;
                } elseif ($ch === '}') {
                    $depth--;
                    if ($depth === 0) {
                        break;
                    }
                }
            }
            if ($depth !== 0 || $j >= $length) {
                continue;
            }
            $candidate = substr($text, $i, $j - $i + 1);
            $decoded = json_decode($candidate, true);
            if (!is_array($decoded) || !isset($decoded['tool']) || !is_string($decoded['tool'])) {
                continue;
            }
            $tool = $decoded['tool'];
            if (!isset(tool_registry()[$tool])) {
                return null;
            }
            $args = isset($decoded['args']) && is_array($decoded['args']) ? $decoded['args'] : [];
            return ['tool' => $tool, 'args' => $args];
        }
        return null;
    }
}

if (!function_exists('tool_execute')) {
    /**
     * Execute one tool call, returning a normalised result the agent can feed
     * back to the model.
     *
     * @return array{ok:bool,output:string,error:?string,tool:string}
     */
    function tool_execute(string $name, array $args, array $ctx = []): array
    {
        // Per-key tool permissions (Phase 1). The ctx carries the key that
        // authorised the call; without one, the tool is refused rather than
        // allowed by default - a missing key must not widen access.
        //
        // The guard is three-way:
        //   - a key is present  -> ALWAYS check it, even for an internal call;
        //   - no key, internal  -> allow (our own trusted server code);
        //   - no key, not internal -> refuse (fail closed).
        // `internal` is set by server code only, never from request input, and
        // it never waives the per-key check: a key that is present must be
        // granted the tool.
        //
        // The guard runs before the unknown-tool lookup so that an unkeyed
        // external caller gets the same generic refusal whatever it asks for.
        $hasKey = array_key_exists('api_key', $ctx);
        $isInternal = ($ctx['internal'] ?? false) === true;
        if ($hasKey) {
            $key = (string) ($ctx['api_key'] ?? '');
            $check = api_key_can_call($key, $name);
            if (!$check['allowed']) {
                return [
                    'ok' => false,
                    'output' => '',
                    'error' => 'Tool not permitted for this key (' . $check['reason'] . ').',
                    'tool' => $name,
                ];
            }
        } elseif (!$isInternal) {
            // No key and not server-internal: refuse (fail closed).
            return [
                'ok' => false,
                'output' => '',
                'error' => 'Tool not permitted (no key).',
                'tool' => $name,
            ];
        }
        $def = tool_registry()[$name] ?? null;
        if ($def === null) {
            return ['ok' => false, 'output' => '', 'error' => 'Unknown tool: ' . $name, 'tool' => $name];
        }
        $ctx['max_output'] = (int) ($ctx['max_output'] ?? 4000);
        try {
            $result = ($def['handler'])($args, $ctx);
        } catch (Throwable $e) {
            return ['ok' => false, 'output' => '', 'error' => 'Tool failed: ' . $e->getMessage(), 'tool' => $name];
        }
        if (!is_array($result)) {
            return ['ok' => false, 'output' => '', 'error' => 'Tool returned a malformed result.', 'tool' => $name];
        }
        $ok = (bool) ($result['ok'] ?? false);
        $output = (string) ($result['output'] ?? '');
        if ($ok && $output === '') {
            $ok = false;
            $output = '';
        }
        if ($ok) {
            // Record the call's cost. web_search is the only tool with a real
            // marginal cost (the operator's Tavily/Serper/Brave key); the
            // others cost 0 but are still recorded so the usage ledger shows
            // WHICH tools a key called.
            try {
                $cost = 0.0;
                if ($name === 'web_search') {
                    $cost = websearch_paid_cost();
                }
                // The operator's search key paid for this query whoever
                // triggered it, so the global cap must see it - including for
                // a BYOK visitor.
                if ($name === 'web_search' && $cost > 0) {
                    cost_guard_record($cost);
                }
                // Per-key quota. A BYOK key is a no-op inside
                // api_key_record_call().
                if (array_key_exists('api_key', $ctx)) {
                    api_key_record_call((string) ($ctx['api_key'] ?? ''), $name, $cost);
                }
                // BYOK search cost attribution: when a BYOK visitor triggers a
                // paid search, the operator's search key is spent. Record this
                // in the llm_usage ledger so the spend is visible even though
                // no server key is attributed.
                if ($name === 'web_search' && $cost > 0 && !array_key_exists('api_key', $ctx)) {
                    try {
                        require_once __DIR__ . '/db.php';
                        $pdo = get_db();
                        $stmt = $pdo->prepare(
                            'INSERT INTO llm_usage (model_id, tokens_in, tokens_out, est_cost_usd) VALUES (:mid, :tin, :tout, :cost)'
                        );
                        $stmt->execute([
                            ':mid' => 0,
                            ':tin' => 0,
                            ':tout' => 0,
                            ':cost' => round($cost, 6),
                        ]);
                    } catch (Throwable $e) {
                        // Logging must never break a tool call.
                    }
                }
            } catch (Throwable $e) {
                // Recording must never break the tool call.
            }
        }
        return [
            'ok' => $ok,
            'output' => truncate(clean_text($output, 6000), (int) $ctx['max_output']),
            'error' => $ok ? null : (string) ($result['error'] ?? 'Tool produced no output.'),
            'tool' => $name,
        ];
    }
}

if (!function_exists('tool_result_message')) {
    /** Format a tool result as a user-turn message to feed back to the model. */
    function tool_result_message(array $result): string
    {
        if ($result['ok']) {
            return "Tool {" . $result['tool'] . "} returned:\n" . $result['output'];
        }
        return "Tool {" . $result['tool'] . "} failed: " . $result['error'];
    }
}

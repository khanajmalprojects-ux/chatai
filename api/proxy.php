<?php
declare(strict_types=1);

/**
 * AI proxy (OpenAI-compatible chat completions) for the $1 donation's
 * 30-day unlimited access code.
 *
 *   POST /api/proxy.php  (also /v1/chat/completions)
 *   Authorization: Bearer <access code>
 *
 * The bearer token is the donor's activated, unexpired 30-day access code.
 * While access is active the proxy forwards the request to a ready free model
 * and returns an OpenAI-style response. There is no token limit during the
 * 30 days; the normal per-code rate limit only stops abuse.
 *
 * Request body (JSON):
 *   { "model": "auto", "messages": [{"role":"user","content":"..."}],
 *     "temperature": 0.7, "max_tokens": 1024 }
 *
 * GET with the same header returns the pass expiry and the available models.
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/usage.php';
require_once __DIR__ . '/../includes/llm.php';

if (!function_exists('proxy_bearer_token')) {
    function proxy_bearer_token(): string
    {
        $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if ($auth === '' && function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $name => $value) {
                if (strcasecmp((string) $name, 'Authorization') === 0) {
                    $auth = (string) $value;
                    break;
                }
            }
        }
        if ($auth === '' && function_exists('apache_request_headers')) {
            foreach ((array) apache_request_headers() as $name => $value) {
                if (strcasecmp((string) $name, 'Authorization') === 0) {
                    $auth = (string) $value;
                    break;
                }
            }
        }
        if (stripos($auth, 'bearer ') === 0) {
            return trim(substr($auth, 7));
        }
        $key = (string) ($_SERVER['HTTP_X_API_KEY'] ?? '');
        if ($key !== '') {
            return trim($key);
        }
        return '';
    }
}

if (!function_exists('proxy_message_text')) {
    /** Flatten an OpenAI message content value (string or content blocks) to text. */
    function proxy_message_text(mixed $content): string
    {
        if (is_string($content)) {
            return trim($content);
        }
        if (is_array($content)) {
            $parts = [];
            foreach ($content as $block) {
                if (is_array($block) && isset($block['text']) && is_string($block['text'])) {
                    $parts[] = $block['text'];
                } elseif (is_string($block)) {
                    $parts[] = $block;
                }
            }
            return trim(implode("\n", $parts));
        }
        return '';
    }
}

if (!function_exists('proxy_ready_models')) {
    /** @return list<array<string,mixed>> */
    function proxy_ready_models(): array
    {
        return fetch_ready_models_for_arena('text');
    }
}

if (!function_exists('proxy_pick_model')) {
    /**
     * Pick a ready free text model by id, name, api_model_id, or the configured
     * default. Returns null when a requested name does not match.
     *
     * @param list<array<string,mixed>> $ready
     * @return array<string,mixed>|null
     */
    function proxy_pick_model(array $ready, string $wanted): ?array
    {
        if ($ready === []) {
            return null;
        }
        $wanted = trim($wanted);
        if ($wanted === '' || strtolower($wanted) === 'auto') {
            foreach ($ready as $m) {
                $configured = trim((string) env('CHATAIOPS_PROXY_MODEL', ''));
                if ($configured !== '' && strcasecmp((string) $m['name'], $configured) === 0) {
                    return $m;
                }
            }
            return $ready[0];
        }
        foreach ($ready as $m) {
            if (preg_match('/^\d+$/', $wanted) === 1 && (int) $m['id'] === (int) $wanted) {
                return $m;
            }
            if (strcasecmp((string) $m['name'], $wanted) === 0
                || strcasecmp((string) $m['api_model_id'], $wanted) === 0
                || strcasecmp(model_display_name($m), $wanted) === 0) {
                return $m;
            }
        }
        return null;
    }
}

handle_cors();

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    json_error('Method not allowed. Use GET or POST.', 405);
}

$token = proxy_bearer_token();
if ($token === '') {
    json_error('Missing API key. Send: Authorization: Bearer <your access code>.', 401);
}
$row = access_pass_lookup($token);
if ($row === null) {
    json_error('Invalid pass code.', 401);
}
$pass = access_pass_check($row);
if (!$pass['ok']) {
    json_error((string) ($pass['error'] ?? 'Pass not active.'), (int) ($pass['status'] ?? 403));
}

$codeHash = hash('sha256', (string) ($row['code'] ?? ''));
if (!rate_limit('proxy_' . $codeHash, 120, 60)) {
    api_error('RATE_LIMIT', 'Rate limit exceeded. Please try again later.', 429, ['retry_after' => 60]);
}

$ready = proxy_ready_models();
$modelNames = array_values(array_map('model_display_name', $ready));

if ($method === 'GET') {
    $defaultModel = proxy_pick_model($ready, '');
    json_ok([
        'active' => true,
        'expires_at' => $pass['expires_at'] ?? null,
        'endpoint' => rtrim((string) env('CHATAIOPS_SITE_URL', 'https://chataiopensource.com'), '/') . '/v1/chat/completions',
        'model' => $defaultModel !== null ? model_display_name($defaultModel) : null,
        'models' => $modelNames,
        'unlimited' => true,
    ]);
}

$contentLength = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
if ($contentLength > 1048576) {
    json_error('Request body too large (max 1 MB).', 413);
}

$data = request_json();
if (!empty($data['stream'])) {
    json_error('Streaming is not supported on the proxy. Set stream to false.', 400);
}

// Normalise messages: last user message is the prompt; earlier turns become
// history; all system messages are joined into the system instruction.
$rawMessages = $data['messages'] ?? null;
if (!is_array($rawMessages) || $rawMessages === []) {
    $prompt = trim((string) ($data['prompt'] ?? ''));
    if ($prompt === '') {
        json_error('Send a messages array or a prompt string.', 400);
    }
    $rawMessages = [['role' => 'user', 'content' => $prompt]];
}

$systemParts = [];
$dialog = [];
$totalChars = 0;
foreach (array_slice(array_values($rawMessages), -40) as $msg) {
    if (!is_array($msg)) {
        continue;
    }
    $role = strtolower(trim((string) ($msg['role'] ?? 'user')));
    $text = proxy_message_text($msg['content'] ?? '');
    if ($text === '') {
        continue;
    }
    if ($totalChars + strlen($text) > 60000) {
        json_error('Conversation is too large (max ~60,000 characters).', 413);
    }
    $totalChars += strlen($text);
    if ($role === 'system') {
        $systemParts[] = $text;
        continue;
    }
    if ($role !== 'assistant') {
        $role = 'user';
    }
    $dialog[] = ['role' => $role, 'content' => $text];
}

$lastUserIndex = null;
for ($i = count($dialog) - 1; $i >= 0; $i--) {
    if ($dialog[$i]['role'] === 'user') {
        $lastUserIndex = $i;
        break;
    }
}
if ($lastUserIndex === null) {
    json_error('Send at least one user message.', 400);
}
$userPrompt = clean_text($dialog[$lastUserIndex]['content'], 24000);
if ($userPrompt === '') {
    json_error('Prompt cannot be empty.', 400);
}
$history = [];
foreach (array_slice($dialog, 0, $lastUserIndex) as $turn) {
    $clean = clean_text($turn['content'], 12000);
    if ($clean !== '') {
        $history[] = ['role' => $turn['role'], 'content' => $clean];
    }
}
$system = clean_text(implode("\n\n", $systemParts), 8000);

$wanted = trim((string) ($data['model'] ?? ''));
$model = proxy_pick_model($ready, $wanted);
if ($model === null) {
    if ($ready === []) {
        json_error('No text models are ready. Configure a provider key or keep the local demo models active.', 503);
    }
    json_error('Unknown model. Send GET /api/proxy.php with your access code to list available models.', 400);
}

$style = [];
if (isset($data['temperature']) && is_numeric($data['temperature'])) {
    $style['temperature'] = max(0.0, min(2.0, (float) $data['temperature']));
}
if (isset($data['max_tokens']) && is_numeric($data['max_tokens'])) {
    $style['max_tokens'] = max(16, min(4096, (int) $data['max_tokens']));
}

$result = llm_call_one($model, $userPrompt, $system !== '' ? $system : null, $history, $style);
if (empty($result['ok'])) {
    $message = clean_text((string) ($result['error'] ?? 'Model call failed.'), 300);
    json_error($message !== '' ? $message : 'Model call failed.', 502);
}

$text = (string) ($result['text'] ?? '');
$promptTokens = llm_estimate_tokens($userPrompt . "\n" . $system);
$completionTokens = llm_estimate_tokens($text);

json_response([
    'id' => 'chatcmpl-' . bin2hex(random_bytes(8)),
    'object' => 'chat.completion',
    'created' => time(),
    'model' => model_display_name($model),
    'choices' => [[
        'index' => 0,
        'message' => ['role' => 'assistant', 'content' => $text],
        'finish_reason' => 'stop',
    ]],
    'usage' => [
        'prompt_tokens' => $promptTokens,
        'completion_tokens' => $completionTokens,
        'total_tokens' => $promptTokens + $completionTokens,
    ],
    'pass' => [
        'expires_at' => $pass['expires_at'] ?? null,
        'unlimited' => true,
    ],
]);

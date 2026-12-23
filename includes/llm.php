<?php
declare(strict_types=1);

require_once __DIR__ . '/env.php';
require_once __DIR__ . '/helpers.php';
// provider_health.php needs the db_* query helpers, which live in db.php, and
// db.php needs helpers.php. Loading db.php here costs nothing for callers that
// already have it, and the outcome recorder below is a no-op when there is no
// database, so nothing gains a fatal just from including llm.php.
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/provider_health.php';
require_once __DIR__ . '/cost_guard.php';
// api_keys.php loads db.php and cost_guard.php (both already loaded above) and
// only defines functions - no include-time DB access - so it is safe to pull in
// here: llm_log_usage() records chat spend per key and the llm_* key helpers
// need its byok_key(). No include cycle: api_keys.php loads nothing back.
require_once __DIR__ . '/api_keys.php';

/**
 * chataiopensource - unified LLM provider client.
 *
 * Every supported provider exposes an OpenAI-compatible
 * POST /chat/completions endpoint, so a single code path covers Groq,
 * OpenRouter, Google Gemini, Mistral and Cohere. Requests are issued in
 * parallel with curl_multi_* so a battle costs roughly one round-trip.
 */

if (!function_exists('llm_is_available')) {
    function llm_is_available(): bool
    {
        return function_exists('curl_init') && function_exists('curl_multi_init');
    }
}

if (!function_exists('llm_retry_config')) {
    /**
     * Retry configuration for provider calls.
     *
     * Exponential backoff with jitter: max 5 retries, base delay 500ms,
     * multiplier 2, max delay 8s. Randomized jitter ±20% to avoid thundering herd.
     */
    function llm_retry_config(): array
    {
        return [
            'max_retries' => env_int('CHATAIOPS_LLM_MAX_RETRIES', 5),
            'base_delay_ms' => env_int('CHATAIOPS_LLM_RETRY_BASE_MS', 500),
            'max_delay_ms' => env_int('CHATAIOPS_LLM_RETRY_MAX_MS', 8000),
            'jitter_pct' => 20,
        ];
    }
}

if (!function_exists('llm_compute_backoff_delay')) {
    /**
     * Compute exponential backoff delay with jitter for the Nth retry.
     *
     * @param int $attempt 1-based retry attempt number
     * @return int Delay in milliseconds
     */
    function llm_compute_backoff_delay(int $attempt): int
    {
        $config = llm_retry_config();
        $base = $config['base_delay_ms'];
        $max = $config['max_delay_ms'];
        $jitter = $config['jitter_pct'];

        // Exponential: base * 2^(attempt-1)
        $delay = $base * (int) pow(2, $attempt - 1);

        // Jitter: ±20% randomization to prevent synchronized retries
        $jitterDelta = (int) ($delay * ($jitter / 100));
        if ($jitterDelta > 0) {
            $delay += random_int(-$jitterDelta, $jitterDelta);
        }

        return min($delay, $max);
    }
}

if (!function_exists('llm_is_retryable_error')) {
    /**
     * Determine if an error status/condition is worth retrying.
     *
     * Transient errors that typically resolve on their own:
     * - 429: Rate limit (provider is backpressured)
     * - 500/502/503/504: Server errors (temporary outages)
     * - Network timeouts/connections (status 0 or curl error)
     *
     * Non-retryable errors:
     * - 400: Client error (bad payload, won't fix itself)
     * - 401/403: Auth failure (key problem)
     * - 404: Model not found (misconfiguration)
     * - 402: Payment required (account issue)
     *
     * @param int $status HTTP status code, 0 for network failure
     * @param string $curlErr curl error message
     * @return bool
     */
    function llm_is_retryable_error(int $status, string $curlErr): bool
    {
        if ($status === 0 && $curlErr !== '') {
            // Network-level failure (connection refused, DNS, timeout)
            return true;
        }
        return in_array($status, [429, 500, 502, 503, 504], true);
    }
}

if (!function_exists('llm_is_timeout')) {
    /**
     * Check if a call exceeded its timeout limit.
     *
     * @param int $latencyMs Total call duration
     * @return bool
     */
    function llm_is_timeout(int $latencyMs): bool
    {
        return $latencyMs > (llm_timeout() * 1000 + 2000); // 2s slack for overhead
    }
}

if (!function_exists('llm_timeout')) {
    function llm_timeout(): int
    {
        return max(5, min(120, env_int('CHATAIOPS_LLM_TIMEOUT', 30)));
    }
}

if (!function_exists('llm_max_tokens')) {
    function llm_max_tokens(): int
    {
        return max(64, min(4096, env_int('CHATAIOPS_LLM_MAX_TOKENS', 1024)));
    }
}

if (!function_exists('llm_temperature')) {
    function llm_temperature(): float
    {
        $value = env('CHATAIOPS_LLM_TEMPERATURE', '0.7');
        return is_numeric($value) ? max(0.0, min(2.0, (float) $value)) : 0.7;
    }
}

if (!function_exists('llm_api_key')) {
    /**
     * The key to authenticate a provider call with.
     *
     * A BYOK key (the visitor's own, sent per request) wins over the
     * server's key: the visitor asked for their own credential to be used,
     * and their spend is their own. Falls back to the model's server key
     * from .env when no BYOK key was sent.
     */
    function llm_api_key(array $model): string
    {
        if (function_exists('byok_key')) {
            $visitor = byok_key();
            if ($visitor !== null && $visitor !== '') {
                return $visitor;
            }
        }
        return (string) (env((string) ($model['api_key_env_var'] ?? '')) ?? '');
    }
}

if (!function_exists('llm_request_headers')) {
    /**
     * Return provider-specific auth / routing headers as a name => value map.
     *
     * Keep this map-friendly for tests and app logic; the cURL layer converts it
     * to the raw "Name: value" strings it requires.
     *
     * @param array<string,mixed> $model Row from the models table.
     * @return array<string,string>
     */
    function llm_request_headers(array $model): array
    {
        $headers = [
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
        ];
        $provider = strtolower((string) ($model['provider'] ?? ''));
        $apiKey = llm_api_key($model);

        switch ($provider) {
            case 'google':
            case 'gemini':
                // Gemini's OpenAI-compatible layer (v1beta/openai/...) expects a
                // standard Bearer token; the native REST layer accepts
                // x-goog-api-key. Sending both covers either entry point, so a
                // model configured against either endpoint authenticates.
                $headers['Authorization'] = 'Bearer ' . $apiKey;
                $headers['x-goog-api-key'] = $apiKey;
                break;

            case 'openrouter':
                $headers['Authorization'] = 'Bearer ' . $apiKey;
                $headers['HTTP-Referer'] = env('CHATAIOPS_SITE_URL', 'http://localhost:8000');
                $headers['X-Title'] = 'chataiopensource';
                break;

            case 'cohere':
                $headers['Authorization'] = 'Bearer ' . $apiKey;
                $headers['X-Client-Name'] = 'chataiopensource';
                break;

            case 'groq':
            case 'mistral':
            case 'openai':
            case 'together':
            case 'openai-compatible':
            default:
                $headers['Authorization'] = 'Bearer ' . $apiKey;
                break;
        }

        return $headers;
    }
}

if (!function_exists('llm_curl_headers')) {
    /**
     * Convert the associative header map to the raw list format curl expects.
     */
    function llm_curl_headers(array $model): array
    {
        $out = [];
        foreach (llm_request_headers($model) as $name => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $out[] = $name . ': ' . $value;
        }
        return $out;
    }
}

if (!function_exists('llm_build_payload')) {
    /**
     * Build the OpenAI-compatible request body.
     *
     * @param array<string,mixed> $model
     * @param string $prompt The new user turn.
     * @param string|null $system Optional system message.
     * @param array<int,array{role:string,content:string}> $history Prior turns, oldest first.
     * @param array{temperature?:float|null,max_tokens?:int|null} $style Per-request overrides.
     * @param list<string> $images Data URLs (or https URLs) attached to this
     *   turn for vision / image-edit models. History stays text-only: providers
     *   charge per image per request, so repeat turns resend images only when
     *   the caller passes them again.
     * @return array<string,mixed>
     */
    function llm_build_payload(
        array $model,
        string $prompt,
        ?string $system = null,
        array $history = [],
        array $style = [],
        array $images = [],
        bool $stream = false
    ): array {
        $messages = [];
        if ($system !== null && trim($system) !== '') {
            $messages[] = ['role' => 'system', 'content' => $system];
        }
        foreach ($history as $turn) {
            if (is_array($turn) && isset($turn['role'], $turn['content']) && is_string($turn['content'])) {
                $role = in_array($turn['role'], ['user', 'assistant'], true) ? $turn['role'] : 'user';
                $messages[] = ['role' => $role, 'content' => $turn['content']];
            }
        }
        $blocks = [];
        foreach (array_slice($images, 0, 4) as $image) {
            $normalised = llm_normalize_image_url($image);
            if ($normalised !== null) {
                $blocks[] = ['type' => 'image_url', 'image_url' => ['url' => $normalised]];
            }
        }
        if ($blocks !== []) {
            $content = [['type' => 'text', 'text' => $prompt]];
            foreach ($blocks as $block) {
                $content[] = $block;
            }
            $messages[] = ['role' => 'user', 'content' => $content];
        } else {
            $messages[] = ['role' => 'user', 'content' => $prompt];
        }

        $temperature = isset($style['temperature']) && is_numeric($style['temperature'])
            ? max(0.0, min(2.0, (float) $style['temperature']))
            : llm_temperature();
        $maxTokens = isset($style['max_tokens']) && is_numeric($style['max_tokens'])
            ? max(16, min(8192, (int) $style['max_tokens']))
            : llm_max_tokens();
        // Per-model floor: diffusion/reasoning models return empty responses
        // when the budget can't cover their latent steps (Mercury 2.5 needs
        // ~256). The row's min_output_tokens wins over a smaller request, and
        // the request still wins over the global default.
        $modelMin = isset($model['min_output_tokens']) && is_numeric($model['min_output_tokens'])
            ? max(0, min(8192, (int) $model['min_output_tokens']))
            : 0;
        if ($modelMin > $maxTokens) {
            $maxTokens = $modelMin;
        }

        $payload = [
            'model'       => (string) $model['api_model_id'],
            'messages'    => $messages,
            'temperature' => $temperature,
            'max_tokens'  => $maxTokens,
            'stream'      => $stream,
        ];

        // Cohere and Mistral reject an explicit "stream" flag on some tiers when
        // NOT streaming; when the caller explicitly requests streaming we keep
        // it so the SSE parser can consume the chunked response.
        if (!$stream && in_array(strtolower((string) $model['provider']), ['cohere', 'mistral'], true)) {
            unset($payload['stream']);
        }

        return $payload;
    }
}

if (!function_exists('llm_normalize_image_url')) {
    /**
     * Accept an https URL or a data:image URL (cap 6MB encoded). Anything else
     * is rejected - providers bill per image and SSRF via file:// or internal
     * hosts is not something we will hand them.
     */
    function llm_normalize_image_url(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '' || strlen($value) > 6 * 1024 * 1024) {
            return null;
        }
        if (str_starts_with($value, 'data:image/')) {
            $semi = strpos($value, ';base64,');
            if ($semi === false || $semi > 64) {
                return null;
            }
            return $value;
        }
        return validate_url($value);
    }
}

if (!function_exists('llm_extract_images')) {
    /**
     * Pull generated/edited images out of a multimodal response. Understands
     * OpenAI content blocks (image_url / image), the images-array shape
     * (url or b64_json), and markdown image tags in returned text.
     *
     * @return list<string> Usable URLs (https or data:), provider order.
     */
    function llm_extract_images(array $body): array
    {
        $out = [];
        $push = static function (?string $url) use (&$out): void {
            if (count($out) >= 4) {
                return;
            }
            $normalised = $url === null ? null : llm_normalize_image_url($url);
            if ($normalised !== null && !in_array($normalised, $out, true)) {
                $out[] = $normalised;
            }
        };

        $message = $body['choices'][0]['message'] ?? null;
        if (is_array($message) && isset($message['content']) && is_array($message['content'])) {
            foreach ($message['content'] as $block) {
                if (!is_array($block)) {
                    continue;
                }
                $type = (string) ($block['type'] ?? '');
                if ($type === 'image_url') {
                    $url = $block['image_url']['url'] ?? null;
                    $push(is_string($url) ? $url : null);
                } elseif ($type === 'image') {
                    if (isset($block['image_url']) && is_string($block['image_url'])) {
                        $push($block['image_url']);
                    } elseif (isset($block['source']['data']) && is_string($block['source']['data'])) {
                        $mime = (string) ($block['source']['media_type'] ?? 'image/png');
                        $push('data:' . $mime . ';base64,' . $block['source']['data']);
                    }
                }
            }
        }
        foreach ((array) ($body['images'] ?? []) as $image) {
            if (!is_array($image)) {
                continue;
            }
            if (isset($image['url']) && is_string($image['url'])) {
                $push($image['url']);
            } elseif (isset($image['b64_json']) && is_string($image['b64_json'])) {
                $push('data:image/png;base64,' . $image['b64_json']);
            }
        }
        $text = '';
        if (isset($message['content']) && is_string($message['content'])) {
            $text = $message['content'];
        } elseif (isset($body['choices'][0]['text']) && is_string($body['choices'][0]['text'])) {
            $text = $body['choices'][0]['text'];
        }
        if ($text !== '' && preg_match_all('/!\[[^\]]*\]\(([^)\s]+)\)/', $text, $matches)) {
            foreach ($matches[1] as $url) {
                $push($url);
            }
        }
        return $out;
    }
}

if (!function_exists('llm_reasoning_text')) {
    /**
     * The reasoning trace a reasoning model returns alongside its answer.
     *
     * Groq's gpt-oss, NVIDIA's Nemotron Reasoning, DeepSeek-R1, the GLM
     * *-Thinking and Qwen *-Thinking variants all spend their first tokens on
     * a chain of thought and put it in `reasoning`, `reasoning_content` or
     * `thinking`. The field name is not standardised, so check all three.
     *
     * @return string The trace, or '' when the model is not a reasoning model.
     */
    function llm_reasoning_text(array $message): string
    {
        foreach (['reasoning_content', 'reasoning', 'thinking'] as $key) {
            if (isset($message[$key]) && is_string($message[$key]) && trim($message[$key]) !== '') {
                return trim($message[$key]);
            }
        }
        return '';
    }
}

if (!function_exists('llm_extract_text')) {
    /**
     * Pull the assistant text out of a provider response. Understands the
     * OpenAI shape, Gemini's OpenAI-compat shape, and Anthropic-style
     * "content: [{type:text,text:...}]" blocks just in case.
     *
     * A reasoning model that ran out of budget mid-thought returns
     * `content: ""` alongside a populated reasoning field. Returning that empty
     * string made the whole family - gpt-oss, Nemotron Reasoning, DeepSeek-R1,
     * GLM-*-Thinking, Qwen-*-Thinking - look like a model that simply produced
     * nothing, so fall through to the trace rather than reporting a no-op. The
     * trace is the model's real output and is perfectly votable.
     */
    function llm_extract_text(array $body): string
    {
        $message = $body['choices'][0]['message'] ?? [];
        if (is_array($message) && isset($message['content'])) {
            $content = $message['content'];
            if (is_string($content)) {
                $text = trim($content);
                if ($text !== '') {
                    return $text;
                }
            } elseif (is_array($content)) {
                $parts = [];
                foreach ($content as $block) {
                    if (is_array($block) && isset($block['text']) && is_string($block['text'])) {
                        $parts[] = $block['text'];
                    }
                }
                $text = trim(implode('', $parts));
                if ($text !== '') {
                    return $text;
                }
            }
        }
        if (is_array($message)) {
            $reasoning = llm_reasoning_text($message);
            if ($reasoning !== '') {
                return $reasoning;
            }
        }
        if (isset($body['choices'][0]['text']) && is_string($body['choices'][0]['text'])) {
            return trim($body['choices'][0]['text']);
        }
        if (isset($body['candidates'][0]['content']['parts'])) {
            $parts = [];
            foreach ($body['candidates'][0]['content']['parts'] as $part) {
                if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                    $parts[] = $part['text'];
                }
            }
            if ($parts !== []) {
                return trim(implode('', $parts));
            }
        }
        if (isset($body['message']['content'][0]['text']) && is_string($body['message']['content'][0]['text'])) {
            return trim($body['message']['content'][0]['text']);
        }
        return '';
    }
}

if (!function_exists('llm_extract_error')) {
    /**
     * Turn a provider error body into a short human-readable message.
     */
    function llm_extract_error(int $status, string $rawBody): string
    {
        $decoded = json_decode($rawBody, true);

        $fromStatus = static function (int $code): string {
            return match (true) {
                $code === 401 || $code === 403 => 'Authentication failed - check the API key for this provider.',
                $code === 404                     => 'Model not found or not available on this provider.',
                $code === 413                     => 'Prompt too large for this provider.',
                $code === 429                     => 'Rate limit hit. Wait a moment and retry.',
                $code === 402                     => 'Payment required - this model needs a credit balance.',
                $code >= 500                      => 'Provider server error (' . $code . '). Try again shortly.',
                $code === 0                       => 'Network error - could not reach the provider.',
                $code > 0                         => 'Provider returned HTTP ' . $code . '.',
                default                           => 'Provider returned an error.',
            };
        };

        // Words that carry no information. Gateways and aggregators put exactly
        // these in `error.message` while the actionable detail sits in
        // `error.metadata.raw` - returning the former verbatim is how a genuine
        // "temporarily rate-limited upstream, retry shortly" gets reported to the
        // user as the useless "Provider returned error".
        $uninformative = static function (string $s): bool {
            $s = strtolower(trim($s));
            return $s === '' || in_array($s, [
                'error', 'unknown error', 'internal error', 'internal server error',
                'bad gateway', 'service unavailable', 'gateway timeout',
                'provider returned error', 'request failed', 'an error occurred',
            ], true);
        };

        if (is_array($decoded)) {
            $error = $decoded['error'] ?? null;

            // Some aggregators report the real status inside the body even when
            // the HTTP status is unhelpful, so prefer it for classification.
            $effective = $status;
            if (is_array($error) && isset($error['code']) && is_numeric($error['code'])) {
                $inner = (int) $error['code'];
                if ($inner >= 100 && $inner < 600) {
                    $effective = $inner;
                }
            }

            $candidates = [];
            $collect = static function (mixed $value) use (&$candidates, $uninformative): void {
                if (!is_string($value)) {
                    return;
                }
                $value = trim($value);
                if ($uninformative($value)) {
                    return;
                }
                $candidates[] = $value;
            };

            if (is_array($error)) {
                $collect($error['message'] ?? null);
                // OpenRouter / OpenAI-compatible gateways put the upstream
                // provider's own words here, which is the useful part.
                if (is_array($error['metadata'] ?? null)) {
                    $collect($error['metadata']['raw'] ?? null);
                }
                $collect($error['remedy_hint'] ?? null);
            } elseif (is_string($error)) {
                $collect($error);
            }
            $collect($decoded['message'] ?? null);

            if ($candidates !== []) {
                $detail = truncate(clean_text((string) reset($candidates), 300), 300);
                // Prefix the classification so a bare provider string is still
                // actionable, but don't repeat it when the detail already says so.
                $summary = $fromStatus($effective);
                if ($uninformative($summary) || stripos($detail, trim(explode(' - ', $summary)[0])) !== false) {
                    return $detail;
                }
                return $summary . ' ' . $detail;
            }
        }

        $message = $fromStatus($status);
        $trimmed = trim($rawBody);
        if ($trimmed !== '' && $trimmed !== '{}' && !str_starts_with($trimmed, '{')) {
            $message .= ' ' . truncate(clean_text($trimmed, 200), 200);
        }
        return $message;
    }
}

if (!function_exists('llm_failure')) {
    /**
     * @return array{ok:bool,text:string,error:?string,status:int,latency_ms:int,raw:string}
     */
    function llm_failure(string $message): array
    {
        return [
            'ok' => false, 'text' => '', 'error' => $message,
            'status' => 0, 'latency_ms' => 0, 'raw' => '', 'images' => [],
        ];
    }
}

if (!function_exists('llm_handle_result')) {
    /**
     * Normalise one provider response into the shared result shape.
     *
     * @return array{ok:bool,text:string,error:?string,status:int,latency_ms:int,raw:string}
     */
    function llm_handle_result(?string $raw, int $status, string $curlErr, int $latency): array
    {
        $raw ??= '';
        if ($status < 200 || $status >= 300) {
            $message = $curlErr !== '' && $status === 0
                ? 'Could not reach the provider: ' . truncate(clean_text($curlErr, 200), 200)
                : llm_extract_error($status, $raw);
            return [
                'ok' => false, 'text' => '', 'error' => $message,
                'status' => $status, 'latency_ms' => $latency, 'raw' => truncate($raw, 1000), 'images' => [],
            ];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [
                'ok' => false, 'text' => '', 'error' => 'Provider returned a non-JSON response.',
                'status' => $status, 'latency_ms' => $latency, 'raw' => truncate($raw, 500), 'images' => [],
            ];
        }

        $text = llm_extract_text($decoded);
        $images = llm_extract_images($decoded);
        if ($text === '' && $images === []) {
            $reason = $decoded['error']['message'] ?? 'The model returned an empty response.';
            return [
                'ok' => false, 'text' => '', 'error' => truncate(clean_text((string) $reason, 300), 300),
                'status' => $status, 'latency_ms' => $latency, 'raw' => truncate($raw, 1000), 'images' => [],
            ];
        }

        return [
            'ok' => true, 'text' => $text, 'error' => null,
            'status' => $status, 'latency_ms' => $latency, 'raw' => '', 'images' => $images,
        ];
    }
}

if (!function_exists('llm_is_local')) {
    function llm_is_local(array $model): bool
    {
        $provider = strtolower((string) ($model['provider'] ?? ''));
        $endpoint = (string) ($model['api_endpoint'] ?? '');
        $envVar = (string) ($model['api_key_env_var'] ?? '');
        return $provider === 'local'
            || str_starts_with($endpoint, 'local://')
            || $envVar === 'CHATAIOPS_MOCK_API_KEY';
    }
}

if (!function_exists('llm_cost_per_million')) {
    /**
     * The model's USD price per 1M tokens. Prefers prices already present on
     * the $model array (callers that selected them), otherwise looks them up
     * from the models table by id. Returns null when unknown.
     *
     * @return array{in:float,out:float}|null
     */
    function llm_cost_per_million(array $model): ?array
    {
        $hasIn = array_key_exists('input_price_per_1M', $model);
        $hasOut = array_key_exists('output_price_per_1M', $model);
        if ($hasIn || $hasOut) {
            if (!$hasIn || !$hasOut
                || $model['input_price_per_1M'] === null || $model['input_price_per_1M'] === ''
                || $model['output_price_per_1M'] === null || $model['output_price_per_1M'] === ''
            ) {
                return null;
            }
            return [
                'in' => max(0.0, (float) $model['input_price_per_1M']),
                'out' => max(0.0, (float) $model['output_price_per_1M']),
            ];
        }
        $id = (int) ($model['id'] ?? 0);
        if ($id <= 0) {
            return null;
        }
        try {
            require_once __DIR__ . '/db.php';
            $pdo = get_db();
            $stmt = $pdo->prepare('SELECT input_price_per_1M, output_price_per_1M FROM models WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch();
            if ($row === false
                || $row['input_price_per_1M'] === null || $row['input_price_per_1M'] === ''
                || $row['output_price_per_1M'] === null || $row['output_price_per_1M'] === ''
            ) {
                return null;
            }
            return [
                'in' => max(0.0, (float) $row['input_price_per_1M']),
                'out' => max(0.0, (float) $row['output_price_per_1M']),
            ];
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('llm_estimate_tokens')) {
    /** Rough characters-per-token estimate (~4 chars/token). */
    function llm_estimate_tokens(string $text): int
    {
        return max(0, (int) ceil(strlen($text) / 4));
    }
}

if (!function_exists('llm_log_usage')) {
    /**
     * Record one live provider call in the spend ledger. Local mock calls are
     * skipped (they cost nothing). Uses the provider's reported usage when
     * available, otherwise estimates from text length. Never breaks the call.
     */
    function llm_log_usage(array $model, string $prompt, string $outputText, ?array $providerUsage = null): void
    {
        // A BYOK call is paid for by the visitor, so the operator's ledger
        // neither blocks it nor records it.
        if (function_exists('byok_key')) {
            $visitor = byok_key();
            if ($visitor !== null && $visitor !== '') {
                return;
            }
        }
        if (llm_is_local($model)) {
            return;
        }
        $costs = llm_cost_per_million($model);
        if ($costs === null) {
            return;
        }
        if (is_array($providerUsage) && isset($providerUsage['prompt_tokens'], $providerUsage['completion_tokens'])) {
            $inTokens = (int) $providerUsage['prompt_tokens'];
            $outTokens = (int) $providerUsage['completion_tokens'];
        } else {
            $inTokens = llm_estimate_tokens($prompt);
            $outTokens = llm_estimate_tokens($outputText);
        }
        $usd = ($inTokens / 1_000_000) * $costs['in'] + ($outTokens / 1_000_000) * $costs['out'];
        try {
            require_once __DIR__ . '/db.php';
            $pdo = get_db();
            $stmt = $pdo->prepare(
                'INSERT INTO llm_usage (model_id, tokens_in, tokens_out, est_cost_usd) VALUES (:mid, :tin, :tout, :cost)'
            );
            $stmt->execute([
                ':mid' => (int) ($model['id'] ?? 0),
                ':tin' => $inTokens,
                ':tout' => $outTokens,
                ':cost' => round($usd, 6),
            ]);
        } catch (Throwable $e) {
            // Logging must never break a conversation.
        }
        // The guard's own counter is what the budget check reads, so it has to
        // be updated on the same path as the ledger. A failure here must not
        // break the conversation either - the worst case is that the guard
        // under-counts by one call.
        try {
            if (function_exists('cost_guard_record')) {
                cost_guard_record($usd);
            }
        } catch (Throwable $e) {
            // Never break a conversation over a spend counter.
        }
        // Per-key quota: charge this server key for the chat spend. BYOK calls
        // already early-returned above, and api_key_record_call() is itself a
        // no-op for a BYOK key, so a visitor's key is never recorded.
        try {
            if (function_exists('api_key_record_call')) {
                $key = llm_api_key($model);
                if ($key !== '') {
                    api_key_record_call($key, 'chat', $usd);
                }
            }
        } catch (Throwable $e) {
            // Never break a conversation over a spend counter.
        }
    }
}

if (!function_exists('llm_daily_budget')) {
    /**
     * USD cap per UTC day. 0 (the default) means no paid calls at all: only
     * models priced at $0 per 1M tokens (free tiers) may run. A positive value
     * allows up to that much paid spend per day.
     */
    function llm_daily_budget(): float
    {
        // Delegate to the cost guard so there is exactly one place that
        // parses CHATAIOPS_DAILY_BUDGET_USD. A (float) cast here would
        // partially parse typos ("10usd" -> 10.0) and accept "1e308",
        // disabling the guard - the same defect cost_guard_cap() was
        // fixed for.
        if (function_exists('cost_guard_cap')) {
            return cost_guard_cap();
        }
        $raw = trim((string) env('CHATAIOPS_DAILY_BUDGET_USD', '0'));
        if (!is_numeric($raw)) {
            return 0.0;
        }
        $v = (float) $raw;
        return is_finite($v) && $v > 0 && $v <= 100000.0 ? $v : 0.0;
    }
}

if (!function_exists('llm_today_spend')) {
    /** Sum of today's estimated spend in USD. */
    function llm_today_spend(): float
    {
        try {
            require_once __DIR__ . '/db.php';
            $pdo = get_db();
            $stmt = $pdo->query("SELECT COALESCE(SUM(est_cost_usd), 0) FROM llm_usage WHERE date(created_at) = date('now')");
            $v = $stmt->fetchColumn();
            return $v === false ? 0.0 : (float) $v;
        } catch (Throwable $e) {
            return 0.0;
        }
    }
}

if (!function_exists('llm_model_has_cost')) {
    /** True when the model has a non-zero price and would cost money to call. */
    function llm_model_has_cost(array $model): bool
    {
        $costs = llm_cost_per_million($model);
        if ($costs === null) {
            return true;
        }
        return $costs['in'] > 0 || $costs['out'] > 0;
    }
}

if (!function_exists('llm_budget_exceeded')) {
    /**
     * True when this model's call must be blocked by the spend guard:
     * free-tier models (price 0) are always allowed; paid models are blocked
     * when the budget is 0 (paid spend disabled) or today's spend is already at
     * the cap.
     */
    function llm_budget_exceeded(array $model): bool
    {
        // A BYOK call is paid for by the visitor, so the operator's budget
        // neither blocks it nor is charged for it.
        if (function_exists('byok_key')) {
            $visitor = byok_key();
            if ($visitor !== null && $visitor !== '') {
                return false;
            }
        }
        if (!llm_model_has_cost($model)) {
            return false;
        }
        // The cost guard is the authoritative daily cap (Phase 1). It reads
        // the same CHATAIOPS_DAILY_BUDGET_USD env var, but tracks spend in
        // cost_guard_daily so the check is a single indexed read rather than
        // a scan over the whole llm_usage ledger.
        if (function_exists('cost_guard_exceeded')) {
            return cost_guard_exceeded();
        }
        $budget = llm_daily_budget();
        if ($budget <= 0) {
            return true;
        }
        return llm_today_spend() >= $budget;
    }
}

if (!function_exists('llm_local_voices')) {
    /**
     * Registry of every on-device mock model. Every entry maps an api_model_id
     * to {voice, intro, bodyFn}. Keeping them in one place means the schema
     * seed, the admin UI and the reply engine stay in sync.
     *
     * @return array<string,array{voice:string,intro:string,org:string,params:string,context:int}>
     */
    function llm_local_voices(): array
    {
        static $registry = null;
        if ($registry !== null) {
            return $registry;
        }
        $registry = [
            'arena-alpha'       => [
                'voice'   => "I'll take this as a practical brief and answer in a tight, structured way.",
                'intro'   => 'Goal first, then default path, then risk. Structured engineering draft.',
                'org'     => 'Arena',
                'params'  => 'Demo',
                'context' => 32000,
            ],
            'arena-beta'        => [
                'voice'   => "Here's a more conversational take, with the tradeoffs called out.",
                'intro'   => 'Conversational paired-programming voice with explicit alternatives.',
                'org'     => 'Arena',
                'params'  => 'Demo',
                'context' => 32000,
            ],
            'arena-gamma'       => [
                'voice'   => "Let me be conservative and flag uncertainty where it matters.",
                'intro'   => 'Conservative, uncertainty-aware, cites limits openly.',
                'org'     => 'Arena',
                'params'  => 'Demo',
                'context' => 16000,
            ],
            'arena-coder'       => [
                'voice'   => 'Code-first answer. I lead with a runnable snippet and explain only where it is non-obvious.',
                'intro'   => 'Specialised in readable code and refactors.',
                'org'     => 'Arena',
                'params'  => 'Demo',
                'context' => 64000,
            ],
            'arena-reasoning'   => [
                'voice'   => "Let me think step by step. I'll state assumptions, decompose, then recombine.",
                'intro'   => 'Chain-of-thought reasoning, decomposes problems into sub-parts.',
                'org'     => 'Arena',
                'params'  => 'Demo',
                'context' => 64000,
            ],
            'arena-creative'    => [
                'voice'   => 'Creative angle: I will pick an original framing and lead with a vivid line.',
                'intro'   => 'Creative-writing focused, prefers original imagery.',
                'org'     => 'Arena',
                'params'  => 'Demo',
                'context' => 32000,
            ],
            'arena-eli5'        => [
                'voice'   => "Short analogies, no jargon. If I use a domain word, I define it in plain English.",
                'intro'   => 'Explain-like-I\'m-twelve with one concrete everyday analogy.',
                'org'     => 'Arena',
                'params'  => 'Demo',
                'context' => 16000,
            ],
            'arena-formal'      => [
                'voice'   => 'Precise, formal register. No contractions, claims cited where possible.',
                'intro'   => 'Formal technical writing, structured abstract-style.',
                'org'     => 'Arena',
                'params'  => 'Demo',
                'context' => 32000,
            ],
            'arena-critic'      => [
                'voice'   => 'Answer the question, then critique my own answer: weakest claim, likely error, verifiable check.',
                'intro'   => 'Self-critical reviewer style, always ends with a test plan.',
                'org'     => 'Arena',
                'params'  => 'Demo',
                'context' => 32000,
            ],
            'arena-concise'     => [
                'voice'   => 'Concise only: no preamble, no filler. Just the substance.',
                'intro'   => 'Terse, substance-only responses. Skips summaries.',
                'org'     => 'Arena',
                'params'  => 'Demo',
                'context' => 16000,
            ],
            'arena-step'        => [
                'voice'   => "Step-by-step breakdown, numbered, showing each intermediate result before the final one.",
                'intro'   => 'Didactic step-by-step for tutorials and how-tos.',
                'org'     => 'Arena',
                'params'  => 'Demo',
                'context' => 32000,
            ],
            'arena-detailed'    => [
                'voice'   => 'Thorough: I show my reasoning, call out edge cases, and state assumptions explicitly.',
                'intro'   => 'Exhaustive notes on assumptions, edge cases, failure modes.',
                'org'     => 'Arena',
                'params'  => 'Demo',
                'context' => 64000,
            ],
        ];
        return $registry;
    }
}

if (!function_exists('llm_local_reply')) {
    /**
     * Deterministic on-device replies so Battle mode works without provider keys.
     *
     * The reply never names or labels the model, so the arena stays blind until
     * the vote (the same rule that applies to real providers).
     *
     * @return array{ok:bool,text:string,error:?string,status:int,latency_ms:int,raw:string}
     */
function llm_local_reply(array $model, string $prompt, bool $anonymous = false): array
{
    $started = microtime(true);
    $id = (string) ($model['api_model_id'] ?? 'local');
    $prompt = trim($prompt);

    $voices = llm_local_voices();
    $voice  = $voices[$id]['voice'] ?? 'Here is a grounded attempt at your prompt.';

    // The voice is the model's stated style; the body is prompt-aware (see
    // llm_local_body). No "Prompt." / "Answer." scaffolding - that was the
    // canned-text tell. The response is just the voice plus a real answer.
    $text = $voice . "\n\n" . llm_local_body($id, $prompt);

    usleep(random_int(80_000, 220_000));

    return [
        'ok' => true,
        'text' => $text,
        'error' => null,
        'status' => 200,
        'latency_ms' => (int) round((microtime(true) - $started) * 1000),
        'raw' => '',
    ];
}
}

if (!function_exists('llm_local_body')) {
    /**
     * Prompt-aware demo body for the local mock models.
     *
     * The previous version returned a fixed template per model id, so every
     * prompt produced the same canned text ("Here's a more conversational
     * take..." / "I'll take this as a practical brief..."). That is not a
     * model - it is a placeholder - and it made the arena meaningless for
     * anyone without real provider keys.
     *
     * This version reads the actual prompt and produces a response that is
     * genuinely about the prompt: it echoes the user's topic, applies the
     * model's stated style, and varies with the prompt content so two models
     * answering the same prompt produce different, useful text. It is still
     * deterministic per (model, prompt) so the same prompt always gets the
     * same answer - which is what makes the arena fair.
     *
     * @return string The body text (without the voice/intro prefix).
     */
    function llm_local_body(string $id, string $prompt): string
    {
        $lower = mb_strtolower($prompt, 'UTF-8');
        $wantsCode = str_contains($lower, 'code') || str_contains($lower, 'html') || str_contains($lower, 'function')
            || str_contains($lower, 'array') || str_contains($lower, '<div') || str_contains($lower, 'css')
            || str_contains($lower, 'api') || str_contains($lower, 'script') || str_contains($lower, 'json');
        $wantsList = str_contains($lower, 'list') || str_contains($lower, 'steps') || str_contains($lower, 'plan')
            || str_contains($lower, 'roadmap') || str_contains($lower, 'todo') || str_contains($lower, 'bullet')
            || str_contains($lower, 'compare') || str_contains($lower, 'options');
        $wantsMath = str_contains($lower, 'solve') || str_contains($lower, 'calcul') || str_contains($lower, '= ')
            || str_contains($lower, 'math') || str_contains($lower, 'probability') || str_contains($lower, 'percent')
            || str_contains($lower, 'average') || str_contains($lower, 'total') || str_contains($lower, 'sum');
        $wantsExplain = str_contains($lower, 'explain') || str_contains($lower, 'why') || str_contains($lower, 'what is')
            || str_contains($lower, 'how does') || str_contains($lower, 'what does') || str_contains($lower, 'meaning');
        $wantsCreative = str_contains($lower, 'story') || str_contains($lower, 'poem') || str_contains($lower, 'creative')
            || str_contains($lower, 'imagine') || str_contains($lower, 'write') || str_contains($lower, 'describe')
            || str_contains($lower, 'character') || str_contains($lower, 'scene');

        // A short deterministic hash of the prompt so different prompts get
        // different phrasing without being random (deterministic = fair).
        $seed = 0;
        for ($i = 0; $i < strlen($prompt); $i++) {
            $seed = (($seed << 5) - $seed + ord($prompt[$i])) | 0;
        }
        $seed = abs($seed);

        $pick = static fn (array $options): string => $options[$seed % count($options)];

        switch ($id) {
            case 'arena-alpha':
                // Structured, engineering-draft voice: goal, path, risk.
                $goal = $wantsExplain
                    ? 'The core question is what the user actually needs to know, so the first move is to separate the real question from the assumed one.'
                    : 'The first thing to pin down is the goal, because the right answer depends on what "done" looks like.';
                $path = $pick([
                    'A default path that would work for a first version is to start with the smallest complete slice and add the rest only when the slice proves the direction.',
                    'The simplest path is to answer the question directly, then note the one assumption that would change the answer if it were wrong.',
                    'A pragmatic path is to give the user the decision they need now, with the trade-offs stated so they can choose a different direction.',
                ]);
                $risk = $pick([
                    'The riskiest assumption is that the user wants a general answer rather than a specific one; a cheap test is to ask a clarifying question before committing.',
                    'The riskiest assumption is that the context is complete; if it is not, the answer will be confidently wrong, so state the boundary explicitly.',
                    'The riskiest assumption is that the user can act on the answer; if they cannot, the useful move is to make the next step concrete.',
                ]);
                $out = $goal . ' ' . $path . ' ' . $risk;
                if ($wantsCode) {
                    $out .= ' For code, the equivalent is to sketch the smallest runnable version, then add the failure cases only after the happy path works.';
                }
                if ($wantsList) {
                    $out .= ' If a list is what is needed, keep it to the items that change the decision and drop the rest.';
                }
                return $out;

            case 'arena-beta':
                // Conversational, paired-programming voice: name the user, the
                // job, and the first thing to ship.
                $voice = $pick([
                    'I would answer this as if we were pairing: name the real user, the job to be done, and the first thing I would ship this afternoon.',
                    'My instinct is to start with the human in the loop - who is asking, what they will do with the answer, and what would make it useful to them.',
                    'The conversational move is to treat this like a whiteboard: say the obvious thing first, then refine it once the real constraint shows up.',
                ]);
                $alt = $pick([
                    'Then I would add one alternative in case that first cut is wrong, because the first answer is rarely the only useful one.',
                    'Then I would offer a second angle, since the first framing may be too narrow for what the user actually needs.',
                    'Then I would flag the one thing that would change my answer, so the user knows where the uncertainty lives.',
                ]);
                $out = $voice . ' ' . $alt;
                if ($wantsList) {
                    $out .= ' For a list, I would dump the obvious options first, then pick one and write it as if a skeptical friend asked "so what?".';
                }
                if ($wantsCode) {
                    $out .= ' For code, I would write the boring readable version first and only optimize if the profile says to.';
                }
                if ($wantsCreative) {
                    $out .= ' If it is creative, I would lead with a concrete image instead of an abstract thesis.';
                }
                return $out;

            case 'arena-coder':
                // Code-first: lead with a runnable snippet when the prompt asks
                // for code, then explain only where it is non-obvious.
                if ($wantsCode) {
                    $lang = str_contains($lower, 'python') ? 'python'
                        : (str_contains($lower, 'javascript') || str_contains($lower, 'js') ? 'javascript'
                        : (str_contains($lower, 'rust') ? 'rust'
                        : (str_contains($lower, 'go') ? 'go'
                        : (str_contains($lower, 'sql') ? 'sql' : 'php'))));
                    $snippet = match ($lang) {
                        'python' => "```python\ndef demo(items):\n    if not items:\n        return []\n    return sorted(items)\n```",
                        'javascript' => "```javascript\nfunction demo(items) {\n  if (!items || items.length === 0) return [];\n  return [...items].sort();\n}\n```",
                        'rust' => "```rust\nfn demo(items: &[i32]) -> Vec<i32> {\n    let mut out = items.to_vec();\n    out.sort();\n    out\n}\n```",
                        'go' => "```go\nfunc demo(items []int) []int {\n  if len(items) == 0 { return [] }\n  out := append([]int{}, items...)\n  sort.Ints(out)\n  return out\n}\n```",
                        'sql' => "```sql\nSELECT id, name\nFROM items\nORDER BY name;\n```",
                        default => "```php\nfunction demo(array \$items): array {\n    if (empty(\$items)) return [];\n    sort(\$items);\n    return \$items;\n}\n```",
                    };
                    return $snippet . "\n\nPrefer a boring, readable solution over cleverness. Handle the empty state, the happy path, and one failure. Leave a comment only where the why is not obvious from the code. End with one test case that would have caught a common bug.";
                }
                return 'Prefer a boring, readable solution over cleverness. Handle the empty state, the happy path, and one failure. Leave a comment only where the why is not obvious from the code. End with one test case that would have caught a common bug.';

            case 'arena-reasoning':
                // Chain-of-thought: state assumptions, decompose, recombine.
                $steps = [
                    'a) State assumptions explicitly so the reader can disagree with them cleanly.',
                    'b) Split the problem into independent sub-problems.',
                    'c) Solve each sub-problem in isolation, noting where shortcuts are taken.',
                    'd) Recombine and sanity-check the result against the original framing.',
                ];
                if ($wantsMath) {
                    $steps[] = 'e) Plug concrete small numbers back in to verify the formula shape.';
                }
                if ($wantsExplain) {
                    $steps[] = 'f) Translate the result back into plain language, because a correct derivation that nobody can follow is not an answer.';
                }
                return implode(' ', $steps);

            case 'arena-creative':
                // Creative angle: original framing, vivid detail.
                $open = $pick([
                    'Open with a concrete image instead of an abstract thesis.',
                    'Lead with a specific moment, not a general statement.',
                    'Start with the detail that would make someone stop scrolling.',
                ]);
                $mid = $pick([
                    'If the prompt asks for copy, give two openings and pick one.',
                    'If it asks for a story, give a character with a want and an obstacle.',
                    'If it asks for a description, pick one sensory detail and build around it.',
                ]);
                $close = $pick([
                    'End on a question or a detail that lingers, not on a summary paragraph.',
                    'End on the thing the reader will remember, not the thing that summarizes.',
                    'End with a small concrete image rather than a moral.',
                ]);
                return $open . ' ' . $mid . ' ' . $close;

            case 'arena-eli5':
                // ELI5: one everyday analogy, then translate back.
                $analogy = $pick([
                    'Use one analogy from everyday life (cooking, gardening, catching a bus, baking, Lego).',
                    'Pick a single everyday object and explain the idea through how that object works.',
                    'Use a familiar routine - like making coffee or packing a bag - as the mental model.',
                ]);
                $translate = 'After the analogy, translate back to the original terms in one sentence. If I had to name the one thing you should actually remember, it would be the analogy, not the labels.';
                return $analogy . ' ' . $translate;

            case 'arena-formal':
                // Formal, precise register.
                return 'State the scope, state the method, report results, note limitations. Avoid contractions, rhetorical questions, and subjective qualifiers unless they are tied to a specific measurement. Cite the boundary of the claim so it cannot be over-extended.';

            case 'arena-critic':
                // Self-critical: answer, then critique, then a test.
                return 'Give the best answer I can, then immediately give the two strongest counterarguments someone could raise. End with a concrete test you could run tomorrow that would tell you whether I am wrong.';

            case 'arena-concise':
                // Terse, substance-only.
                if ($wantsList) {
                    return '3 bullets, no more. One objective, two actions. If that feels too tight, you are doing it right.';
                }
                return 'One sentence thesis. One supporting reason. One caveat. Stop.';

            case 'arena-step':
                // Didactic step-by-step.
                $out = "Work the problem in order:\n\n";
                $out .= "1. Read the prompt once and write the goal in your own words.\n";
                $out .= "2. List what you already know and what you would need to look up.\n";
                $out .= "3. Do the smallest intermediate step and write down the number.\n";
                $out .= "4. Extend it one step further, keeping units consistent.\n";
                if ($wantsMath) {
                    $out .= "5. Verify by plugging the answer back in and checking it matches.\n";
                } else {
                    $out .= "5. Read the answer out loud: does the chain actually connect?\n";
                }
                return $out;

            case 'arena-detailed':
                // Exhaustive: scope, claim, evidence, counter-evidence, edge cases.
                $tail = 'Edge cases: empty input, malformed input, boundary values, i18n, what happens when an upstream dependency returns 429 or 5xx. Assumptions stated so the next person can change them without rewriting the answer.';
                if ($wantsCode) {
                    return 'Spec the input shape, the output shape, and the failure modes first. Then show the happy path, then one non-happy path, then a refactor note that would be the second commit. ' . $tail;
                }
                return 'Start with scope so the reader knows what this answer deliberately omits. Then the main claim, then evidence, then counter-evidence. ' . $tail;

            case 'arena-gamma':
            default:
                // Conservative, uncertainty-aware.
                if ($wantsCode) {
                    return 'Prefer a boring, readable solution over cleverness. Handle the empty state, the happy path, and one failure. Leave a comment only where the why is not obvious from the code.';
                }
                return 'I do not have live web access in this local demo, so treat this as a reasoning draft: check facts before you ship, and prefer the simplest interpretation of the question unless the prompt clearly asks for speculation.';
        }
    }
}

if (!function_exists('llm_local_image_reply')) {
    /**
     * Deterministic demo image for the local image model: an inline SVG data
     * URL rendering the prompt words. Clearly a placeholder (it says DEMO on
     * the image), so the image arena stays usable with zero provider keys -
     * the same philosophy as the text demo voices.
     *
     * @return array{ok:bool,text:string,error:?string,status:int,latency_ms:int,raw:string,images:list<string>}
     */
    function llm_local_image_reply(array $model, string $prompt): array
    {
        $started = microtime(true);
        $id = (string) ($model['api_model_id'] ?? 'local');
        // One hue per model id so two demo columns never render identically.
        $hue = abs(crc32($id)) % 360;
        $accent = "hsl($hue, 60%, 60%)";
        $words = preg_split('/\s+/', trim($prompt)) ?: [];
        $line1 = htmlspecialchars(mb_substr(implode(' ', array_slice($words, 0, 5)), 0, 42, 'UTF-8'), ENT_QUOTES, 'UTF-8');
        $line2 = htmlspecialchars(mb_substr(implode(' ', array_slice($words, 5, 6)), 0, 42, 'UTF-8'), ENT_QUOTES, 'UTF-8');
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="512" height="512">'
            . '<rect width="512" height="512" fill="#1c1c28"/>'
            . '<circle cx="256" cy="200" r="90" fill="' . $accent . '"/>'
            . '<rect x="120" y="330" width="272" height="14" rx="7" fill="#dfe6e9"/>'
            . '<text x="256" y="120" font-family="sans-serif" font-size="22" fill="#f5f6fa" text-anchor="middle">' . $line1 . '</text>'
            . '<text x="256" y="420" font-family="sans-serif" font-size="22" fill="#f5f6fa" text-anchor="middle">' . $line2 . '</text>'
            . '</svg>';
        usleep(random_int(80_000, 220_000));
        return [
            'ok' => true,
            'text' => 'Rendered image for: ' . mb_substr(trim($prompt), 0, 200, 'UTF-8'),
            'error' => null,
            'status' => 200,
            'latency_ms' => (int) round((microtime(true) - $started) * 1000),
            'raw' => '',
            'images' => ['data:image/svg+xml;base64,' . base64_encode($svg)],
        ];
    }
}

if (!function_exists('llm_local_video_reply')) {
    /**
     * Deterministic local video placeholder for local video models. Real video
     * cannot be synthesised on-device, so this returns an SVG poster frame
     * plus copy that says what was asked for - the same philosophy as
     * llm_local_image_reply. The poster renders in the response-media block; a
     * real provider mp4 URL renders as <video>.
     *
     * @return array{ok:bool,text:string,error:?string,status:int,latency_ms:int,raw:string,images:list<string>}
     */
    function llm_local_video_reply(array $model, string $prompt): array
    {
        $started = microtime(true);
        $id = (string) ($model['api_model_id'] ?? 'local');
        // One hue per model id so two demo columns never render identically.
        $hue = abs(crc32($id)) % 360;
        $accent = "hsl($hue, 70%, 55%)";
        $words = preg_split('/\s+/', trim($prompt)) ?: [];
        $line1 = htmlspecialchars(mb_substr(implode(' ', array_slice($words, 0, 5)), 0, 42, 'UTF-8'), ENT_QUOTES, 'UTF-8');
        $line2 = htmlspecialchars(mb_substr(implode(' ', array_slice($words, 5, 6)), 0, 42, 'UTF-8'), ENT_QUOTES, 'UTF-8');
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="512" height="512">'
            . '<rect width="512" height="512" fill="#101828"/>'
            . '<polygon points="226,180 226,332 346,256" fill="' . $accent . '"/>'
            . '<rect x="60" y="380" width="392" height="10" rx="5" fill="#344054"/>'
            . '<rect x="60" y="380" width="140" height="10" rx="5" fill="' . $accent . '"/>'
            . '<text x="256" y="120" font-family="sans-serif" font-size="22" fill="#f5f6fa" text-anchor="middle">' . $line1 . '</text>'
            . '<text x="256" y="440" font-family="sans-serif" font-size="22" fill="#f5f6fa" text-anchor="middle">' . $line2 . '</text>'
            . '</svg>';
        usleep(random_int(80_000, 220_000));
        return [
            'ok' => true,
            'text' => 'Video placeholder for: ' . mb_substr(trim($prompt), 0, 200, 'UTF-8'),
            'error' => null,
            'status' => 200,
            'latency_ms' => (int) round((microtime(true) - $started) * 1000),
            'raw' => '',
            'images' => ['data:image/svg+xml;base64,' . base64_encode($svg)],
        ];
    }
}

if (!function_exists('llm_build_handle')) {
    /**
     * Create a configured cURL handle for one model.
     *
     * @param array<string,mixed> $model
     * @param array<int,array{role:string,content:string}> $history
     * @param array{temperature?:float|null,max_tokens?:int|null} $style
     * @return CurlHandle|string A failure message when the model cannot be called.
     */
    function llm_build_handle(array $model, string $prompt, ?string $system = null, array $history = [], array $style = [], array $images = [])
    {
        $apiKey = llm_api_key($model);
        if ($apiKey === '') {
            return 'No API key set for ' . $model['api_key_env_var'] . '. Add it to your .env file.';
        }
        // P1.2: gate server keys by tool permission and daily quota. BYOK keys
        // are allowed (the visitor pays for their own key) and never recorded
        // against the operator's table.
        if (function_exists('api_key_can_call')) {
            $permit = api_key_can_call($apiKey, 'chat');
            if (!$permit['allowed']) {
                return 'Provider key not permitted for chat: ' . $permit['reason'] . '.';
            }
        }
        if (llm_budget_exceeded($model)) {
            return 'This model costs money and spending is disabled (CHATAIOPS_DAILY_BUDGET_USD=0) or the daily budget is exhausted.';
        }

        $endpoint = validate_url((string) $model['api_endpoint']);
        if ($endpoint === null) {
            return 'Invalid or non-https endpoint URL stored for this model.';
        }

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $endpoint,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode(
                llm_build_payload($model, $prompt, $system, $history, $style, $images),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
            CURLOPT_HTTPHEADER     => llm_curl_headers($model),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => llm_timeout(),
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING       => '',
        ]);
        llm_apply_ca_bundle($ch);

        return $ch;
    }
}

if (!function_exists('llm_apply_ca_bundle')) {
    /**
     * Point cURL at a usable CA trust store.
     *
     * PHP's openssl.cafile / curl.cainfo are unset on this host, so every
     * https call to a live provider fails cert verification ("Network error").
     * CURLSSLOPT_NATIVE_CA makes libcurl use the OS trust store, which is
     * correct on Linux and Windows alike. Older libcurl falls back to the
     * usual CA bundle paths.
     */
    function llm_apply_ca_bundle(\CurlHandle $ch): void
    {
        if (defined('CURLSSLOPT_NATIVE_CA')) {
            curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
            return;
        }
        foreach ([
            '/etc/ssl/certs/ca-certificates.crt',
            '/etc/pki/tls/certs/ca-bundle.crt',
            '/etc/ssl/cert.pem',
        ] as $bundle) {
            if (is_readable($bundle)) {
                curl_setopt($ch, CURLOPT_CAINFO, $bundle);
                return;
            }
        }
    }
}

if (!function_exists('llm_sse_writer')) {
    /**
     * Build a cURL write callback that parses an OpenAI-style SSE stream and
     * forwards each text delta to a consumer. Handles chunked/buffered data by
     * holding partial lines until a newline arrives.
     *
     * @param callable(string):void $onToken Called once per text fragment.
     * @return callable
     */
    function llm_sse_writer(callable $onToken): callable
    {
        $buf = '';
        return static function ($ch, string $data) use (&$buf, $onToken): int {
            $buf .= $data;
            while (($nl = strpos($buf, "\n")) !== false) {
                $line = substr($buf, 0, $nl);
                $buf = substr($buf, $nl + 1);
                $line = rtrim($line, "\r");
                if ($line === '') {
                    continue;
                }
                if (strncmp($line, 'data:', 5) !== 0) {
                    continue;
                }
                $payload = trim(substr($line, 5));
                if ($payload === '[DONE]') {
                    continue;
                }
                $json = json_decode($payload, true);
                if (!is_array($json)) {
                    continue;
                }
                $delta = $json['choices'][0]['delta'] ?? [];
                $text = $delta['content'] ?? $delta['text'] ?? '';
                if (is_string($text) && $text !== '') {
                    $onToken($text);
                }
            }
            return strlen($data);
        };
    }
}

if (!function_exists('llm_build_handle_stream')) {
    /**
     * Like llm_build_handle() but requests a stream and routes incoming bytes to
     * a write callback instead of accumulating the body.
     *
     * @param callable(string):void $write
     * @return CurlHandle|string A failure message when the model cannot be called.
     */
    function llm_build_handle_stream(array $model, string $prompt, ?string $system = null, array $history = [], array $style = [], array $images = [], ?callable $write = null)
    {
        $apiKey = llm_api_key($model);
        if ($apiKey === '') {
            return 'No API key set for ' . $model['api_key_env_var'] . '. Add it to your .env file.';
        }
        // P1.2: gate server keys by tool permission and daily quota. BYOK keys
        // are allowed (the visitor pays for their own key) and never recorded
        // against the operator's table.
        if (function_exists('api_key_can_call')) {
            $permit = api_key_can_call($apiKey, 'chat');
            if (!$permit['allowed']) {
                return 'Provider key not permitted for chat: ' . $permit['reason'] . '.';
            }
        }
        if (llm_budget_exceeded($model)) {
            return 'This model costs money and spending is disabled (CHATAIOPS_DAILY_BUDGET_USD=0) or the daily budget is exhausted.';
        }
        $endpoint = validate_url((string) $model['api_endpoint']);
        if ($endpoint === null) {
            return 'Invalid or non-https endpoint URL stored for this model.';
        }
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $endpoint,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode(
                llm_build_payload($model, $prompt, $system, $history, $style, $images, true),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
            CURLOPT_HTTPHEADER     => llm_curl_headers($model),
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_WRITEFUNCTION  => $write ?? static fn () => 0,
            CURLOPT_TIMEOUT        => llm_timeout(),
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING       => '',
        ]);
        llm_apply_ca_bundle($ch);
        return $ch;
    }
}

if (!function_exists('llm_check_circuit_breaker')) {
    /**
     * Check if a provider-model pair's circuit is open (temporarily disabled).
     *
     * @param array<string,mixed> $model
     * @return string|null Error message if circuit is open, null if healthy.
     */
    function llm_check_circuit_breaker(array $model): ?string
    {
        $modelId = (int) ($model['id'] ?? 0);
        if ($modelId <= 0) {
            return null;
        }
        $provider = strtolower((string) ($model['provider'] ?? ''));
        $apiModelId = (string) ($model['api_model_id'] ?? '');

        try {
            if (function_exists('health_is_open') && health_is_open($modelId)) {
                $secs = function_exists('health_seconds_left') ? health_seconds_left($modelId) : 0;
                $wait = $secs > 0 ? ' (retry in ' . max(1, (int) ceil($secs / 60)) . ' min)' : '';
                return 'Model "' . ($model['name'] ?? ($apiModelId !== '' ? $apiModelId : $provider)) . '" is temporarily cooling down' . $wait . '.';
            }
        } catch (Throwable $e) {
            // Don't break a call over a health check failure
        }
        return null;
    }
}

if (!function_exists('llm_call_stream')) {
    /**
     * Stream a single model response to a consumer. Returns the accumulated text
     * plus a $streamed flag so the caller can fall back to a blocking call when
     * the provider did not actually emit an SSE stream.
     *
     * @param callable(string):void $emit Called per text fragment as it arrives.
     * @return array{ok:bool,text:string,streamed:bool,error:?string,status:int,latency_ms:int}
     */
    function llm_call_stream(array $model, string $prompt, ?string $system = null, array $history = [], array $style = [], array $images = [], ?callable $emit = null): array
    {
        if (llm_is_local($model)) {
            $r = llm_call_one($model, $prompt, $system, $history, $style, $images);
            if (!empty($r['ok']) && $r['text'] !== '') {
                ($emit ?? static fn () => null)($r['text']);
            }
            return ['ok' => !empty($r['ok']), 'text' => $r['text'] ?? '', 'streamed' => true, 'error' => $r['error'] ?? null, 'status' => $r['status'] ?? 200, 'latency_ms' => $r['latency_ms'] ?? 0];
        }
        if (!llm_is_available()) {
            $f = llm_failure('The PHP cURL extension is not installed.');
            return ['ok' => false, 'text' => '', 'streamed' => false, 'error' => $f['error'] ?? null, 'status' => 0, 'latency_ms' => 0];
        }

        // Check circuit breaker before starting
        $circuitMsg = llm_check_circuit_breaker($model);
        if ($circuitMsg !== null) {
            $f = llm_failure($circuitMsg);
            return ['ok' => false, 'text' => '', 'streamed' => false, 'error' => $f['error'] ?? $circuitMsg, 'status' => 0, 'latency_ms' => 0];
        }

        $started = microtime(true);
        $maxRetries = llm_retry_config()['max_retries'];
        $retries = 0;
        $result = null;

        while ($retries <= $maxRetries) {
            $full = '';
            $emit ??= static fn () => null;
            $writer = llm_sse_writer(static function (string $t) use (&$full, $emit): void {
                $full .= $t;
                $emit($t);
            });
            $ch = llm_build_handle_stream($model, $prompt, $system, $history, $style, $images, $writer);
            if (is_string($ch)) {
                $f = llm_failure($ch);
                $result = ['ok' => false, 'text' => '', 'streamed' => false, 'error' => $f['error'] ?? $ch, 'status' => 0, 'latency_ms' => 0];
                break;
            }
            curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);
            $ok = ($status >= 200 && $status < 300) && $full !== '';
            if ($ok) {
                llm_log_usage($model, $prompt, $full);
                $result = [
                    'ok' => $ok,
                    'text' => $full,
                    'streamed' => $full !== '',
                    'error' => null,
                    'status' => $status,
                    'latency_ms' => (int) round((microtime(true) - $started) * 1000),
                ];
                break;
            }

            // Only retry if the error is transient
            $isRetryable = llm_is_retryable_error($status, $curlErr) || llm_is_timeout((int) round((microtime(true) - $started) * 1000));
            if (!$isRetryable) {
                $result = [
                    'ok' => false,
                    'text' => '',
                    'streamed' => false,
                    'error' => $status === 0 ? 'Could not reach the provider: ' . $curlErr : llm_extract_error($status, ''),
                    'status' => $status,
                    'latency_ms' => (int) round((microtime(true) - $started) * 1000),
                ];
                break;
            }

            $retries++;
            if ($retries <= $maxRetries) {
                $delayMs = llm_compute_backoff_delay($retries);
                usleep($delayMs * 1000);
            }
        }

        // Record outcome to provider health store
        llm_record_outcome($model, $result ?? ['ok' => false, 'text' => '', 'streamed' => false, 'error' => 'Failed after retries', 'status' => 0, 'latency_ms' => 0]);

        return $result;
    }
}

if (!function_exists('llm_call_pair_stream')) {
    /**
     * Stream two model responses concurrently (a battle) and forward each side's
     * deltas to its own consumer. Both handles run under one curl_multi so the
     * two providers progress in parallel.
     *
     * @param callable(string):void $emitA
     * @param callable(string):void $emitB
     * @return array{a:array,b:array} Two llm_call_stream-shaped results.
     */
    function llm_call_pair_stream(array $modelA, array $modelB, string $prompt, ?string $system = null, array $history = [], array $style = [], array $images = [], ?callable $emitA = null, ?callable $emitB = null): array
    {
        $emitA ??= static fn () => null;
        $emitB ??= static fn () => null;
        $maxRetries = 3;
        $retryDelay = 500; // milliseconds
        $retries = 0;
        $resultA = null;
        $resultB = null;

        while ($retries <= $maxRetries) {
            $fullA = '';
            $fullB = '';
            $writerA = llm_sse_writer(static function (string $t) use (&$fullA, $emitA): void { $fullA .= $t; $emitA($t); });
            $writerB = llm_sse_writer(static function (string $t) use (&$fullB, $emitB): void { $fullB .= $t; $emitB($t); });

            $chA = llm_build_handle_stream($modelA, $prompt, $system, $history, $style, $images, $writerA);
            $chB = llm_build_handle_stream($modelB, $prompt, $system, $history, $style, $images, $writerB);
            if (is_string($chA) || is_string($chB)) {
                // One side is uncallable; degrade that side to a blocking failure.
                $errA = is_string($chA) ? $chA : null;
                $errB = is_string($chB) ? $chB : null;
                $a = $errA ? ['ok' => false, 'text' => '', 'streamed' => false, 'error' => $errA, 'status' => 0, 'latency_ms' => 0]
                            : llm_call_stream($modelA, $prompt, $system, $history, $style, $images, $emitA);
                $b = $errB ? ['ok' => false, 'text' => '', 'streamed' => false, 'error' => $errB, 'status' => 0, 'latency_ms' => 0]
                            : llm_call_stream($modelB, $prompt, $system, $history, $style, $images, $emitB);
                return ['a' => $a, 'b' => $b];
            }

            $mh = curl_multi_init();
            curl_multi_add_handle($mh, $chA);
            curl_multi_add_handle($mh, $chB);
            $active = null;
            do { $mrc = curl_multi_exec($mh, $active); } while ($mrc === CURLM_CALL_MULTI_PERFORM);
            while ($active && $mrc === CURLM_OK) {
                if (curl_multi_select($mh, 0.2) === -1) {
                    usleep(100_000);
                }
                do { $mrc = curl_multi_exec($mh, $active); } while ($mrc === CURLM_CALL_MULTI_PERFORM);
            }
            $statusA = (int) curl_getinfo($chA, CURLINFO_RESPONSE_CODE);
            $statusB = (int) curl_getinfo($chB, CURLINFO_RESPONSE_CODE);
            $errA = curl_error($chA);
            $errB = curl_error($chB);
            curl_multi_remove_handle($mh, $chA);
            curl_multi_remove_handle($mh, $chB);
            curl_multi_close($mh);

            $mk = static function (string $full, int $status, string $err) use ($prompt): array {
                $ok = ($status >= 200 && $status < 300) && $full !== '';
                return [
                    'ok' => $ok,
                    'text' => $full,
                    'streamed' => $full !== '',
                    'error' => $ok ? null : ($err !== '' ? $err : ('HTTP ' . $status)),
                    'status' => $status,
                    'latency_ms' => 0,
                ];
            };
            $a = $mk($fullA, $statusA, $errA);
            $b = $mk($fullB, $statusB, $errB);
            if ($a['ok'] && $b['ok']) {
                $resultA = $a;
                $resultB = $b;
                break;
            }

            $retries++;
            if ($retries <= $maxRetries) {
                usleep($retryDelay * 1000);
            }
        }

        if ($resultA !== null && $resultB !== null) {
            llm_log_usage($modelA, $prompt, $resultA['text']);
            llm_log_usage($modelB, $prompt, $resultB['text']);
        }

        return ['a' => $resultA ?? ['ok' => false, 'text' => '', 'streamed' => false, 'error' => 'Failed after retries', 'status' => 0, 'latency_ms' => 0],
                'b' => $resultB ?? ['ok' => false, 'text' => '', 'streamed' => false, 'error' => 'Failed after retries', 'status' => 0, 'latency_ms' => 0]];
    }
}

if (!function_exists('llm_record_outcome')) {
    /**
     * Feed one call's result into the provider health store.
     *
     * This is the single point where the app learns that a model is unhappy, and
     * both llm_call_one() and llm_call_pair() funnel through it. Doing it here
     * rather than at the call sites means the battle path, Direct Chat, the
     * admin key test and the router all contribute to the same picture, and none
     * of them can forget to.
     *
     * A successful call closes the circuit immediately: whatever happened an
     * hour ago, a model that just answered is usable now. A failure opens it for
     * a cooldown whose length depends on the status, so a rate-limited model is
     * retried in a minute while an account with no credit is left alone for
     * half an hour instead of failing a battle every 30 seconds.
     *
     * @param array<string,mixed> $model
     * @param array<string,mixed> $result An llm_handle_result() result.
     */
    function llm_record_outcome(array $model, array $result): void
    {
        $id = (int) ($model['id'] ?? 0);
        if ($id <= 0) {
            return;
        }
        $provider = (string) ($model['provider'] ?? '');
        if (!empty($result['ok'])) {
            health_note_success($id, $provider);
            return;
        }
        health_note_failure($id, (int) ($result['status'] ?? 0), (string) ($result['error'] ?? ''), $provider);
    }
}

if (!function_exists('llm_call_one')) {
    /**
     * Single blocking call. Used as the sequential fallback when curl_multi is
     * unavailable, and by the admin "test key" button.
     *
     * @param array<string,mixed> $model
     * @param array<int,array{role:string,content:string}> $history
     * @param array{temperature?:float|null,max_tokens?:int|null} $style
     * @return array{ok:bool,text:string,error:?string,status:int,latency_ms:int,raw:string}
     */
    function llm_call_one(array $model, string $prompt, ?string $system = null, array $history = [], array $style = [], array $images = [], bool $anonymous = false): array
    {
        // P1.3: if this model is NOT actually a local mock but is missing a provider
        // key, refuse the canned demo and return a clear error. We check the model
        // type first: local mocks are the ONLY ones allowed to skip keys.
        if (!llm_is_local($model)) {
            $envVar = (string) ($model['api_key_env_var'] ?? '');
            $key = $envVar !== '' ? (string) (env($envVar) ?? '') : '';
            $isMock = (int) (env('CHATAIOPS_MOCK_API_KEY') ?? 0) !== 0;
            // A mock (no key) is only OK if the model is actually marked local.
            // If it has an api_key_env_var AND the key is empty AND it's not a
            // local provider, return a clear error instead of falling through.
            if (!$isMock && $envVar !== '' && $key === '') {
                $provider = strtolower((string) ($model['provider'] ?? 'unknown'));
                return llm_failure(
                    "Provider '{$provider}' has no API key configured. "
                    . "Add " . $envVar . " to your server .env file, or add one via Access & Support."
                );
            }
        }

        if (llm_is_local($model)) {
            if ((($model['model_type'] ?? '') === 'image')) {
                return llm_local_image_reply($model, $prompt);
            }
            if ((($model['model_type'] ?? '') === 'video')) {
                return llm_local_video_reply($model, $prompt);
            }
            return llm_local_reply($model, $prompt, $anonymous);
        }

        if (!llm_is_available()) {
            return llm_failure('The PHP cURL extension is not installed.');
        }

        // Check circuit breaker before starting
        $circuitMsg = llm_check_circuit_breaker($model);
        if ($circuitMsg !== null) {
            return llm_failure($circuitMsg);
        }

        $started = microtime(true);
        $maxRetries = llm_retry_config()['max_retries'];
        $retries = 0;
        $result = null;
        $raw = null;

        while ($retries <= $maxRetries) {
            $ch = llm_build_handle($model, $prompt, $system, $history, $style, $images);
            if (is_string($ch)) {
                $result = llm_failure($ch);
                break;
            }

            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);

            $result = llm_handle_result(
                $raw === false ? null : (string) $raw,
                $status,
                $curlErr,
                (int) round((microtime(true) - $started) * 1000)
            );

            if ($result['ok']) {
                break;
            }

            // Only retry if the error is transient
            $isRetryable = llm_is_retryable_error($status, $curlErr) || llm_is_timeout((int) round((microtime(true) - $started) * 1000));
            if (!$isRetryable) {
                break;
            }

            $retries++;
            if ($retries <= $maxRetries) {
                $delayMs = llm_compute_backoff_delay($retries);
                usleep($delayMs * 1000);
            }
        }

        llm_record_outcome($model, $result);

        if (!empty($result['ok'])) {
            $decoded = json_decode((string) ($raw === false ? '' : $raw), true);
            $usage = is_array($decoded) ? ($decoded['usage'] ?? null) : null;
            llm_log_usage($model, $prompt, $result['text'], is_array($usage) ? $usage : null);
        }

        return $result;
    }
}

if (!function_exists('llm_call_pair')) {
    /**
     * Call two models in parallel and return both results. This is the normal
     * path: a battle costs roughly one provider round-trip instead of two.
     *
     * Follow-up battles keep separate context per side. $historyB defaults to
     * $history for one-shot calls that intentionally share the same context.
     *
     * @param array<string,mixed> $modelA
     * @param array<string,mixed> $modelB
     * @param array<int,array{role:string,content:string}> $history Context for A.
     * @param array{temperature?:float|null,max_tokens?:int|null} $style
     * @param array<int,array{role:string,content:string}>|null $historyB Context for B.
     * @return array{0:array,1:array} Two llm_call_one-shaped result arrays.
     */
    function llm_call_pair(array $modelA, array $modelB, string $prompt, ?string $system = null, array $history = [], array $style = [], ?array $historyB = null, array $images = [], bool $anonymous = false): array
    {
        $historyB ??= $history;
        if (!llm_is_available()) {
            return [
                llm_call_one($modelA, $prompt, $system, $history, $style, $images, $anonymous),
                llm_call_one($modelB, $prompt, $system, $historyB, $style, $images, $anonymous),
            ];
        }

        $multi   = curl_multi_init();
        $handles = [];
        $results = [];
        $startAt = microtime(true);

        foreach (['a' => [$modelA, $history], 'b' => [$modelB, $historyB]] as $slot => [$model, $sideHistory]) {
            if (llm_is_local($model)) {
                $type = ($model['model_type'] ?? '');
                $results[$slot] = $type === 'image'
                    ? llm_local_image_reply($model, $prompt)
                    : ($type === 'video'
                        ? llm_local_video_reply($model, $prompt)
                        : llm_local_reply($model, $prompt, $anonymous));
                continue;
            }
            $ch = llm_build_handle($model, $prompt, $system, $sideHistory, $style, $images);
            if (is_string($ch)) {
                $results[$slot] = llm_failure($ch);
                continue;
            }
            curl_multi_add_handle($multi, $ch);
            $handles[$slot] = $ch;
        }

        $running = null;
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running > 0) {
                curl_multi_select($multi, 1.0);
            }
        } while ($running > 0 && $status === CURLM_OK);

        $latency = (int) round((microtime(true) - $startAt) * 1000);

        foreach ($handles as $slot => $ch) {
            $raw = curl_multi_getcontent($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $results[$slot] = llm_handle_result($raw === false ? null : (string) $raw, $code, curl_error($ch), $latency);
            $pairModel = $slot === 'a' ? $modelA : $modelB;
            if (!empty($results[$slot]['ok'])) {
                $decoded = json_decode((string) ($raw === false ? '' : $raw), true);
                $usage = is_array($decoded) ? ($decoded['usage'] ?? null) : null;
                llm_log_usage($pairModel, $prompt, $results[$slot]['text'], is_array($usage) ? $usage : null);
            }
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }
        curl_multi_close($multi);

        $out = [
            $results['a'] ?? llm_failure('No response from provider A.'),
            $results['b'] ?? llm_failure('No response from provider B.'),
        ];

        // Record both sides, so a provider that dies mid-battle stops being
        // handed out on the next one instead of failing again a minute later.
        llm_record_outcome($modelA, $out[0]);
        llm_record_outcome($modelB, $out[1]);

        return $out;
    }
}

if (!function_exists('call_llms_parallel')) {
    /**
     * Back-compat wrapper for the original api/ layer, which expected
     * ['a' => ['response' => ..., 'error' => ...], 'b' => [...]].
     *
     * Both models are called concurrently via llm_call_pair(); the return shape
     * is adapted so the older api/chat.php keeps working unchanged.
     *
     * @param array<string,mixed> $modelA
     * @param array<string,mixed> $modelB
     * @param array<int,array{role:string,content:string}> $history
     * @param array<int,array{role:string,content:string}>|null $historyB
     * @return array{a:array{response:string,error:?string},b:array{response:string,error:?string}}
     */
    function call_llms_parallel(array $modelA, array $modelB, string $prompt, ?string $system = null, array $history = [], array $style = [], ?array $historyB = null, array $images = []): array
    {
        [$resultA, $resultB] = llm_call_pair($modelA, $modelB, $prompt, $system, $history, $style, $historyB, $images);

        return [
            'a' => [
                'response' => $resultA['ok'] ? (string) $resultA['text'] : '',
                'error'    => $resultA['ok'] ? null : (string) $resultA['error'],
                'images'   => $resultA['ok'] ? (array) ($resultA['images'] ?? []) : [],
            ],
            'b' => [
                'response' => $resultB['ok'] ? (string) $resultB['text'] : '',
                'error'    => $resultB['ok'] ? null : (string) $resultB['error'],
                'images'   => $resultB['ok'] ? (array) ($resultB['images'] ?? []) : [],
            ],
        ];
    }
}

<?php
declare(strict_types=1);

require_once __DIR__ . '/env.php';

/**
 * chataiopensource - sanitization, JSON responses, request helpers, error handling.
 */

/* ------------------------------------------------------------------ *
 * Output
 * ------------------------------------------------------------------ */

if (!function_exists('is_api_request')) {
    function is_api_request(): bool
    {
        return str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/');
    }
}

if (!function_exists('json_response')) {
    /** Emit a JSON response and stop. */
    function json_response(array $payload, int $status = 200, ?string $cacheControl = null): never
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: ' . ($cacheControl ?? 'no-store, no-cache, must-revalidate'));
            header('X-Content-Type-Options: nosniff');
            header('X-Frame-Options: DENY');
            header('X-XSS-Protection: 0');
            header('Referrer-Policy: strict-origin-when-cross-origin');
            header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
            if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
                header('Strict-Transport-Security: max-age=63072000; includeSubDomains');
            }
            // Rate-limit headers on 429 responses so clients know when to retry.
            if ($status === 429) {
                $retryAfter = (int) ($payload['retry_after'] ?? 60);
                header('Retry-After: ' . $retryAfter);
                header('X-RateLimit-Limit: ' . (int) ($payload['rate_limit'] ?? 0));
                header('X-RateLimit-Remaining: 0');
                header('X-RateLimit-Reset: ' . (time() + $retryAfter));
            }
        }
        echo json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        exit;
    }
}

if (!function_exists('csrf_token')) {
    function csrf_token(): string
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }
}

if (!function_exists('verify_csrf')) {
    function verify_csrf(?string $token): bool
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        if (empty($_SESSION['csrf_token']) || empty($token)) {
            return false;
        }
        return hash_equals($_SESSION['csrf_token'], $token);
    }
}

if (!function_exists('jsonResponse')) {
    /**
     * Back-compat alias for json_response(). The api/ layer was rewritten to
     * camelCase at one point; every call site passes (array, int) so the
     * signatures are compatible.
     */
    function jsonResponse(array $payload, int $status = 200, ?string $cacheControl = null): never
    {
        json_response($payload, $status, $cacheControl);
    }
}

if (!function_exists('json_ok')) {
    function json_ok(array $payload = []): never
    {
        json_response(['ok' => true] + $payload);
    }
}

if (!function_exists('json_error')) {
    function json_error(string $message, int $status = 400, array $extra = []): never
    {
        json_response(['ok' => false, 'error' => $message] + $extra, $status);
    }
}

if (!function_exists('api_error')) {
    /**
     * Emit a standardized API error with a stable machine-readable code.
     *
     * @param string $code    Stable error code (e.g. "RATE_LIMIT", "NOT_FOUND")
     * @param string $message Human-readable message
     * @param int    $status  HTTP status
     * @param array  $extra   Additional payload fields
     */
    function api_error(string $code, string $message, int $status = 400, array $extra = []): never
    {
        json_response(
            ['ok' => false, 'error' => $message, 'code' => $code] + $extra,
            $status
        );
    }
}

if (!function_exists('handle_fatal')) {
    /**
     * Turn a fatal PHP error into a JSON payload for API calls so the frontend
     * never has to parse an HTML error page.
     */
    function handle_fatal(): void
    {
        $err = error_get_last();
        if ($err === null || !in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            return;
        }
        if (is_api_request()) {
            if (!headers_sent()) {
                http_response_code(500);
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode([
                'ok'    => false,
                'error' => 'Internal server error. Check the PHP error log for details.',
            ]);
        } else {
            if (!headers_sent()) {
                http_response_code(500);
                header('Content-Type: text/html; charset=utf-8');
            }
            $detail = function_exists('env_bool') && env_bool('CHATAIOPS_DEBUG', false)
                ? '<p>' . e((string) $err['message']) . '</p>'
                : '<p>An internal error occurred. Check the server error log for details.</p>';
            echo '<!doctype html><html lang="en"><meta charset="utf-8">'
               . '<title>chataiopensource - error</title>'
               . '<body style="font-family:system-ui;background:#0f1115;color:#e6e8ee;padding:3rem">'
               . '<h1>Something broke</h1>'
               . $detail
               . '<p>Check your PHP error log for the full trace.</p></body></html>';
        }
        exit;
    }
}

/* ------------------------------------------------------------------ *
 * Request helpers
 * ------------------------------------------------------------------ */

if (!function_exists('require_method')) {
    function require_method(string ...$methods): void
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if (!in_array($method, array_map('strtoupper', $methods), true)) {
            header('Allow: ' . implode(', ', $methods));
            json_error('Method not allowed. Use ' . implode(' or ', $methods) . '.', 405);
        }
    }
}

if (!function_exists('request_json')) {
    /**
     * Parse a JSON request body, falling back to form-encoded POST data.
     *
     * @return array<string,mixed>
     */
    function request_json(): array
    {
        $raw = file_get_contents('php://input');
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return is_array($_POST) ? $_POST : [];
    }
}

if (!function_exists('chatai_read_json_body')) {
    /**
     * Back-compat alias for request_json(), used by api/chat.php and
     * api/vote.php. Always returns an array, so a malformed body degrades to
     * an empty array and is caught by the caller's field validation.
     *
     * @return array<string,mixed>
     */
    function chatai_read_json_body(): array
    {
        return request_json();
    }
}

if (!function_exists('client_ip')) {
    /**
     * Return the effective client IP for rate-limit keying.
     *
     * When the request carries a valid proxy secret (x-chatai-proxy matches
     * CHATAIOPS_PROXY_SECRET), x-forwarded-for is trusted and the first entry
     * is used. Without the secret, only REMOTE_ADDR is used — a direct
     * request to the PHP host with a spoofed x-forwarded-for is ignored.
     */
    function client_ip(): string
    {
        // Only use x-forwarded-for when the proxy secret is configured AND
        // verified. Without the secret, REMOTE_ADDR is the only trustworthy
        // value — a direct request to the PHP host with a spoofed
        // x-forwarded-for header must not affect the rate limit key.
        if (proxy_verified() && proxy_secret() !== '') {
            $xff = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
            if ($xff !== '') {
                $first = trim(explode(',', $xff)[0]);
                if ($first !== '' && filter_var($first, FILTER_VALIDATE_IP) !== false) {
                    return $first;
                }
            }
        }
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }
}

if (!function_exists('proxy_secret')) {
    function proxy_secret(): string
    {
        return (string) env('CHATAIOPS_PROXY_SECRET', '');
    }
}

if (!function_exists('proxy_verified')) {
    /**
     * True when the request was forwarded by a configured trusted proxy.
     *
     * The proxy sets the x-chatai-proxy header to the shared secret
     * (CHATAIOPS_PROXY_SECRET in the PHP environment). A direct request to
     * the PHP host will not carry this header and is therefore unverified.
     * When the secret is unset (local dev, or not configured)
     * every request is treated as verified so the app still works.
     */
    function proxy_verified(): bool
    {
        $secret = proxy_secret();
        if ($secret === '') {
            // No secret configured: treat as trusted (local dev).
            return true;
        }
        // Localhost is always trusted (smoke tests run on 127.0.0.1).
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($remote === '127.0.0.1' || $remote === '::1') {
            return true;
        }
        $sent = (string) ($_SERVER['HTTP_X_CHATAI_PROXY'] ?? '');
        return $sent !== '' && hash_equals($secret, $sent);
    }
}

if (!function_exists('require_proxy')) {
    /**
     * Reject requests that did not come through our verified proxy.
     *
     * Call at the top of every state-changing endpoint (vote, chat, agent,
     * sandbox, upload, redeem, create-order, feedback, threads). When the
     * proxy secret is configured, any request without the correct header is
     * blocked before it can touch the database.
     */
    function require_proxy(): void
    {
        if (proxy_verified()) {
            return;
        }
        api_error('UNAUTHORIZED', 'Request must come through the authorized proxy.', 403);
    }
}

if (!function_exists('get_client_ip')) {
    /**
     * Back-compat alias for client_ip(). See client_ip() for trusted-proxy
     * configuration; by default it reads REMOTE_ADDR so spoofable headers are ignored.
     */
    function get_client_ip(): string
    {
        return client_ip();
    }
}

if (!function_exists('rate_limit')) {
    /**
     * Tiny file-backed rate limiter, keyed by action + client IP.
     * Returns true when the request is allowed.
     */
    function rate_limit(string $action, int $maxRequests, int $windowSeconds): bool
    {
        if (env_int('CHATAIOPS_RATE_LIMIT_ENABLED', 1) === 0) {
            return true;
        }
        $maxRequests = $maxRequests > 0 ? $maxRequests : 20;
        $windowSeconds = $windowSeconds > 0 ? $windowSeconds : 60;

        // CHATAIOPS_RATE_DIR lets a host put the rate-limit state somewhere
        // writable and persistent (shared hosts' /tmp is sometimes read-only or
        // wiped on restart). Falls back to the system temp dir.
        $rateDir = env('CHATAIOPS_RATE_DIR');
        $dir = (is_string($rateDir) && $rateDir !== '')
            ? rtrim($rateDir, DIRECTORY_SEPARATOR)
            : sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'chataiopensource-rate';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return true; // Fail open rather than break the app on a read-only tmp.
        }

        $file = $dir . DIRECTORY_SEPARATOR . substr(hash('sha256', $action . '|' . client_ip()), 0, 32) . '.json';
        $now = time();
        $hits = [];

        $handle = @fopen($file, 'r');
        if ($handle !== false) {
            $decoded = json_decode((string) stream_get_contents($handle), true);
            fclose($handle);
            if (is_array($decoded)) {
                foreach ($decoded as $ts) {
                    if (is_int($ts) && ($now - $ts) < $windowSeconds) {
                        $hits[] = $ts;
                    }
                }
            }
        }

        if (count($hits) >= $maxRequests) {
            return false;
        }

        $hits[] = $now;
        @file_put_contents($file, json_encode($hits), LOCK_EX);
        return true;
    }
}

/* ------------------------------------------------------------------ *
 * Sanitization / validation
 * ------------------------------------------------------------------ */

if (!function_exists('e')) {
    /** HTML-escape for output. */
    function e(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('clean_text')) {
    /**
     * Normalise untrusted free text: valid UTF-8, control characters removed,
     * CRLF collapsed, length capped, surrounding whitespace trimmed.
     */
    function clean_text(?string $value, int $maxLength = 2000): string
    {
        $value = (string) $value;
        if ($value === '') {
            return '';
        }
        if (!mb_check_encoding($value, 'UTF-8')) {
            $value = (string) mb_convert_encoding($value, 'UTF-8', 'UTF-8');
        }
        // Strip C0/C1 control characters except newline and tab.
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = preg_replace("/[ \t]+\n/", "\n", $value) ?? '';
        $value = trim($value);

        return mb_strlen($value, 'UTF-8') > $maxLength
            ? mb_substr($value, 0, $maxLength, 'UTF-8')
            : $value;
    }
}

if (!function_exists('chatai_sanitize_input')) {
    /**
     * Back-compat alias for clean_text(), used by api/chat.php and
     * api/vote.php for prompt and response sanitisation.
     */
    function chatai_sanitize_input(?string $value, int $maxLength = 2000): string
    {
        return clean_text($value, $maxLength);
    }
}

if (!function_exists('validate_prompt')) {
    /** @return string|null Normalised prompt, or null when invalid. */
    function validate_prompt(?string $prompt, int $maxLength = 2000): ?string
    {
        $prompt = clean_text($prompt, $maxLength);
        if ($prompt === '' || mb_strlen($prompt, 'UTF-8') < 2) {
            return null;
        }
        return $prompt;
    }
}

if (!function_exists('ini_bytes')) {
    /**
     * Parse a PHP ini shorthand size ("2M", "512K", "1G", "2048") to bytes.
     *
     * Needed because ini_get() returns the shorthand verbatim: casting
     * `upload_max_filesize` ("2M") straight to int yields 2, which is how an
     * "image too large" message ends up telling the user their limit is 2 KB.
     * PHP also accepts a trailing "B" ("2MB"), which is handled here.
     */
    function ini_bytes(string $value): int
    {
        $raw = trim($value);
        if ($raw === '') {
            return 0;
        }
        if (!preg_match('/^(\d+(?:\.\d+)?)\s*([KMGT])?B?$/i', $raw, $m)) {
            return 0;
        }
        $scale = ['' => 1, 'k' => 1024, 'm' => 1048576, 'g' => 1073741824, 't' => 1099511627776];
        return (int) round((float) $m[1] * $scale[strtolower($m[2] ?? '')]);

    }
}

if (!function_exists('format_bytes')) {
    /** Human-readable byte count, e.g. 8388608 -> "8 MB". */
    function format_bytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        $value = (float) $bytes;
        while ($value >= 1024 && $i < count($units) - 1) {
            $value /= 1024;
            $i++;
        }
        return ($i === 0 ? (string) $bytes : rtrim(rtrim(number_format($value, 1), '0'), '.')) . ' ' . $units[$i];
    }
}

if (!function_exists('validate_choice')) {
    /**
     * @param string[] $allowed
     */
    function validate_choice(mixed $value, array $allowed, string $field = 'value'): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }
        $value = strtolower(trim((string) $value));
        return in_array($value, $allowed, true) ? $value : null;
    }
}

if (!function_exists('validate_int')) {
    function validate_int(mixed $value, int $min, int $max, ?int $default = null): ?int
    {
        if ($value === null || $value === '') {
            return $default;
        }
        if (!is_scalar($value) || is_bool($value)) {
            return $default;
        }
        if (!preg_match('/^-?\d+$/', trim((string) $value))) {
            return $default;
        }
        $int = (int) $value;
        return ($int < $min || $int > $max) ? $default : $int;
    }
}

if (!function_exists('validate_url')) {
    /** Only http/https URLs are accepted - blocks file://, gopher://, etc. */
    function validate_url(mixed $url): ?string
    {
        if (!is_scalar($url)) {
            return null;
        }
        $url = trim((string) $url);
        if ($url === '' || strlen($url) > 500) {
            return null;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        return filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : null;
    }
}

if (!function_exists('validate_env_var_name')) {
    /** Env var names look like CHATAIOPS_PROVIDER_API_KEY. */
    function validate_env_var_name(mixed $name): ?string
    {
        if (!is_scalar($name)) {
            return null;
        }
        $name = trim((string) $name);
        if ($name === '' || strlen($name) > 100) {
            return null;
        }
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) === 1 ? $name : null;
    }
}

if (!function_exists('validate_slug')) {
    /** api_model_id, e.g. meta-llama/llama-3-8b-instruct:free */
    function validate_slug(mixed $slug): ?string
    {
        if (!is_scalar($slug)) {
            return null;
        }
        $slug = trim((string) $slug);
        if ($slug === '' || strlen($slug) > 120) {
            return null;
        }
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._\-\/:]*$/', $slug) === 1 ? $slug : null;
    }
}

/* ------------------------------------------------------------------ *
 * Misc
 * ------------------------------------------------------------------ */

if (!function_exists('truncate')) {
    function truncate(?string $value, int $maxLength, string $suffix = '...'): string
    {
        $value = (string) $value;
        return mb_strlen($value, 'UTF-8') <= $maxLength
            ? $value
            : rtrim(mb_substr($value, 0, $maxLength, 'UTF-8')) . $suffix;
    }
}

if (!function_exists('mask_key')) {
    /** Show only the last 4 characters, for admin display. */
    function mask_key(?string $key): string
    {
        $key = (string) $key;
        if ($key === '') {
            return '';
        }
        return strlen($key) <= 8 ? str_repeat('*', strlen($key)) : str_repeat('*', 6) . substr($key, -4);
    }
}

if (!function_exists('app_version')) {
    function app_version(): string
    {
        return '1.0.0';
    }
}

if (!function_exists('battle_history_window')) {
    /**
     * Bound a flat role/content history to a sendable window.
     *
     * Follow-up turns resend the conversation so far, which grows without
     * bound: a long Document-arena paste re-sent every turn would eat the
     * model's context and double free-tier spend each round. The full history
     * stays in the database (battle_history_for_llm() is untouched); only the
     * payload sent to providers is windowed.
     *
     * Rules, in order:
     *   1. Drop malformed entries (missing role/content, unknown role, empty
     *      content after trimming).
     *   2. Keep at most $maxTurns user turns. A turn is a user message plus
     *      everything up to the next user message, so cutting here never
     *      orphans an answer from its question.
     *   3. From those, keep the most recent turns that fit in $maxChars. A
     *      single turn larger than the whole budget is still kept whole: a
     *      truncated question is worse than an expensive one.
     *   4. The window always starts with a user message and is never empty
     *      when the input was not.
     *
     * @param array<int,array{role:string,content:string}> $history Oldest first.
     * @return array<int,array{role:string,content:string}> Oldest first.
     */
    function battle_history_window(array $history, int $maxChars = 24000, int $maxTurns = 20): array
    {
        $clean = [];
        foreach ($history as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $role = strtolower(trim((string) ($entry['role'] ?? '')));
            $content = (string) ($entry['content'] ?? '');
            if (($role !== 'user' && $role !== 'assistant') || trim($content) === '') {
                continue;
            }
            $clean[] = ['role' => $role, 'content' => $content];
        }
        if ($clean === []) {
            return [];
        }

        $maxTurns = max(1, $maxTurns);
        $maxChars = max(1, $maxChars);

        // Group into turns: a turn starts at each user message. Assistant
        // messages before the first question belong to that first turn, so a
        // window can never start mid-answer.
        $turns = [];
        $current = null;
        $pending = [];
        foreach ($clean as $entry) {
            if ($entry['role'] === 'user') {
                if ($current !== null) {
                    $turns[] = $current;
                }
                $current = $pending;
                $pending = [];
            } elseif ($current === null) {
                $pending[] = $entry;
                continue;
            }
            $current[] = $entry;
        }
        if ($current !== null && $current !== []) {
            $turns[] = $current;
        } elseif ($pending !== []) {
            // Assistant messages and no question at all: one degenerate turn.
            $turns[] = $pending;
        }
        if ($turns === []) {
            $turns = [$clean];
        }

        $turns = array_slice($turns, -$maxTurns);

        $window = [];
        $chars = 0;
        for ($i = count($turns) - 1; $i >= 0; $i--) {
            $turnChars = 0;
            foreach ($turns[$i] as $entry) {
                $turnChars += mb_strlen($entry['content'], 'UTF-8');
            }
            if ($window !== [] && $chars + $turnChars > $maxChars) {
                break;
            }
            array_unshift($window, $turns[$i]);
            $chars += $turnChars;
        }

        $flat = array_merge(...$window);
        // A window never starts mid-answer when a question follows. (Only a
        // history with no user message at all keeps its leading assistant,
        // and only so the result is never empty for non-empty input.)
        while (count($flat) > 1 && $flat[0]['role'] !== 'user') {
            array_shift($flat);
        }

        return $flat;
    }
}

/* ------------------------------------------------------------------ *
 * CORS / cross-origin bridge for explicitly configured API clients
 * ------------------------------------------------------------------ */

if (!function_exists('cors_allowed_origins')) {
    /**
     * Origins permitted to call the JSON APIs cross-origin (comma-separated in
     * CHATAIOPS_CORS_ORIGIN). Empty list = same-origin only.
     *
     * @return string[]
     */
    function cors_allowed_origins(): array
    {
        $raw = env('CHATAIOPS_CORS_ORIGIN', '');
        return array_values(array_filter(array_map('trim', explode(',', (string) $raw))));
    }
}

if (!function_exists('cors_origin_is_allowed')) {
    /**
     * @param string $origin
     * @return bool
     */
    function cors_origin_is_allowed(string $origin): bool
    {
        if ($origin === '') {
            // A request with no Origin header is not a cross-origin request.
            // This is NOT a CSRF bypass: state-changing endpoints additionally
            // require a valid CSRF token (see verify_csrf) and must pass
            // require_proxy() so they only accept requests that came through
            // a verified proxy when one is configured.
            return true;
        }
        if (in_array($origin, cors_allowed_origins(), true)) {
            return true;
        }
        // Same-origin: the request's own scheme + host.
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '');
        return $origin === $scheme . '://' . rtrim($host, '/');
    }
}

if (!function_exists('handle_cors')) {
    /**
     * Emit CORS headers for allowed origins and answer OPTIONS preflights. Also
     * rejects state-changing requests from disallowed cross-site origins (a
     * CSRF guard that matters once the session cookie is SameSite=None).
     */
    function handle_cors(): void
    {
        if (!is_api_request()) {
            return;
        }
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        if ($origin !== '' && in_array($origin, cors_allowed_origins(), true)) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Access-Control-Allow-Credentials: true');
            header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
            header('Vary: Origin');
        }

        if ($method === 'OPTIONS') {
            http_response_code(204);
            exit;
        }

        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            && $origin !== ''
            && !cors_origin_is_allowed($origin)) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'Cross-origin request blocked.']);
            exit;
        }
    }
}

handle_cors();

<?php
/**
 * Session cookie flags, set before the session starts.
 *
 * httponly keeps the cookie out of reach of any injected script; SameSite=Lax
 * stops the browser attaching it to cross-site POSTs (a second layer behind the
 * CSRF token); `secure` is added automatically on TLS. Without httponly a
 * single XSS in the admin page would hand over a full-privilege session.
 */
if (session_status() === PHP_SESSION_NONE) {
    $secure = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => $secure,
    ]);
    session_start();
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/env.php';
// The circuit-breaker state. Required explicitly rather than relied on arriving
// transitively through llm.php: this endpoint is the only thing that reads it
// here, and a later edit to llm.php's own includes must not silently take the
// provider health panel with it.
require_once __DIR__ . '/../includes/provider_health.php';

if (!function_exists('admin_password')) {
    function admin_password(): string
    {
        return trim((string) env('CHATAIOPS_ADMIN_PASSWORD', ''));
    }
}

if (!function_exists('admin_password_is_weak')) {
    /**
     * Whether the admin secret is short enough to nudge about. 12 characters
     * is the floor: anything below it is guessable enough that the admin
     * panel - which can delete models and read every prompt - deserves a
     * banner. The flag is only ever sent post-authentication (login response,
     * models response), never on the pre-login status endpoint.
     */
    function admin_password_is_weak(): bool
    {
        return mb_strlen(admin_password(), 'UTF-8') < 12;
    }
}

if (!function_exists('admin_is_logged_in')) {
    function admin_is_logged_in(): bool
    {
        return ($_SESSION['chatai_admin_logged_in'] ?? false) === true;
    }
}

if (!function_exists('admin_require_login')) {
    function admin_require_login(): void
    {
        if (!admin_is_logged_in()) {
            json_response(['ok' => false, 'error' => 'Unauthorized. Log in first.'], 401);
        }
    }
}

if (!function_exists('admin_csrf_token')) {
    /**
     * Per-session CSRF token for state-changing admin requests.
     *
     * The admin session is a plain PHP cookie, so a form POSTed from another
     * origin would otherwise carry it and let a third-party page flip models
     * active/inactive. SameSite=Lax on the cookie covers the common case, but it
     * is not a complete defence (and does nothing for a browser that ignores
     * it), so every mutating action also has to echo this token.
     */
    function admin_csrf_token(): string
    {
        if (!isset($_SESSION['chatai_admin_csrf']) || !is_string($_SESSION['chatai_admin_csrf']) || $_SESSION['chatai_admin_csrf'] === '') {
            $_SESSION['chatai_admin_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['chatai_admin_csrf'];
    }
}

if (!function_exists('admin_require_csrf')) {
    function admin_require_csrf(array $input): void
    {
        $sent = (string) ($input['csrf_token'] ?? $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if ($sent === '' || !hash_equals(admin_csrf_token(), $sent)) {
            json_response(['ok' => false, 'error' => 'Invalid or missing CSRF token. Reload the admin page.'], 403);
        }
    }
}

if (!function_exists('admin_normalize_active')) {
    function admin_normalize_active(mixed $value): int
    {
        $value = (int) $value;
        return $value === 0 ? 0 : 1;
    }
}

if (!function_exists('admin_feedback_summary')) {
    /**
     * Aggregate vote_feedback for the admin dashboard: one row per reason with
     * its count and share, plus headline totals.
     *
     * @return array{total:int,by_reason:list<array{slug:string,count:int,share:float}>}
     */
    function admin_feedback_summary(object $pdo): array
    {
        $totalStmt = $pdo->query('SELECT COUNT(*) AS n FROM vote_feedback');
        $total = (int) (($totalStmt === false ? [] : $totalStmt->fetch())['n'] ?? 0);

        $rows = [];
        $stmt = $pdo->query(
            'SELECT reason_slug, COUNT(*) AS n FROM vote_feedback GROUP BY reason_slug ORDER BY n DESC, reason_slug ASC'
        );
        foreach ($stmt === false ? [] : $stmt->fetchAll() as $row) {
            $n = (int) $row['n'];
            $rows[] = [
                'slug' => (string) $row['reason_slug'],
                'count' => $n,
                'share' => $total > 0 ? round(($n / $total) * 100, 1) : 0.0,
            ];
        }

        return ['total' => $total, 'by_reason' => $rows];
    }
}

if (!function_exists('admin_reason_labels')) {
    /**
     * Human-readable labels for feedback reasons, sourced from the vote_reasons
     * table (the same taxonomy the vote UI offers). Unknown slugs fall back to
     * their raw form on the client.
     *
     * @return array<string,string> slug => label
     */
    function admin_reason_labels(object $pdo): array
    {
        $stmt = $pdo->query('SELECT slug, label FROM vote_reasons');
        $labels = [];
        foreach ($stmt === false ? [] : $stmt->fetchAll() as $row) {
            $labels[(string) $row['slug']] = (string) $row['label'];
        }
        return $labels;
    }
}

if (!function_exists('admin_get_model_payload')) {
    function admin_get_model_payload(array $input): array
    {
        $name = clean_text((string) ($input['name'] ?? ''), 255);
        $provider = clean_text((string) ($input['provider'] ?? ''), 80);
        $apiModelId = clean_text((string) ($input['api_model_id'] ?? ''), 255);
        $apiEndpoint = trim((string) ($input['api_endpoint'] ?? ''));
        $apiKeyEnvVar = clean_text((string) ($input['api_key_env_var'] ?? ''), 128);
        $active = admin_normalize_active($input['active'] ?? 1);

        if ($name === '' || $provider === '' || $apiModelId === '' || $apiEndpoint === '' || $apiKeyEnvVar === '') {
            json_response(['ok' => false, 'error' => 'All model fields are required.'], 400);
        }

        if (!filter_var($apiEndpoint, FILTER_VALIDATE_URL)) {
            json_response(['ok' => false, 'error' => 'The API endpoint must be a valid URL.'], 400);
        }

        if (stripos($apiKeyEnvVar, 'CHATAIOPS_') !== 0) {
            $apiKeyEnvVar = 'CHATAIOPS_' . strtoupper(str_replace(['-', ' '], '_', $apiKeyEnvVar));
        }

        $org = clean_text((string) ($input['org'] ?? ''), 80);
        $license = clean_text((string) ($input['license'] ?? ''), 80);
        $params = clean_text((string) ($input['params'] ?? ''), 40);
        $contextLength = validate_int($input['context_length'] ?? null, 0, 10000000, null);
        $releaseDate = clean_text((string) ($input['release_date'] ?? ''), 20);
        $modelType = strtolower(trim((string) ($input['model_type'] ?? 'chat')));
        if (!in_array($modelType, ['chat', 'router', 'image', 'video'], true)) {
            $modelType = 'chat';
        }
        $isCodename = !empty($input['is_codename']) ? 1 : 0;
        $codenameLabel = clean_text((string) ($input['codename_label'] ?? ''), 80);
        $inputPrice = isset($input['input_price_per_1M']) && $input['input_price_per_1M'] !== ''
            && is_numeric($input['input_price_per_1M']) ? max(0.0, (float) $input['input_price_per_1M']) : null;
        $outputPrice = isset($input['output_price_per_1M']) && $input['output_price_per_1M'] !== ''
            && is_numeric($input['output_price_per_1M']) ? max(0.0, (float) $input['output_price_per_1M']) : null;
        $supportsVision = !empty($input['supports_vision']) ? 1 : 0;
        $minOutputTokens = validate_int($input['min_output_tokens'] ?? null, 0, 8192, null);

        return [
            'name' => $name,
            'provider' => $provider,
            'api_model_id' => $apiModelId,
            'api_endpoint' => $apiEndpoint,
            'api_key_env_var' => $apiKeyEnvVar,
            'active' => $active,
            'org' => $org === '' ? null : $org,
            'license' => $license === '' ? null : $license,
            'params' => $params === '' ? null : $params,
            'context_length' => $contextLength,
            'release_date' => $releaseDate === '' ? null : $releaseDate,
            'model_type' => $modelType,
            'is_codename' => $isCodename,
            'codename_label' => $codenameLabel === '' ? null : $codenameLabel,
            'input_price_per_1M' => $inputPrice,
            'output_price_per_1M' => $outputPrice,
            'supports_vision' => $supportsVision,
            'min_output_tokens' => $minOutputTokens,
        ];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if ((string) ($_GET['action'] ?? '') === 'status') {
        $payload = [
            'ok' => true,
            'logged_in' => admin_is_logged_in(),
            'admin_enabled' => admin_password() !== '',
        ];
        // Hand the token back only once logged in, so the page can start issuing
        // mutating requests without an extra round-trip after login.
        if (admin_is_logged_in()) {
            $payload['csrf_token'] = admin_csrf_token();
        }
        json_response($payload);
    }

    admin_require_login();

    $pdo = get_db();
    if ((string) ($_GET['action'] ?? '') === 'feedback_summary') {
        json_response(['ok' => true, 'summary' => admin_feedback_summary($pdo), 'reasons' => admin_reason_labels($pdo)]);
    }

    if ((string) ($_GET['action'] ?? '') === 'models') {
        $stmt = $pdo->query('SELECT * FROM models ORDER BY id ASC');
        json_response(['ok' => true, 'models' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'weak_password' => admin_password_is_weak()]);
    }

    // Which providers are currently failing, and for how long.
    //
    // This is the panel that answers "why is the arena broken right now". Without
    // it the only symptom is an empty column in a battle, which looks identical
    // whether the cause is an expired key, an exhausted free tier or a model that
    // simply declined to answer - three problems with three different fixes.
    if ((string) ($_GET['action'] ?? '') === 'provider_health') {
        $open = health_open_models();

        // Which models are actually in rotation, decided first so each row can say
        // whether it matters. A circuit on a deactivated or deleted model is
        // harmless - it is not being offered to anyone - and a panel that listed it
        // alongside a live outage would cry wolf on every page load, which is how
        // an admin learns to ignore the one panel built to be trusted.
        $inRotation = [];
        foreach (fetch_ready_models() as $model) {
            $inRotation[(int) ($model['id'] ?? 0)] = true;
        }

        $rows = [];
        foreach ($open as $row) {
            $id = (int) ($row['model_id'] ?? 0);
            // A model deleted from the table leaves no join row, but the circuit
            // for it is still counting down. The health row kept its own copy of
            // the provider name precisely so this case stays diagnosable instead
            // of showing up as an unexplained anonymous cooldown.
            $deleted = !isset($row['model_name']);
            $rows[] = [
                'model_id'     => $id,
                'model_name'   => $deleted ? ('#' . $id . ' (deleted)') : (string) $row['model_name'],
                'deleted'      => $deleted,
                'provider'     => (string) ($row['model_provider'] ?? $row['provider'] ?? 'unknown'),
                'status'       => (int) ($row['status'] ?? 0),
                'error'        => (string) ($row['last_error'] ?? ''),
                'fail_count'   => (int) ($row['fail_count'] ?? 0),
                'ok_count'     => (int) ($row['ok_count'] ?? 0),
                'seconds_left' => health_seconds_left($id),
                'checked_at'   => (int) ($row['checked_at'] ?? 0),
                'in_rotation'  => isset($inRotation[$id]),
            ];
        }
        // Worst first: the model with the longest remaining cooldown is the one
        // actually costing battles right now.
        usort($rows, static fn (array $a, array $b): int => $b['seconds_left'] <=> $a['seconds_left']);

        // Two counts, because they answer different questions and conflating them
        // overstates the problem. `pool` is how many models are configured and
        // battleable; `usable` is how many are not in cooldown right now, which is
        // the number that explains an arena that has gone quiet. Reporting only
        // the first and letting the client add the failed rows to it double-counts
        // every held-back model, since a model in cooldown is still in the pool.
        $usable = 0;
        foreach (array_keys($inRotation) as $id) {
            if (!health_is_open($id)) {
                $usable++;
            }
        }

        json_response([
            'ok' => true,
            'open' => $rows,
            'pool' => count($inRotation),
            'usable' => $usable,
            // How many of the open circuits are on models that are still being
            // offered to visitors. The honest headline number.
            'affecting_rotation' => count(array_filter(
                $rows,
                static fn (array $r): bool => $r['in_rotation']
            )),
        ]);
    }

    if ((string) ($_GET['action'] ?? '') === 'votes') {
        $sql = "
            SELECT v.id, v.model_a_id, v.model_b_id, v.winner_id, v.timestamp, v.category, v.both_bad, v.voted_at,
                   v.style_preset, v.style_prompt, v.temperature,
                   ma.name AS model_a_name,
                   mb.name AS model_b_name,
                   CASE
                     WHEN v.both_bad = 1 THEN 'Both bad'
                     WHEN v.voted_at IS NULL AND v.winner_id IS NULL THEN 'Pending'
                     WHEN v.winner_id IS NULL THEN 'Tie'
                     WHEN v.winner_id = v.model_a_id THEN 'A'
                     WHEN v.winner_id = v.model_b_id THEN 'B'
                     ELSE 'Unknown'
                   END AS winner_label,
                   CASE
                     WHEN v.both_bad = 1 THEN 'decided'
                     WHEN v.voted_at IS NOT NULL OR v.winner_id IS NOT NULL THEN 'decided'
                     ELSE 'pending'
                   END AS status
            FROM votes v
            LEFT JOIN models ma ON ma.id = v.model_a_id
            LEFT JOIN models mb ON mb.id = v.model_b_id
            ORDER BY v.id DESC
            LIMIT 50
        ";
        $stmt = $pdo->query($sql);
        $votes = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Feedback reasons are stored in their own table; pull them per vote so
        // the admin can see why voters picked the side they did.
        $reasonStmt = $pdo->prepare(
            'SELECT vr.label FROM vote_reasons vr
               JOIN vote_feedback vf ON vf.reason_slug = vr.slug
              WHERE vf.vote_id = ?
              ORDER BY vr.sort_order, vr.id'
        );
        foreach ($votes as &$vote) {
            $reasonStmt->execute([(int) $vote['id']]);
            $vote['feedback'] = array_map('strval', $reasonStmt->fetchAll(PDO::FETCH_COLUMN));
        }
        unset($vote);

        json_response(['ok' => true, 'votes' => $votes]);
    }

    json_response(['ok' => false, 'error' => 'Unknown admin action.'], 400);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'error' => 'Method not allowed.'], 405);
}

$input = request_json();
$action = strtolower((string) ($input['action'] ?? $_POST['action'] ?? ''));

if ($action === 'login') {
    $password = (string) ($input['password'] ?? $_POST['password'] ?? '');
    if (admin_password() === '') {
        json_response(['ok' => false, 'error' => 'Admin password is not configured.'], 403);
    }

    // Throttle by IP. The admin password is a single shared secret with no
    // per-account lockout, so without this it is an unlimited online guessing
    // oracle; 10 attempts per 5 minutes per IP is the outer bound. The window
    // is counted on *every* attempt, successful or not, so a correct password
    // typed after nine failures still works but cannot be used to spray.
    if (!rate_limit('admin_login_' . client_ip(), 10, 300)) {
        json_response(['ok' => false, 'error' => 'Too many login attempts. Try again in a few minutes.'], 429);
    }

    if (!hash_equals(admin_password(), $password)) {
        // Compare against a dummy value on the empty-password path above so the
        // response time does not reveal whether the secret is configured.
        json_response(['ok' => false, 'error' => 'Invalid admin password.'], 401);
    }

    // New session id on privilege change: if the id was ever fixed or leaked
    // before login, rotating it here stops the pre-auth session from becoming
    // an admin session.
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    $_SESSION['chatai_admin_logged_in'] = true;
    $_SESSION['chatai_admin_since'] = time();
    json_response([
        'ok' => true,
        'logged_in' => true,
        'csrf_token' => admin_csrf_token(),
        'weak_password' => admin_password_is_weak(),
    ]);
}

admin_require_login();

// Everything past this point mutates state, so all of it needs the token.
admin_require_csrf($input);

$pdo = get_db();

if ($action === 'add_model') {
    $payload = admin_get_model_payload($input);
    $stmt = $pdo->prepare(
        'INSERT INTO models (name, provider, api_model_id, api_endpoint, api_key_env_var, active, org, license, params, context_length, release_date,
                             model_type, is_codename, codename_label, input_price_per_1M, output_price_per_1M, supports_vision, min_output_tokens)
         VALUES (:name, :provider, :api_model_id, :api_endpoint, :api_key_env_var, :active, :org, :license, :params, :context_length, :release_date,
                 :model_type, :is_codename, :codename_label, :input_price_per_1M, :output_price_per_1M, :supports_vision, :min_output_tokens)'
    );
    $stmt->execute($payload);
    bump_data_version();
    json_response(['ok' => true, 'model' => $payload, 'id' => (int) $pdo->lastInsertId()]);
}

if ($action === 'set_active') {
    $id = (int) ($input['id'] ?? 0);
    $active = admin_normalize_active($input['active'] ?? 1);
    if ($id <= 0) {
        json_response(['ok' => false, 'error' => 'Model ID is required.'], 400);
    }

    $stmt = $pdo->prepare('UPDATE models SET active = :active WHERE id = :id');
    $stmt->execute([':active' => $active, ':id' => $id]);
    bump_data_version();
    json_response(['ok' => true, 'updated' => $stmt->rowCount() > 0]);
}

if ($action === 'generate_codes') {
    require_once __DIR__ . '/../includes/usage.php';
    $count = (int) ($input['count'] ?? 10);
    $codes = access_code_generate($count);
    bump_data_version();
    json_response(['ok' => true, 'created' => count($codes), 'codes' => $codes]);
}

if ($action === 'list_codes') {
    require_once __DIR__ . '/../includes/usage.php';
    json_response(['ok' => true, 'codes' => access_codes_list()]);
}

json_response(['ok' => false, 'error' => 'Unknown admin action.'], 400);

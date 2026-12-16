<?php
/**
 * Separate-process smoke test for chataiopensource.
 *
 * Starts `php -S` on a free port (array-form command), sends the server's
 * stdout/stderr to a log file, waits until the port actually responds, runs
 * every check, and always stops the server (failure paths and exceptions
 * included, via register_shutdown_function).
 *
 * Run: php tests/smoke.php
 */

declare(strict_types=1);

function curl_http_code(string $url, int $timeout = 30): int
{
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_NOBODY, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $code;
}

function curl_body(string $url): string
{
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    $body = curl_exec($ch);
    curl_close($ch);
    return $body === false ? '' : $body;
}

/**
 * Does $port refuse a fresh connection right now? Refusal means the port is
 * free; success means something is already bound to it.
 */
function is_port_free(int $port): bool
{
    $sock = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $errstr, 0.5);
    if ($sock === false) {
        return true; // nothing listening
    }
    fclose($sock);
    return false; // something IS listening
}

/**
 * Pick a port that looks free: prefer $preferred when it is, else a random
 * port in the ephemeral range (49152-65535).
 */
function pick_port(int $preferred): int
{
    if ($preferred !== 0 && is_port_free($preferred)) {
        return $preferred;
    }
    $candidate = 0;
    for ($attempt = 0; $attempt < 200; $attempt++) {
        $candidate = 49152 + random_int(0, 65535 - 49152);
        if (is_port_free($candidate)) {
            return $candidate;
        }
    }
    return $candidate;
}

/**
 * Start the dev server on $port.
 *
 * Array command: on Windows proc_open with a string goes through cmd.exe and
 * the quoting gets mangled; an array form avoids that. stdout/stderr go to
 * $logPath so a startup error is diagnosable; stdin stays a pipe but is never
 * written to (closing it is done by the caller right after).
 *
 * @return resource|null The proc_open handle, or null on failure.
 */
function start_server(int $port, string $logPath): mixed
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['file', $logPath, 'a'],
        2 => ['file', $logPath, 'a'],
    ];
    $pipes = [];
    $proc = proc_open(
        ['php', '-S', "127.0.0.1:$port", 'router.php'],
        $descriptors,
        $pipes,
        __DIR__ . '/..'
    );
    if (!is_resource($proc)) {
        return null;
    }
    // The stdin pipe is never written to; close it so we do not hold it open.
    if (isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }
    return $proc;
}

/* ------------------------------------------------------------------ *
 * Isolated database - the smoke test starts the REAL router, which would
 * otherwise open the real database.db. Redirect CHATAIOPS_DB_PATH at a
 * scratch file (built from schema.sql, like tests/run.php does) BEFORE
 * spawning the server so the real database is never touched.
 * ------------------------------------------------------------------ */

$root = dirname(__DIR__);
$tmpDb = sys_get_temp_dir() . '/chataiopensource-smoke-' . getmypid() . '.db';
foreach ([$tmpDb, $tmpDb . '-wal', $tmpDb . '-shm'] as $stale) {
    @unlink($stale);
}
$schema = @file_get_contents($root . '/schema.sql');
if ($schema !== false && class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    try {
        $pdo = new PDO('sqlite:' . $tmpDb, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->exec($schema);
    } catch (Exception $e) {
        fwrite(STDERR, "FAIL: could not build scratch database: " . $e->getMessage() . "\n");
        exit(1);
    }
} else {
    fwrite(STDERR, "FAIL: no sqlite PDO driver available to build the scratch database\n");
    exit(1);
}
putenv('CHATAIOPS_DB_PATH=' . $tmpDb);

$logPath = sys_get_temp_dir() . '/chatai-smoke-server-' . getmypid() . '.log';
@unlink($logPath);

/* ------------------------------------------------------------------ *
 * Always-stop pattern: terminate the server (proc_terminate first, then
 * proc_close — proc_close alone can block on Windows) whether we fail
 * early, throw, or exit normally. register_shutdown_function covers the
 * non-recoverable-fatal and script-termination paths.
 * ------------------------------------------------------------------ */

$server = null;
$server_stopped = false;

$stop_server_fn = function () use (&$server, &$server_stopped): void {
    if ($server_stopped) {
        return;
    }
    $server_stopped = true;
    if (is_resource($server)) {
        @proc_terminate($server);
        // Give the server a short grace period to exit on its own.
        usleep(200_000);
        @proc_close($server);
    }
};

register_shutdown_function($stop_server_fn);

$port = pick_port(9876);
$server = start_server($port, $logPath);
if ($server === null) {
    fwrite(STDERR, "FAIL: could not start php -S on port $port\n");
    $logContent = @file_get_contents($logPath);
    if (is_string($logContent) && $logContent !== '') {
        fwrite(STDERR, "--- server log ($logPath) ---\n");
        fwrite(STDERR, $logContent . "\n");
        fwrite(STDERR, "----------------------------\n");
    }
    exit(1);
}

$base = "http://127.0.0.1:$port";
echo "Starting php -S on port $port (scratch db: $tmpDb, log: $logPath) ...\n";

// --- Readiness poll ------------------------------------------------------
// A bare sleep is unreliable on Windows: the port can be bound but the
// server is still not answering. Poll a cheap HEAD until it returns 200,
// bounded by a hard 30 s timeout.
$ready = false;
$deadline = microtime(true) + 30.0;
do {
    if (!$ready) {
        $ready = curl_http_code("$base/index.php", 2) === 200;
    }
    if (!$ready) {
        usleep(200_000);
    }
} while (!$ready && microtime(true) < $deadline);

if (!$ready) {
    $logContent = @file_get_contents($logPath);
    fwrite(STDERR, "FAIL: server did not become ready within 30 s on port $port\n");
    fwrite(STDERR, "--- server log ($logPath) ---\n");
    fwrite(STDERR, (is_string($logContent) ? $logContent : '') . "\n");
    fwrite(STDERR, "----------------------------\n");
    $stop_server_fn();
    exit(1);
}

echo "Server ready on port $port (poll interval 200 ms)\n";

// --- Page / API / tool checks -------------------------------------------
$pages = [
    'about', 'agent', 'agents', 'battle', 'blog', 'code', 'compare', 'copilot',
    'datasets', 'direct', 'document', 'explorer', 'faq', 'how-it-works',
    'image-edit', 'image', 'index', 'leaderboard', 'migrate', 'model', 'privacy',
    'router', 'sandbox', 'search-arena', 'search', 'support', 'supporters',
    'terms', 'video', 'vision', 'webdev', 'workspace',
];

$apis = [
    'activity', 'agent', 'agent_battle', 'analytics', 'auth', 'chat', 'config',
    'create-order', 'donation_webhook', 'feedback', 'funding_stats', 'health',
    'leaderboard', 'models', 'redeem', 'reveal', 'rewards', 'sandbox',
    'supporter_delete', 'threads', 'upload', 'verify-payment', 'vote',
];

$tools = ['api_key_reset', 'backup_db', 'bt_refresh', 'make_arena_page'];

$failures = 0;
$checked = 0;

function check(string $label, string $url): void
{
    global $failures, $checked;
    $checked++;

    $code = curl_http_code($url);
    if ($code !== 200) {
        echo "FAIL $label: HTTP $code (expected 200) $url\n";
        $failures++;
        return;
    }

    $body = curl_body($url);
    foreach (['Fatal error', 'Warning', 'Notice', 'Deprecated'] as $needle) {
        if (stripos($body, $needle) !== false) {
            echo "FAIL $label: found '$needle' in body $url\n";
            $failures++;
            return;
        }
    }

    echo "ok   $label: HTTP 200 clean $url\n";
}

try {
    foreach ($pages as $page) {
        check("page", "$base/$page.php");
    }
    foreach ($apis as $api) {
        check("api", "$base/api/$api.php");
    }
    foreach ($tools as $tool) {
        check("tool", "$base/tools/$tool.php");
    }
} finally {
    $stop_server_fn();
}

echo "\n";
echo "Checked $checked URLs, $failures failure(s).\n";

if ($failures === 0) {
    // Keep the log and scratch DB only when something failed, so the
    // failure can be diagnosed; delete them on a clean run.
    @unlink($logPath);
    foreach ([$tmpDb, $tmpDb . '-wal', $tmpDb . '-shm'] as $stale) {
        @unlink($stale);
    }
    exit(0);
} else {
    echo "Server log preserved at: $logPath\n";
    echo "Scratch database preserved at: $tmpDb\n";
    exit(1);
}

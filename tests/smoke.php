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

require_once __DIR__ . '/../includes/env.php';

function proxy_header(): array
{
    $secret = (string) (env('CHATAIOPS_PROXY_SECRET') ?? '');
    if ($secret === '') {
        return [];
    }
    return ['X-CHATAI-PROXY: ' . $secret];
}

function curl_http_code(string $url, int $timeout = 30, string $method = 'GET'): int
{
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_NOBODY, $method === 'HEAD');
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, '');
    }
    $headers = proxy_header();
    if ($headers !== []) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    }
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $code;
}

function curl_body(string $url, string $method = 'GET'): string
{
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, '');
    }
    $headers = proxy_header();
    if ($headers !== []) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    }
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
// The built-in server opens its own connection per request. Release this
// bootstrap handle before the parent process later removes the scratch file.
$pdo = null;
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
//
// Each entry is [name, expected status codes]. A 200 is the normal answer;
// the exceptions are endpoints that are deliberately not public over HTTP:
//
//   migrate.php  403 - CLI-only tool (migrate.php:19 refuses non-CLI SAPI)
//   router.php   404 - the router never serves itself (router.php:49)
//   tools/*      404 - server-side directory, blocked by router.php:54
//   api/*        405 - POST-only endpoint, rejects GET (helpers.php:129)
//
// These are asserted, not skipped: the check fails if the endpoint stops
// refusing the way it is designed to.
$pages = [
    'about' => [200], 'agent' => [200], 'agents' => [200], 'battle' => [200],
    'blog' => [200], 'code' => [200], 'compare' => [200], 'copilot' => [200],
    'datasets' => [200], 'direct' => [200], 'document' => [200],
    'explorer' => [200], 'faq' => [200], 'how-it-works' => [200],
    'image-edit' => [200], 'image' => [200], 'index' => [200],
    'leaderboard' => [200], 'migrate' => [403], 'model' => [200],
    'privacy' => [200], 'router' => [404], 'sandbox' => [200],
    'search-arena' => [200], 'search' => [200], 'support' => [200],
    'supporters' => [200], 'terms' => [200], 'video' => [200], 'vision' => [200],
    'webdev' => [200], 'workspace' => [200],
];

// GET-readable endpoints answer 200; POST-only ones answer 405 to a GET;
// the rest answer 400 because they validate their input before the method
// check (a missing battle_id / member_id / token).
$apis = [
    'activity' => [200], 'agent' => [405], 'agent_battle' => [405],
    'analytics' => [405], 'auth' => [405], 'chat' => [405], 'config' => [200],
    'create-order' => [405], 'donation_webhook' => [405], 'feedback' => [400],
    'funding_stats' => [200], 'health' => [200], 'leaderboard' => [200],
    'models' => [200], 'redeem' => [405], 'reveal' => [405], 'rewards' => [400],
    'sandbox' => [405], 'supporter_delete' => [400], 'threads' => [400],
    'upload' => [405], 'verify-payment' => [405], 'vote' => [405],
];

$tools = [
    'api_key_reset' => [404], 'backup_db' => [404], 'bt_refresh' => [404],
    'make_arena_page' => [404],
];

$failures = 0;
$checked = 0;

/**
 * PHP writes diagnostics to the response body as "<Type>: <message>" - e.g.
 * "Notice: Undefined array key \"x\" in /path/file.php on line 12". Matching
 * the bare word "Notice" instead would flag ordinary page copy ("without
 * notice", the .battle-notice CSS class), so the type must be followed by a
 * colon to count as a real diagnostic.
 *
 * The type may be wrapped in markup: with display_errors on, PHP emits
 * "<b>Warning</b>: ..." and "<br />" line breaks, so the tag between the word
 * and the colon has to be tolerated.
 */
function php_diagnostics_in(string $body): array
{
    $found = [];
    $pattern = '/\b(Fatal error|Parse error|Warning|Notice|Deprecated)\b(?:<[^>]*>)*\s*:\s*(?:<[^>]*>)*\s*[^\n]*/i';
    if (preg_match_all($pattern, $body, $m) > 0) {
        foreach ($m[0] as $line) {
            $found[] = trim(strip_tags($line));
        }
    }
    return $found;
}

/**
 * Check one URL against the status it is supposed to return.
 *
 * $expected is a list of acceptable status codes. A protected or POST-only
 * endpoint is expected to answer 401/403/405 to a GET, and that is a PASS -
 * the point of the check is that the endpoint answers the way it is designed
 * to, not that every URL answers 200.
 *
 * @param list<int> $expected Acceptable HTTP status codes.
 */
function check(string $label, string $url, array $expected = [200], string $method = 'GET'): void
{
    global $failures, $checked;
    $checked++;

    $code = curl_http_code($url, 30, $method);
    if (!in_array($code, $expected, true)) {
        echo "FAIL $label: HTTP $code (expected " . implode(' or ', $expected) . ") $url\n";
        $failures++;
        return;
    }

    // A non-200 answer is still a real answer: check it for PHP diagnostics
    // too, so a 403 that leaks a stack trace is caught.
    $body = curl_body($url, $method);
    $diagnostics = php_diagnostics_in($body);
    if ($diagnostics !== []) {
        echo "FAIL $label: PHP diagnostic in body $url\n";
        foreach ($diagnostics as $d) {
            echo "       $d\n";
        }
        $failures++;
        return;
    }

    echo "ok   $label: HTTP $code clean $url\n";
}

try {
    foreach ($pages as $page => $expected) {
        check("page", "$base/$page.php", $expected);
    }
    foreach ($apis as $api => $expected) {
        check("api", "$base/api/$api.php", $expected);
    }
    foreach ($tools as $tool => $expected) {
        check("tool", "$base/tools/$tool.php", $expected);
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

<?php
declare(strict_types=1);

/**
 * chataiopensource - site health check.
 *
 *   php tools/site_health.php             check the site, email on failure
 *   php tools/site_health.php --quiet     never email (log only)
 *   php tools/site_health.php --always    email even when everything passes
 *
 * Checks, in order:
 *   1. The homepage returns 200.
 *   2. The database opens and answers a trivial query.
 *   3. No pending migrations are outstanding.
 *   4. The protected paths are not readable over HTTP: /.env, /database.db,
 *      /schema.sql. A 200 on any of these is a serious problem and is
 *      reported as such.
 *   5. The provider health table has no model stuck in cooldown for a long
 *      time (informational - it does not fail the check).
 *
 * When a check fails, an email is sent to CHATAIOPS_ALERT_EMAIL using the
 * site's own SMTP settings. The email body contains the check results and
 * nothing else - no keys, no .env contents, no database rows.
 *
 * Exit code: 0 when every check passed, 1 when a check failed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "site_health.php is a command line tool.\n";
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/includes/env.php';
require_once $root . '/includes/db.php';
require_once $root . '/includes/mail.php';

$args = array_slice($_SERVER['argv'] ?? [], 1);
$quiet = in_array('--quiet', $args, true);
$always = in_array('--always', $args, true);
foreach ($args as $arg) {
    if (!in_array($arg, ['--quiet', '--always', '--help', '-h'], true)) {
        fwrite(STDERR, "Unknown option: {$arg}\nTry: php tools/site_health.php --help\n");
        exit(2);
    }
}
if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
    echo "Usage: php tools/site_health.php [--quiet] [--always]\n";
    exit(0);
}

$baseUrl = rtrim((string) env('CHATAIOPS_SITE_URL', ''), '/');
if ($baseUrl === '') {
    fwrite(STDERR, "CHATAIOPS_SITE_URL is not set - cannot run the HTTP checks.\n");
    exit(2);
}

$results = [];
$failed = 0;

/**
 * @param string $name
 * @param bool   $ok
 * @param string $detail
 */
function check(string $name, bool $ok, string $detail = ''): void
{
    global $results, $failed;
    $results[] = ['name' => $name, 'ok' => $ok, 'detail' => $detail];
    if (!$ok) {
        $failed++;
    }
    printf("  %-8s %-34s %s\n", $ok ? 'OK' : 'FAIL', $name, $detail);
}

/**
 * @return array{status:int,body:string}
 */
function http_get(string $url): array
{
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => (string) $body];
}

echo "Site health check: {$baseUrl}\n\n";

// 1. homepage
$home = http_get($baseUrl . '/');
check('homepage returns 200', $home['status'] === 200, 'HTTP ' . $home['status']);

// 2. database
try {
    $row = db_row('SELECT COUNT(*) AS n FROM models');
    $count = is_array($row) ? (int) ($row['n'] ?? 0) : -1;
    check('database answers a query', $count >= 0, $count . ' models');
} catch (Throwable $e) {
    check('database answers a query', false, $e->getMessage());
}

// 3. pending migrations
try {
    require_once $root . '/includes/migrate.php';
    $status = migrate_status(db());
    $pending = array_values(array_filter(
        $status,
        static fn (array $r): bool => !$r['applied']
    ));
    $names = array_map(static fn (array $r): string => (string) $r['name'], $pending);
    check('no pending migrations', $pending === [], $pending === [] ? 'all applied' : implode(', ', $names));
} catch (Throwable $e) {
    // A missing ledger means migrations have never run here, which is itself
    // worth reporting rather than ignoring.
    check('no pending migrations', false, 'ledger unreadable: ' . $e->getMessage());
}

// 4. protected paths must not be readable
foreach (['/.env', '/database.db', '/schema.sql'] as $path) {
    $res = http_get($baseUrl . $path);
    if ($res['status'] === 0) {
        // The site is unreachable, so "not readable" is not something this
        // check can actually establish. Reporting OK here would turn a dead
        // site into a green result.
        check('protected ' . $path, false, 'unreachable - could not verify');
        continue;
    }
    $leaked = in_array($res['status'], [200, 206], true);
    check('protected ' . $path, !$leaked, $leaked ? 'READABLE - HTTP ' . $res['status'] : 'HTTP ' . $res['status']);
}

// 5. models stuck in cooldown (informational)
try {
    $stuck = db_all(
        'SELECT m.name, h.opened_at FROM provider_health h
           JOIN models m ON m.id = h.model_id
          WHERE h.opened_at > 0 AND h.opened_at < ?',
        [time() - 3600]
    );
    if ($stuck !== []) {
        $names = array_map(static fn (array $r): string => (string) $r['name'], $stuck);
        printf("  NOTE     %-34s %s\n", 'models in cooldown > 1h', implode(', ', $names));
    }
} catch (Throwable $e) {
    // Informational only.
}

echo "\n" . count($results) . " checks, {$failed} failed.\n";

$shouldMail = !$quiet && ($failed > 0 || $always);
if ($shouldMail) {
    $to = (string) env('CHATAIOPS_ALERT_EMAIL', '');
    if ($to === '') {
        echo "CHATAIOPS_ALERT_EMAIL is not set - cannot send the alert email.\n";
    } else {
        $rows = '';
        foreach ($results as $r) {
            $rows .= '<tr><td>' . ($r['ok'] ? 'OK' : 'FAIL') . '</td><td>'
                . htmlspecialchars($r['name'], ENT_QUOTES) . '</td><td>'
                . htmlspecialchars($r['detail'], ENT_QUOTES) . '</td></tr>';
        }
        $subject = $failed > 0
            ? 'chataiopensource health check FAILED (' . $failed . ' problem(s))'
            : 'chataiopensource health check passed';
        $html = '<html><body>'
            . '<h2>' . htmlspecialchars($subject, ENT_QUOTES) . '</h2>'
            . '<p>Checked ' . htmlspecialchars($baseUrl, ENT_QUOTES) . ' at ' . gmdate('Y-m-d H:i:s') . ' UTC.</p>'
            . '<table border="1" cellpadding="6" cellspacing="0">'
            . '<tr><th>Result</th><th>Check</th><th>Detail</th></tr>' . $rows . '</table>'
            . '</body></html>';
        if (mail_send($to, $subject, $html)) {
            echo "Alert email sent to {$to}.\n";
        } else {
            echo "Could not send the alert email to {$to}.\n";
        }
    }
}

exit($failed > 0 ? 1 : 0);

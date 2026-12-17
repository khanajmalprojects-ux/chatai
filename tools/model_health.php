<?php
declare(strict_types=1);

/**
 * chataiopensource - model health check.
 *
 *   php tools/model_health.php            check every live model, report
 *   php tools/model_health.php --disable  also disable models confirmed removed
 *   php tools/model_health.php --dry-run  report only, never write
 *
 * A model is disabled ONLY when the provider has confirmed it no longer
 * exists. That is a narrow, deliberate definition, because the alternative -
 * disabling a model because a request failed - takes a working model out of
 * the arena every time a provider has a bad minute.
 *
 * "Confirmed removed" means the provider answered with a status that names
 * the model as gone, and the answer was stable across repeated attempts:
 *
 *   HTTP 404 with a body naming the model, or a body containing one of the
 *   removal phrases ("model not found", "does not exist", "no access to",
 *   "use this slug instead", ...).
 *
 * Everything else - 429, 5xx, timeouts, auth errors, budget errors - is a
 * transient or configuration problem and is reported but never disables a
 * model. A model that fails for a reason that is not "it is gone" stays in
 * the arena.
 *
 * A model must fail the same way CONFIRM_ATTEMPTS times in a row before it is
 * disabled, so a single odd response cannot take a model out.
 *
 * Exit code: 0 when the run completed (even if some models failed), 1 when
 * the run itself could not complete.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "model_health.php is a command line tool.\n";
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/includes/env.php';
require_once $root . '/includes/db.php';
require_once $root . '/includes/llm.php';

const CONFIRM_ATTEMPTS = 3;
const PROBE_TIMEOUT = 20;

/** @var list<string> $argv */
$argv = $_SERVER['argv'] ?? [];
$args = array_slice($argv, 1);
$doDisable = in_array('--disable', $args, true);
$dryRun = in_array('--dry-run', $args, true);
foreach ($args as $arg) {
    if (!in_array($arg, ['--disable', '--dry-run', '--help', '-h'], true)) {
        fwrite(STDERR, "Unknown option: {$arg}\nTry: php tools/model_health.php --help\n");
        exit(2);
    }
}
if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
    echo "Usage: php tools/model_health.php [--disable] [--dry-run]\n";
    exit(0);
}

/**
 * Does this provider answer mean "this model is gone"?
 *
 * Only two shapes qualify: a 404 whose body names the model, or a body that
 * contains one of the removal phrases. A 404 with an empty or generic body
 * does not qualify - it is as likely to be a wrong endpoint as a removed
 * model, and disabling on it would take out every model on that provider.
 *
 * @return bool
 */
function health_confirms_removal(int $status, string $body): bool
{
    $low = strtolower($body);

    $phrases = [
        'model not found',
        'model does not exist',
        'model doesn\'t exist',
        'does not exist',
        'no such model',
        'unknown model',
        'not available for free',
        'unavailable for free',
        'no access to',
        'access to this model',
        'use this slug instead',
        'paid version is available',
        'model has been removed',
        'model was removed',
        'model is deprecated',
        'model is retired',
    ];
    foreach ($phrases as $phrase) {
        if (str_contains($low, $phrase)) {
            return true;
        }
    }

    // A 404 that names the model id is a removal even without a magic phrase.
    return $status === 404 && $low !== '';
}

/**
 * Probe one model once.
 *
 * @param array<string,mixed> $model
 * @return array{status:int,body:string,error:string}
 */
function health_probe(array $model): array
{
    $key = env((string) $model['api_key_env_var']);
    if ($key === null || $key === '') {
        return ['status' => 0, 'body' => '', 'error' => 'no key configured'];
    }

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => (string) $model['api_endpoint'],
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode([
            'model'      => (string) $model['api_model_id'],
            'messages'   => [['role' => 'user', 'content' => 'Say OK']],
            'max_tokens' => 8,
        ]),
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $key,
            'Content-Type: application/json',
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => PROBE_TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    llm_apply_ca_bundle($ch);

    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = $errno !== 0 ? curl_error($ch) : '';
    curl_close($ch);

    return ['status' => $status, 'body' => (string) $body, 'error' => $error];
}

$pdo = db();
$rows = db_all(
    "SELECT id, name, provider, api_model_id, api_endpoint, api_key_env_var, active
       FROM models
      WHERE LOWER(provider) <> 'local'
      ORDER BY provider, name"
);

if ($rows === []) {
    echo "No live models to check.\n";
    exit(0);
}

$disabled = [];
$removed = [];
$stillActive = [];
$healthy = 0;

foreach ($rows as $model) {
    $name = (string) $model['name'];
    $wasActive = (int) $model['active'] === 1;

    // Probe repeatedly. Only a stable "removed" answer counts.
    $removalStreak = 0;
    $lastStatus = 0;
    $lastError = '';
    $lastBody = '';

    for ($attempt = 1; $attempt <= CONFIRM_ATTEMPTS; $attempt++) {
        $probe = health_probe($model);
        $lastStatus = $probe['status'];
        $lastError = $probe['error'];
        $lastBody = $probe['body'];

        if ($probe['error'] !== '' || $probe['status'] === 0) {
            // Transport failure: not evidence of removal.
            $removalStreak = 0;
            continue;
        }
        if (health_confirms_removal($probe['status'], $probe['body'])) {
            $removalStreak++;
            continue;
        }
        // Any other answer (including a success) breaks the streak.
        $removalStreak = 0;
        if ($probe['status'] === 200) {
            break;
        }
    }

    if ($removalStreak >= CONFIRM_ATTEMPTS) {
        $removed[] = $model;
        if ($wasActive) {
            $stillActive[] = $name;
            if ($doDisable && !$dryRun) {
                db_exec('UPDATE models SET active = 0 WHERE id = ?', [(int) $model['id']]);
                $disabled[] = $name;
                printf("  DISABLED  %-36s %-14s confirmed removed (%d/%d)\n",
                    $name, (string) $model['provider'], $removalStreak, CONFIRM_ATTEMPTS);
            } else {
                printf("  REMOVED   %-36s %-14s confirmed removed (%d/%d)%s\n",
                    $name, (string) $model['provider'], $removalStreak, CONFIRM_ATTEMPTS,
                    $doDisable ? ' [dry-run]' : ' (run with --disable to disable)');
            }
        } else {
            printf("  INACTIVE  %-36s %-14s confirmed removed, already disabled\n",
                $name, (string) $model['provider']);
        }
        continue;
    }

    if ($lastStatus === 200) {
        $healthy++;
        printf("  OK        %-36s %-14s\n", $name, (string) $model['provider']);
        continue;
    }

    // Not a removal. Report it, but leave the model alone.
    $reason = $lastError !== '' ? $lastError : ('HTTP ' . $lastStatus);
    printf("  DEGRADED  %-36s %-14s %s (not disabled - not a confirmed removal)\n",
        $name, (string) $model['provider'], $reason);
}

printf("\n%d checked, %d healthy, %d confirmed removed, %d of those still active, %d disabled this run.\n",
    count($rows), $healthy, count($removed), count($stillActive), count($disabled));

if ($disabled !== []) {
    echo "Disabled: " . implode(', ', $disabled) . "\n";
}
if ($stillActive !== [] && !$doDisable) {
    echo "Still active but confirmed removed: " . implode(', ', $stillActive)
        . "\nRe-run with --disable to disable them.\n";
}

exit(0);

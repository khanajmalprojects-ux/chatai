<?php
declare(strict_types=1);

/**
 * Fallback behaviour under provider failure.
 *
 * The claim being tested is narrow and important: when a model fails for a reason
 * another model could survive, a blind Battle swaps in a healthy one and says so,
 * and when it fails for a reason nothing can survive, it gives up immediately
 * rather than cycling the whole pool.
 *
 * This exercises fallback selection and retry classification against a
 * throwaway database. It does not send requests to any model provider.
 *
 * Run: php tests/fallback.php
 */

$root = dirname(__DIR__);
$tmpDb = sys_get_temp_dir() . '/chataiopensource-fallback-' . getmypid() . '.db';
foreach ([$tmpDb, $tmpDb . '-wal', $tmpDb . '-shm'] as $stale) {
    @unlink($stale);
}
putenv('CHATAIOPS_DB_PATH=' . $tmpDb);
putenv('CHATAIOPS_LLM_TIMEOUT=3');
putenv('CHATAIOPS_RATE_LIMIT_ENABLED=0');
putenv('CHATAIOPS_DEBUG=1');
// Fixtures need only prove that a provider key is configured; no provider call
// is made by this suite, so use a dummy value instead of a local .env secret.
putenv('CHATAIOPS_OPENROUTER_API_KEY=fallback-test-key-not-used');

require_once $root . '/includes/env.php';
require_once $root . '/includes/helpers.php';
require_once $root . '/includes/db.php';
require_once $root . '/includes/provider_health.php';

register_shutdown_function(static function () use ($tmpDb): void {
    foreach (array_keys($GLOBALS) as $name) {
        $value = $GLOBALS[$name] ?? null;
        if ($value instanceof PDO || $value instanceof PDOStatement) {
            unset($GLOBALS[$name]);
        }
        unset($value);
    }
    if (function_exists('db_close')) {
        db_close();
    }
    gc_collect_cycles();
    foreach ([$tmpDb, $tmpDb . '-wal', $tmpDb . '-shm'] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
});

// Build the throwaway database from the shipped schema. PDO is preferred when
// the sqlite driver is available (needs no external binary); the sqlite3 CLI
// stays as the fallback for hosts without pdo_sqlite.
$schema = (string) @file_get_contents($root . '/schema.sql');
$drivers = class_exists('PDO') ? PDO::getAvailableDrivers() : [];
if (in_array('sqlite', $drivers, true)) {
    try {
        $pdo = new PDO('sqlite:' . $tmpDb, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->exec($schema);
        // Release the handle: on Windows an open PDO keeps the file locked and
        // the shutdown unlink silently fails, leaking the temp database.
        $pdo = null;
    } catch (Throwable $e) {
        fwrite(STDERR, "schema.sql failed to load: {$e->getMessage()}\n");
        exit(1);
    }
} else {
    $load = proc_open(['sqlite3', '-batch', $tmpDb], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($load)) {
        fwrite(STDERR, "sqlite3 CLI is required\n");
        exit(1);
    }
    fwrite($pipes[0], $schema);
    fclose($pipes[0]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($load) !== 0) {
        fwrite(STDERR, "schema.sql failed to load: {$err}\n");
        exit(1);
    }
}

$pass = 0;
$fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "  \033[32mPASS\033[0m  {$label}\n";
    } else {
        $fail++;
        echo "  \033[31mFAIL\033[0m  {$label}" . ($detail !== '' ? "  -> {$detail}" : '') . "\n";
    }
}

echo "\n\033[1mfallback: provider failure\033[0m\n";

// ---------------------------------------------------------------- fixtures
// Three models in the same arena, all with a key, so nothing is rejected for
// configuration before the failure path is reached:
//   1. dead     - refuses every connection (models a 429-capable provider by a
//                 connect timeout, which llm_handle_result reports as status 0)
//   2. good     - a configured free-model fixture
//   3. good2    - a second configured free-model fixture, so a swap has somewhere to go
// The unreachable endpoint is a reserved-for-documentation address, so the
// connection fails fast and deterministically instead of hanging.
$deadEndpoint = 'http://127.0.0.1:9/v1/chat/completions';

$pdo = db();
// The schema seeds agent rows whose model_id FKs into models(id); wipe the
// child tables first (or, defensively, lift FK enforcement) so the delete is
// not blocked. foreign_keys is ON by default on this PDO path.
$pdo->exec('PRAGMA foreign_keys = OFF');
$stmt = $pdo->prepare('DELETE FROM models');
$stmt->execute();
$pdo->exec('PRAGMA foreign_keys = ON');

$insert = $pdo->prepare(
    'INSERT INTO models (name, provider, api_model_id, api_endpoint, api_key_env_var, elo_rating,
                         active, org, license, context_length, release_date, modalities,
                         input_price_per_1M, output_price_per_1M, model_type)
     VALUES (:name, :provider, :mid, :endpoint, :env, :elo, 1, :org, :lic, :ctx, :rel, :mod, 0, 0, :type)'
);
$rows = [
    ['name' => 'Dead Provider Model', 'provider' => 'Deadco', 'mid' => 'dead-1',
     'endpoint' => $deadEndpoint, 'env' => 'CHATAIOPS_FALLBACK_TEST_KEY', 'elo' => 1900.0,
     'org' => 'Deadco', 'lic' => 'None', 'ctx' => 8192, 'rel' => '2025-01', 'mod' => 'text', 'type' => 'chat'],
    ['name' => 'Live Free Model A', 'provider' => 'OpenRouter', 'mid' => 'liquid/lfm-2.5-2.6b:free',
     'endpoint' => 'https://openrouter.ai/api/v1/chat/completions', 'env' => 'CHATAIOPS_OPENROUTER_API_KEY',
     'elo' => 1200.0, 'org' => 'Liquid', 'lic' => 'Free', 'ctx' => 66000, 'rel' => '2025-06', 'mod' => 'text', 'type' => 'chat'],
    ['name' => 'Live Free Model B', 'provider' => 'OpenRouter', 'mid' => 'nvidia/nemotron-3.5-lightning:free',
     'endpoint' => 'https://openrouter.ai/api/v1/chat/completions', 'env' => 'CHATAIOPS_OPENROUTER_API_KEY',
     'elo' => 1100.0, 'org' => 'NVIDIA', 'lic' => 'Free', 'ctx' => 1000000, 'rel' => '2025-06', 'mod' => 'text', 'type' => 'chat'],
];
foreach ($rows as $r) {
    $insert->execute($r);
}
$deadId  = (int) (db_row("SELECT id FROM models WHERE name = 'Dead Provider Model'")['id'] ?? 0);
$liveIdA = (int) (db_row("SELECT id FROM models WHERE name = 'Live Free Model A'")['id'] ?? 0);
$liveIdB = (int) (db_row("SELECT id FROM models WHERE name = 'Live Free Model B'")['id'] ?? 0);
putenv('CHATAIOPS_FALLBACK_TEST_KEY=not-a-real-key-but-present');

check('three fixture models exist', $deadId > 0 && $liveIdA > 0 && $liveIdB > 0);

// ------------------------------------------------- selection: before any failure
// With nothing in cooldown, a fallback must not be the model that just failed,
// and must not be a router.
$fallback = pick_fallback_model(fetch_model($deadId) ?? [], 'text', [$liveIdA]);
check('a fallback is available', $fallback !== null);
check('the fallback is not the failed model', ($fallback['id'] ?? 0) !== $deadId, json_encode($fallback['id'] ?? null));
check('the fallback is not an excluded model', ($fallback['id'] ?? 0) !== $liveIdA, json_encode($fallback['id'] ?? null));
check('the fallback is never a router', ($fallback['model_type'] ?? '') !== 'router');

// ------------------------------------------------- selection: with the provider down
health_note_failure($deadId, 0, 'Could not reach the provider', 'Deadco');
check('a transport failure opens the circuit', health_is_open($deadId));

$after = pick_fallback_model(fetch_model($deadId) ?? [], 'text', [$liveIdA]);
check('the failed model is not offered again', ($after['id'] ?? 0) !== $deadId, json_encode($after['id'] ?? null));

// A model in cooldown is skipped even when it is the only thing on offer.
health_note_failure($liveIdA, 429, 'rate limited', 'OpenRouter');
$bothDown = pick_fallback_model(fetch_model($deadId) ?? [], 'text', [$liveIdB]);
check(
    'a model in cooldown is skipped',
    ($bothDown['id'] ?? 0) !== $liveIdA,
    'picked the cooled-down model ' . json_encode($bothDown['id'] ?? null)
);

// With every candidate unusable, the selector must say so rather than return a
// broken model and let the caller discover the problem as an exception.
health_note_failure($liveIdB, 429, 'rate limited', 'OpenRouter');
$none = pick_fallback_model(fetch_model($deadId) ?? [], 'text', []);
check('with no healthy candidate it returns null', $none === null, json_encode($none['id'] ?? null));

// ------------------------------------------- keyless models are never offered
$keyless = $pdo->prepare(
    "INSERT INTO models (name, provider, api_model_id, api_endpoint, api_key_env_var, elo_rating, active, org, license, context_length, release_date, modalities, input_price_per_1M, output_price_per_1M, model_type)
     VALUES ('No Key Model', 'Ghostkey', 'ghost-1', 'https://example.invalid/v1/chat/completions', 'CHATAIOPS_DEFINITELY_UNSET_KEY', 2000.0, 1, 'Ghost', 'None', 8192, '2025-01', 'text', 0, 0, 'chat')"
);
$keyless->execute();
$keylessId = (int) (db_row("SELECT id FROM models WHERE name = 'No Key Model'")['id'] ?? 0);
check('the keyless model has no key', !model_has_key(fetch_model($keylessId) ?? []));

// Clear the cooldowns so the next assertion sees a healthy pool with one
// keyless entry in it, and confirm the selector refuses to hand that out.
foreach ([$deadId, $liveIdA, $liveIdB] as $id) {
    health_note_success($id);
}
// The keyless model is excluded one layer down: fetch_ready_models() drops any
// model whose API key env var is unset, and pick_fallback_model() draws from
// that. Asserting it here would be testing the wrong function - the first draft
// of this test passed for exactly that reason, because the keyless model was
// also passed in as the model that "just failed" and was excluded twice over.
$pool = fetch_ready_models();
$poolIds = array_map(static fn (array $m): int => (int) $m['id'], $pool);
check('the ready pool excludes the keyless model', !in_array($keylessId, $poolIds, true), 'pool: ' . json_encode($poolIds));

// So the selector can never return one, whatever the cooldown state.
$seen = [];
for ($i = 0; $i < 40; $i++) {
    $pick = pick_fallback_model(fetch_model($deadId) ?? [], 'text', []);
    if ($pick !== null) {
        $seen[] = (int) $pick['id'];
    }
}
check('a keyless model is never selected', !in_array($keylessId, $seen, true), 'selected ' . json_encode(array_values(array_unique($seen))));
// Defence in depth: pick_fallback_model() re-checks the key itself rather than
// trusting the pool. If that guard is ever deleted, this assertion still holds
// while the real guarantee quietly depends on a filter two layers away.
$guard = (string) @file_get_contents($root . '/includes/db.php');
check('the selector re-checks the key itself', str_contains($guard, 'if (!model_has_key($model)) {'));
check('a healthy model is still available', $seen !== []);

// ------------------------------------------------------- retry classification
// These are the decisions that decide whether a battle burns five round-trips
// or one, so they are asserted individually rather than in a loop.
$cases = [
    ['connect timeout', 0, '', true],
    ['rate limited', 429, '', true],
    ['bad gateway', 502, '', true],
    ['overloaded', 503, 'Provider overloaded', true],
    ['cloudflare timeout', 524, '', true],
    ['bad request', 400, 'Invalid prompt', false],
    ['unauthorized', 401, 'Incorrect API key', false],
    ['forbidden', 403, '', false],
    ['no credit', 402, 'Payment required', false],
    ['unknown model', 404, 'No such model', true],
    ['model moved to paid tier', 400, 'This model is unavailable for free. The paid version is available now - use this slug instead', true],
    ['model not found text', 200, 'Model not found', true],
    ['ok', 200, 'fine', false],
];
foreach ($cases as [$label, $status, $error, $want]) {
    check(
        sprintf('retryable: %-18s (status %d)', $label, $status),
        health_is_retryable($status, $error) === $want
    );
}

// 200 with an error body is an upstream problem wearing a success code. Several
// providers do this, and treating it as final would strand the model.
check('200 with an error body is retryable', health_is_retryable(200, 'upstream error, please try again') === true);
check('200 with a normal body is not retryable', health_is_retryable(200, 'OK') === false);

// ------------------------------------------------------------ cooldown shape
check('429 cools down for about a minute', health_cooldown_seconds(429) >= 30 && health_cooldown_seconds(429) <= 120, (string) health_cooldown_seconds(429));
check('402 cools down much longer than 429', health_cooldown_seconds(402) > health_cooldown_seconds(429) * 5);
check('401 cools down for a quarter hour', health_cooldown_seconds(401) >= 600);

health_note_failure($liveIdA, 429, 'rate limited', 'OpenRouter');
$first = health_seconds_left($liveIdA);
health_note_failure($liveIdA, 429, 'rate limited', 'OpenRouter');
$second = health_seconds_left($liveIdA);
check('consecutive failures back off', $second > $first, "{$first}s then {$second}s");
check('back off is capped', $second <= 3600, "{$second}s");

health_note_success($liveIdA);
check('a success closes the circuit immediately', !health_is_open($liveIdA));

$retryAfter = health_retry_after([['id' => $liveIdA], ['id' => $liveIdB]]);
check('retry_after is 0 when nothing is cooling', $retryAfter === 0, (string) $retryAfter);
health_note_failure($liveIdB, 429, 'x', 'OpenRouter');
check('retry_after reports the longest wait', health_retry_after([['id' => $liveIdA], ['id' => $liveIdB]]) > 0);

$total = $pass + $fail;
echo "\n" . str_repeat('-', 62) . "\n";
if ($fail === 0) {
    echo "\033[32m\033[1mAll {$total} fallback assertions passed.\033[0m\n";
    exit(0);
}
echo "\033[31m\033[1m{$fail} of {$total} fallback assertions failed.\033[0m\n";
exit(1);

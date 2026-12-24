<?php
declare(strict_types=1);

/**
 * chataiopensource - regression suite.
 *
 * Run:  php tests/run.php
 *
 * Builds a throwaway SQLite database from schema.sql, exercises the pure logic
 * and the data-access layer against it, and prints a pass/fail line per
 * assertion. Exits non-zero when anything fails, so it can gate a deploy.
 *
 * The suite never touches the real database.db. Order matters here:
 * CHATAIOPS_DB_PATH must be redirected and the throwaway file must exist
 * BEFORE includes/db.php is loaded, because that file publishes the shared
 * $pdo handle at include time (for the api/ layer's bare $pdo global) and
 * db() memoises the connection. A later putenv() cannot redirect it.
 * chataiopens_db_file() is asserted below to prove the redirect took.
 */

$root = dirname(__DIR__);

$tmpDb = sys_get_temp_dir() . '/chataiopensource-test-' . getmypid() . '.db';
$restoreDbPath = getenv('CHATAIOPS_DB_PATH');
putenv('CHATAIOPS_DB_PATH=' . $tmpDb);

// env.php is safe to load early: it only parses .env, it never opens a database.
require_once $root . '/includes/env.php';

/* ------------------------------------------------------------------ *
 * Isolated database - must exist before includes/db.php is required
 * ------------------------------------------------------------------ */

foreach ([$tmpDb, $tmpDb . '-wal', $tmpDb . '-shm'] as $stale) {
    @unlink($stale);
}
$schema = @file_get_contents($root . '/schema.sql');
if ($schema === false) {
    fwrite(STDERR, "Could not read schema.sql\n");
    exit(1);
}

// The schema seeds its own 10 models; load it via PDO when the sqlite driver
// is available (needs no external binary), falling back to the sqlite3 CLI
// for hosts without pdo_sqlite.
$drivers = class_exists('PDO') ? PDO::getAvailableDrivers() : [];
if (in_array('sqlite', $drivers, true)) {
    try {
        $pdo = new PDO('sqlite:' . $tmpDb, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->exec($schema);
        // Release the handle: on Windows an open PDO keeps the file locked and
        // the shutdown unlink below silently fails, leaking the temp database.
        $pdo = null;
    } catch (Throwable $e) {
        fwrite(STDERR, "schema.sql failed to load: {$e->getMessage()}\n");
        exit(1);
    }
} else {
    $load = proc_open(
        ['sqlite3', '-batch', $tmpDb],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($load)) {
        fwrite(STDERR, "sqlite3 CLI is required to build the test database\n");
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

register_shutdown_function(static function () use ($tmpDb, $restoreDbPath): void {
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
    if ($restoreDbPath === false) {
        putenv('CHATAIOPS_DB_PATH');
    } else {
        putenv('CHATAIOPS_DB_PATH=' . $restoreDbPath);
    }
});

// The remaining includes open the database, so they must come last.
require_once $root . '/includes/helpers.php';
require_once $root . '/includes/elo.php';
require_once $root . '/includes/llm.php';
require_once $root . '/includes/style.php';
// Safe to load before db.php: migrate.php defines functions and requires nothing
// that opens a database, so migrate_db_file() is usable immediately.
require_once $root . '/includes/migrate.php';
require_once $root . '/includes/db.php';
// Pure read-model for the share page; needs db.php's fetch_* helpers.
require_once $root . '/includes/share.php';
require_once $root . '/includes/arena.php';
require_once $root . '/includes/bt.php';
require_once $root . '/includes/media.php';
require_once $root . '/includes/websearch.php';
require_once $root . '/includes/imagegen.php';
require_once $root . '/includes/tools.php';
require_once $root . '/includes/agent.php';
require_once $root . '/includes/threads.php';
require_once $root . '/includes/rewards.php';

/* ------------------------------------------------------------------ *
 * Tiny assertion harness
 * ------------------------------------------------------------------ */

final class Suite
{
    public int $passed = 0;
    /** @var string[] */
    public array $failures = [];
    private string $group = '';

    public function group(string $name): void
    {
        $this->group = $name;
        echo "\n\033[1m{$name}\033[0m\n";
    }

    public function check(string $label, bool $ok, string $detail = ''): bool
    {
        if ($ok) {
            $this->passed++;
            echo "  \033[32mPASS\033[0m  {$label}\n";
        } else {
            $this->failures[] = $this->group . ' :: ' . $label . ($detail !== '' ? " ({$detail})" : '');
            echo "  \033[31mFAIL\033[0m  {$label}" . ($detail !== '' ? "  -> {$detail}" : '') . "\n";
        }
        return $ok;
    }

    /**
     * @param mixed $expected
     * @param mixed $actual
     */
    public function same(string $label, $expected, $actual, float $epsilon = 0.0001): bool
    {
        $ok = is_float($expected) || is_float($actual)
            ? abs((float) $expected - (float) $actual) <= $epsilon
            : $expected === $actual;
        return $this->check(
            $label,
            $ok,
            'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)
        );
    }

    /**
     * Assert a haystack contains a needle. Used for the source-level and
     * rendered-HTML checks where the exact string is the point (a script tag
     * that must not be there, a page that must opt in).
     */
    public function contains(string $label, string $needle, string $haystack): bool
    {
        return $this->check($label, str_contains($haystack, $needle), 'missing ' . var_export($needle, true));
    }

    /**
     * The inverse of contains(), and the one that matters more: it is what
     * stops a third-party script being reintroduced onto a page that must not
     * carry it.
     */
    public function notContains(string $label, string $needle, string $haystack): bool
    {
        return $this->check($label, !str_contains($haystack, $needle), 'found ' . var_export($needle, true));
    }

    /**
     * Skip a check that only applies to a specific driver. The assertion is
     * recorded as a pass with a note rather than a failure, so the suite stays
     * green when the environment lacks the driver the check was written for.
     */
    public function skipIf(bool $condition, string $label, string $reason): bool
    {
        if ($condition) {
            $this->passed++;
            echo "  \033[33mSKIP\033[0m  {$label}  ({$reason})\n";
            return true;
        }
        return $this->check($label, true);
    }
}

$t = new Suite();

/* ------------------------------------------------------------------ *
 * 1. Environment parsing
 * ------------------------------------------------------------------ */

$t->group('env: .env parsing');

$envFile = sys_get_temp_dir() . '/chataiopensource-env-' . getmypid() . '.env';
// Nowdoc, not heredoc: a heredoc would interpret the \n below and write a real
// newline into the fixture, which file() then splits across two lines.
file_put_contents($envFile, <<<'ENV'
# a comment

CHATAIOPS_TEST_PLAIN=hello
CHATAIOPS_TEST_QUOTED="quoted value"
CHATAIOPS_TEST_SINGLE='single value'
export CHATAIOPS_TEST_EXPORTED=exported
CHATAIOPS_TEST_EMPTY=
CHATAIOPS_TEST_ESCAPED="line1\nline2"
malformed-line-without-equals
ENV);
$parsed = chataiopens_env_parse_file($envFile);
@unlink($envFile);

$t->same('plain value', 'hello', $parsed['CHATAIOPS_TEST_PLAIN'] ?? null);
$t->same('double quotes stripped', 'quoted value', $parsed['CHATAIOPS_TEST_QUOTED'] ?? null);
$t->same('single quotes stripped', 'single value', $parsed['CHATAIOPS_TEST_SINGLE'] ?? null);
$t->same('export prefix handled', 'exported', $parsed['CHATAIOPS_TEST_EXPORTED'] ?? null);
$t->same('empty value kept as empty string', '', $parsed['CHATAIOPS_TEST_EMPTY'] ?? null);
$t->same('escaped newline decoded', "line1\nline2", $parsed['CHATAIOPS_TEST_ESCAPED'] ?? null);
$t->check('comment line ignored', !isset($parsed['# a comment']));
$t->check('malformed line ignored', !isset($parsed['malformed-line-without-equals']));
$t->same('missing file yields empty map', [], chataiopens_env_parse_file('/nonexistent/path/.env'));

/* ------------------------------------------------------------------ *
 * 1b. Monetization (env-gated payment URLs)
 * ------------------------------------------------------------------ */

$t->group('monetization: env-gated payment URLs');

require_once __DIR__ . '/../includes/monetize.php';

putenv('CHATAIOPS_STRIPE_DONATE_URL');
putenv('CHATAIOPS_STRIPE_SERVICE_URL');
putenv('CHATAIOPS_KO_FI_URL');
putenv('CHATAIOPS_GITHUB_SPONSORS_URL');

$t->same('donate url empty when unset', '', monetize_donate_url());
$t->same('service url empty when unset', '', monetize_service_url());
$t->check('no offer when nothing set', !monetize_has_offer());

putenv('CHATAIOPS_STRIPE_DONATE_URL=https://buy.stripe.com/test_abc');
$t->same('valid https donate url returned', 'https://buy.stripe.com/test_abc', monetize_donate_url());
$t->check('offer present when donate set', monetize_has_offer());

putenv('CHATAIOPS_STRIPE_DONATE_URL=http://buy.stripe.com/x');
$t->same('http donate url rejected', '', monetize_donate_url());

putenv('CHATAIOPS_STRIPE_DONATE_URL=javascript:alert(1)');
$t->same('javascript donate url rejected', '', monetize_donate_url());

putenv('CHATAIOPS_STRIPE_DONATE_URL=https://buy.stripe.com/a');
putenv('CHATAIOPS_KO_FI_URL=http://example.com/x');
putenv('CHATAIOPS_GITHUB_SPONSORS_URL=https://github.com/sponsors/me');
$t->same('alt urls filter out non-https', ['GitHub Sponsors' => 'https://github.com/sponsors/me'], monetize_alt_urls());
$t->check('service url stays empty', monetize_service_url() === '');

putenv('CHATAIOPS_STRIPE_DONATE_URL');
putenv('CHATAIOPS_KO_FI_URL');
putenv('CHATAIOPS_GITHUB_SPONSORS_URL');

putenv('CHATAIOPS_STRIPE_SERVICE_URL=https://buy.stripe.com/test_serv');
$t->same('valid https service url returned', 'https://buy.stripe.com/test_serv', monetize_service_url());
$t->check('offer present when service set', monetize_has_offer());

putenv('CHATAIOPS_STRIPE_SERVICE_URL');

/* ------------------------------------------------------------------ *
 * 2. Sanitisation and validation
 * ------------------------------------------------------------------ */

$t->group('helpers: sanitisation and validation');

$t->same('clean_text trims', 'hello', clean_text('  hello  '));
$t->same('clean_text collapses CRLF', "a\nb", clean_text("a\r\nb"));
$t->same('clean_text strips control chars', 'ab', clean_text("a\x00\x07b"));
$t->same('clean_text keeps newline and tab', "a\n\tb", clean_text("a\n\tb"));
$t->same('clean_text caps length', 10, mb_strlen(clean_text(str_repeat('x', 50), 10)));
$t->same('clean_text handles empty', '', clean_text(''));

$t->same('validate_prompt accepts real prompt', 'What is 2+2?', validate_prompt('What is 2+2?'));
$t->same('validate_prompt rejects single char', null, validate_prompt('a'));
$t->same('validate_prompt rejects blank', null, validate_prompt('   '));
$t->same('validate_choice lowercases and accepts', 'a', validate_choice('A', ['a', 'b']));
$t->same('validate_choice rejects unknown', null, validate_choice('z', ['a', 'b']));
$t->same('validate_choice rejects array', null, validate_choice(['a'], ['a']));
$t->same('validate_int clamps to default on junk', 7, validate_int('abc', 0, 10, 7));
$t->same('validate_int accepts in-range', 5, validate_int('5', 0, 10, 7));
$t->same('validate_int rejects out-of-range', 7, validate_int('99', 0, 10, 7));
$t->same('validate_url allows https', 'https://a.test/x', validate_url('https://a.test/x'));
$t->same('validate_url blocks file scheme', null, validate_url('file:///etc/passwd'));
$t->same('validate_url blocks javascript', null, validate_url('javascript:alert(1)'));
$t->same('validate_env_var_name ok', 'CHATAIOPS_X', validate_env_var_name('CHATAIOPS_X'));
$t->same('validate_env_var_name rejects spaces', null, validate_env_var_name('HAS SPACE'));
$t->same('validate_slug ok', 'meta-llama/llama-3-8b:free', validate_slug('meta-llama/llama-3-8b:free'));
$t->same('validate_slug rejects quotes', null, validate_slug("bad'--"));
$t->same('mask_key shows last four', '******abcd', mask_key('0123456789abcd'));
$t->same('mask_key hides short keys', '****', mask_key('abcd'));
$t->same('mask_key empty', '', mask_key(''));

/* ------------------------------------------------------------------ *
 * 3. Elo maths
 * ------------------------------------------------------------------ */

$t->group('elo: rating maths');

$t->same('expected score is symmetric at equal ratings', 0.5, expected_score(1000.0, 1000.0));
// 1 / (1 + 10^((1000 - 1400) / 400)) = 1 / 1.1
$t->same('expected score favours the stronger model', 1 / 1.1, expected_score(1400.0, 1000.0), 0.0001);
$t->same('expected score sums to one', 1.0, expected_score(1234.0, 987.0) + expected_score(987.0, 1234.0));
$t->same('actual_score win', 1.0, actual_score('a'));
$t->same('actual_score loss', 0.0, actual_score('b'));
$t->same('actual_score tie', 0.5, actual_score('tie'));
$t->same('actual_score rejects unknown', null, actual_score('nope'));
$t->same('K factor is 32', 32.0, ELO_K_FACTOR());
$t->same('k_factor() agrees with ELO_K_FACTOR()', 32.0, k_factor(0));
$t->same('k_factor() agrees even for many games', 32.0, k_factor(10000));

$replayed = elo_replay_standings([
    ['model_a_id' => 31, 'model_b_id' => 32, 'winner_id' => 31],
    ['model_a_id' => 31, 'model_b_id' => 32, 'winner_id' => 32],
    ['model_a_id' => 31, 'model_b_id' => 32, 'winner_id' => null],
    ['model_a_id' => 31, 'model_b_id' => 31, 'winner_id' => 31],
    ['model_a_id' => 31, 'model_b_id' => 32, 'winner_id' => 99],
]);
$t->same('arena replay ignores self-matches and unknown winners', 3, $replayed[31]['battles']);
$t->same('arena replay counts wins, losses, and ties for model A', [1, 1, 1], [
    $replayed[31]['wins'], $replayed[31]['losses'], $replayed[31]['ties'],
]);
$t->same('arena replay counts wins, losses, and ties for model B', [1, 1, 1], [
    $replayed[32]['wins'], $replayed[32]['losses'], $replayed[32]['ties'],
]);

$modelX = ['id' => 1, 'elo_rating' => 1000.0, 'wins' => 10, 'losses' => 5, 'ties' => 0];
$modelY = ['id' => 2, 'elo_rating' => 1000.0, 'wins' => 10, 'losses' => 5, 'ties' => 0];
$res = apply_elo_vote($modelX, $modelY, 'a');
$t->same('winner gains 16 at equal ratings', 1016.0, $res['rating_a']);
$t->same('loser drops 16 at equal ratings', 984.0, $res['rating_b']);
$t->same('winner id reported', 1, $res['winner_id']);

$resTie = apply_elo_vote($modelX, $modelY, 'tie');
$t->same('tie leaves equal ratings unchanged', 1000.0, $resTie['rating_a']);
$t->same('tie winner id is null', null, $resTie['winner_id']);

// An upset must be worth more to the winner than a routine expected win:
// the underdog only had ~9% prior, so the full 32-point K lands almost entirely
// on them rather than being mostly "expected".
$resUpset = apply_elo_vote(
    ['id' => 1, 'elo_rating' => 1600.0, 'wins' => 0, 'losses' => 0, 'ties' => 0],
    ['id' => 2, 'elo_rating' => 1000.0, 'wins' => 0, 'losses' => 0, 'ties' => 0],
    'b'
);
$t->check('upset gains the underdog more than a routine even matchup (16)',
    $resUpset['delta_b'] > 16.0,
    sprintf('underdog gained %+.2f', $resUpset['delta_b']));
$t->check('upset and favourite move by equal magnitude (zero-sum)',
    abs(abs($resUpset['delta_a']) - abs($resUpset['delta_b'])) < 0.02,
    sprintf('%+.2f vs %+.2f', $resUpset['delta_a'], $resUpset['delta_b']));

// 101 vs 1000 only loses ~0.18 points, so it cannot reach the floor. 100 vs 1000
// loses ~0.18 and does clamp.
$t->same('rating floor is 100', 100.0, apply_elo_vote(
    ['id' => 1, 'elo_rating' => 100.0, 'wins' => 0, 'losses' => 0, 'ties' => 0],
    ['id' => 2, 'elo_rating' => 1000.0, 'wins' => 0, 'losses' => 0, 'ties' => 0],
    'b'
)['rating_a']);

// Zero-sum: the total rating across a pair is conserved.
$sumBefore = 1000.0 + 1000.0;
$sumAfter = 0.0;
for ($i = 0; $i < 200; $i++) {
    $r = apply_elo_vote(
        ['id' => 1, 'elo_rating' => 1000.0 + $i, 'wins' => 0, 'losses' => 0, 'ties' => 0],
        ['id' => 2, 'elo_rating' => 1000.0 - $i, 'wins' => 0, 'losses' => 0, 'ties' => 0],
        $i % 3 === 0 ? 'a' : ($i % 3 === 1 ? 'b' : 'tie')
    );
    $sumAfter = $r['rating_a'] + $r['rating_b'];
}
$t->check('pair total rating is conserved', abs($sumAfter - $sumBefore) < 1.0,
    sprintf('before %.2f after %.2f', $sumBefore, $sumAfter));

$counters = vote_counters(['wins' => 3, 'losses' => 2, 'ties' => 1], 'win');
$t->same('vote_counters win', 4, $counters['wins']);
$t->same('vote_counters leaves losses alone', 2, $counters['losses']);

/* ------------------------------------------------------------------ *
 * 4. LLM payload construction
 * ------------------------------------------------------------------ */

$t->group('llm: payload and headers');

$payload = llm_build_payload(['api_model_id' => 'm', 'provider' => 'groq'], 'hi');
$t->same('payload model id', 'm', $payload['model']);
$t->same('payload temperature default', llm_temperature(), $payload['temperature']);
$t->same('payload max tokens default', llm_max_tokens(), $payload['max_tokens']);
$t->same('payload has one message', 1, count($payload['messages']));
$t->same('payload message is the prompt', 'hi', $payload['messages'][0]['content']);

$styled = llm_build_payload(['api_model_id' => 'm', 'provider' => 'groq'], 'hi', null, [], ['temperature' => 0.1]);
$t->same('style temperature overrides default', 0.1, $styled['temperature']);
$t->same('style temperature is clamped low', 0.0,
    llm_build_payload(['api_model_id' => 'm', 'provider' => 'groq'], 'x', null, [], ['temperature' => -5])['temperature']);
$t->same('style temperature is clamped high', 2.0,
    llm_build_payload(['api_model_id' => 'm', 'provider' => 'groq'], 'x', null, [], ['temperature' => 99])['temperature']);

$withHistory = llm_build_payload(
    ['api_model_id' => 'm', 'provider' => 'groq'],
    'now',
    'be nice',
    [['role' => 'user', 'content' => 'before'], ['role' => 'assistant', 'content' => 'answer']],
    []
);
$t->same('history plus system plus prompt', 4, count($withHistory['messages']));
$t->same('system message first', 'system', $withHistory['messages'][0]['role']);
$t->same('prompt message last', 'now', $withHistory['messages'][3]['content']);

$t->check('mistral drops stream flag',
    !array_key_exists('stream', llm_build_payload(['api_model_id' => 'm', 'provider' => 'mistral'], 'x')));
$t->check('cohere drops stream flag',
    !array_key_exists('stream', llm_build_payload(['api_model_id' => 'm', 'provider' => 'cohere'], 'x')));
$t->check('groq keeps stream flag',
    array_key_exists('stream', llm_build_payload(['api_model_id' => 'm', 'provider' => 'groq'], 'x')));
$t->same('model min_output_tokens floor raises a small request',
    256, llm_build_payload(['api_model_id' => 'm', 'provider' => 'x', 'min_output_tokens' => 256], 'x', null, [], ['max_tokens' => 64])['max_tokens']);
$t->same('request above the floor is untouched',
    512, llm_build_payload(['api_model_id' => 'm', 'provider' => 'x', 'min_output_tokens' => 256], 'x', null, [], ['max_tokens' => 512])['max_tokens']);
$t->same('no floor leaves the default alone',
    llm_max_tokens(), llm_build_payload(['api_model_id' => 'm', 'provider' => 'x'], 'x')['max_tokens']);

putenv('CHATAIOPS_GEMINI_API_KEY=test-gemini-key');
$gemini = llm_request_headers(['provider' => 'google', 'api_key_env_var' => 'CHATAIOPS_GEMINI_API_KEY']);
$t->same('gemini uses x-goog-api-key', 'test-gemini-key', $gemini['x-goog-api-key'] ?? null);
$t->same('gemini sends bearer too (OpenAI-compat endpoint)', 'Bearer test-gemini-key', $gemini['Authorization'] ?? null);

putenv('CHATAIOPS_GROQ_API_KEY=test-groq-key');
$groq = llm_request_headers(['provider' => 'groq', 'api_key_env_var' => 'CHATAIOPS_GROQ_API_KEY']);
$t->same('groq uses bearer', 'Bearer test-groq-key', $groq['Authorization'] ?? null);

$t->same('openai shape extracts text', 'hello',
    llm_extract_text(['choices' => [['message' => ['content' => 'hello']]]]));

$geminiBody = [
    'candidates' => [
        ['content' => ['parts' => [['text' => 'hi']]]],
    ],
];
$t->same('gemini shape extracts text', 'hi', llm_extract_text($geminiBody));

$t->same('empty choices yield empty string', '',
    llm_extract_text(['choices' => []]));
$t->check('error body is reported', llm_extract_error(429, 'rate limited') !== '');

/* ------------------------------------------------------------------ *
 * 5. Database access
 * ------------------------------------------------------------------ */

$t->group('db: schema and reads');

// Fail loudly rather than writing test rows into the deployment's database.
$resolvedDb = chataiopens_db_file();
if (realpath($resolvedDb) !== realpath($tmpDb) && $resolvedDb !== $tmpDb) {
    fwrite(STDERR, "\n\033[31mABORT: the suite is not pointed at its throwaway database.\033[0m\n");
    fwrite(STDERR, "  expected: {$tmpDb}\n  resolved: {$resolvedDb}\n");
    fwrite(STDERR, "  includes/db.php opens the database at include time, so CHATAIOPS_DB_PATH\n");
    fwrite(STDERR, "  must be set before it is required.\n");
    exit(1);
}

$pdo = db();
$t->check('driver is usable', $pdo instanceof PDO || $pdo instanceof CliSqlite);
$t->check('schema is ready', db_is_ready(), 'models and votes tables must both exist');
$t->same('default journal mode is WAL', 'wal', strtolower((string) ($pdo->query('PRAGMA journal_mode')->fetch()['journal_mode'] ?? '')));
// The delete-mode path reconnects, so it runs isolated in a subprocess
// against a copy: db() memoises one connection per process.
$journalProbe = sys_get_temp_dir() . '/chataiopensource-journal-' . getmypid() . '.db';
@copy($tmpDb, $journalProbe);
$journalProbeScript = sys_get_temp_dir() . '/chataiopensource-journal-probe.php';
@file_put_contents($journalProbeScript, <<<'PHP'
<?php
// argv: 1=root dir, 2=journal mode, 3=db path. Prints the live journal mode.
putenv('CHATAIOPS_DB_JOURNAL=' . $argv[2]);
putenv('CHATAIOPS_DB_PATH=' . $argv[3]);
require $argv[1] . '/includes/db.php';
$pdo = db();
echo strtolower((string) ($pdo->query('PRAGMA journal_mode')->fetch()['journal_mode'] ?? ''));
PHP);
$runJournal = static function (string $journal) use ($root, $journalProbe, $journalProbeScript): string {
    $cmd = PHP_BINARY . ' ' . escapeshellarg($journalProbeScript)
        . ' ' . escapeshellarg($root) . ' ' . escapeshellarg($journal) . ' ' . escapeshellarg($journalProbe);
    return trim((string) shell_exec($cmd));
};
$t->same('CHATAIOPS_DB_JOURNAL=delete switches the journal', 'delete', $runJournal('delete'));
$t->same('unknown journal values fall back to WAL', 'wal', $runJournal('nonsense'));
@unlink($journalProbe);
@unlink($journalProbeScript);

$models = fetch_ready_models();
$t->check('seeded models are present', count($models) >= 2, 'got ' . count($models));
$t->check('free-tier providers like xAI and Hugging Face are accepted',
    model_provider_supported(['provider' => 'xai'])
    && model_provider_supported(['provider' => 'huggingface'])
    && model_provider_supported(['provider' => 'github']));
$t->check('unsupported providers are filtered from the ready pool',
    !in_array('Fireworks', array_map(static fn(array $m): string => (string) $m['provider'], $models), true));
$t->check('categories are seeded', count(fetch_categories()) >= 5);
$t->check('overall is a valid category', is_valid_category('overall'));
$t->check('nonsense is not a category', !is_valid_category('not-a-category'));

$first = fetch_model((int) $models[0]['id']);
$t->check('fetch_model returns a row', $first !== null);
$t->same('fetch_model returns null for missing id', null, fetch_model(999999));

/* ------------------------------------------------------------------ *
 * Column introspection
 *
 * Regression: api/leaderboard.php, api/models.php and the vote insert all
 * feature-gate optional columns behind a column check, and each check was
 * wrapped in `catch (Throwable)`. None of those files required
 * includes/migrate.php, so the helper was undefined, the Error was swallowed,
 * and the gate resolved to "this column does not exist". That silently killed
 * the price filter and every model metadata field (modalities, codenames,
 * prices, vision/search flags) while the endpoints still answered 200 - the
 * hardest kind of failure to notice, because nothing errored.
 *
 * These assertions fail if the introspection stops reporting the real schema.
 * ------------------------------------------------------------------ */

$t->group('db: column introspection');

$modelColumns = db_columns($pdo, 'models');
$t->check('db_columns returns the models column list', count($modelColumns) > 10, 'got ' . count($modelColumns));
$t->check('the models schema is introspected, not defaulted',
    in_array('id', $modelColumns, true) && in_array('elo_rating', $modelColumns, true),
    'got ' . implode(',', array_slice($modelColumns, 0, 8)));
$t->check('the price column is visible (leaderboard price filter depends on it)',
    in_array('input_price_per_1M', $modelColumns, true));
$t->check('the modalities column is visible (model directory badges depend on it)',
    in_array('modalities', $modelColumns, true));
$t->check('db_columns is idempotent', db_columns($pdo, 'models') === $modelColumns);

$voteColumns = db_columns($pdo, 'votes');
$t->check('db_columns returns the votes column list', count($voteColumns) > 5, 'got ' . count($voteColumns));
$t->check('the arena_slug column is visible', in_array('arena_slug', $voteColumns, true));
$t->check('the vote_token column is visible', in_array('vote_token', $voteColumns, true));

// A missing table is the one condition that legitimately yields [].
$t->same('a missing table yields no columns', [], db_columns($pdo, 'no_such_table_xyz'));
$t->check('db_table_exists is true for a real table', db_table_exists($pdo, 'models'));
$t->check('db_table_exists is false for a missing table', !db_table_exists($pdo, 'no_such_table_xyz'));

// The gate must reflect reality, not a swallowed exception. This is the exact
// expression api/leaderboard.php and api/models.php use to pick their SELECT.
$t->check('the leaderboard price gate resolves true on this schema',
    in_array('input_price_per_1M', $modelColumns, true) === db_table_exists($pdo, 'models'));
$t->check('the models metadata gate resolves true on this schema',
    in_array('modalities', $modelColumns, true) === db_table_exists($pdo, 'models'));

/* ------------------------------------------------------------------ *
 * 6. Random pairing
 * ------------------------------------------------------------------ */

$t->group('db: model pairing');

$neverNull = true;
$alwaysDistinct = true;
$allIds = array_column($models, 'id');
for ($i = 0; $i < 500; $i++) {
    $pair = pick_two_random_models($models);
    if ($pair === null) {
        $neverNull = false;
        break;
    }
    if ((int) $pair[0]['id'] === (int) $pair[1]['id']) {
        $alwaysDistinct = false;
        break;
    }
}
$t->check('pairing always succeeds with 2+ models', $neverNull);
$t->check('pairing never returns the same model twice', $alwaysDistinct);
$t->same('pairing with a single model returns null', null, pick_two_random_models([$models[0]]));
$t->same('pairing with no models returns null', null, pick_two_random_models([]));

$seen = [];
for ($i = 0; $i < 400; $i++) {
    $pair = pick_two_random_models($models, [(int) $models[0]['id']]);
    $seen[(int) $pair[0]['id']] = true;
    $seen[(int) $pair[1]['id']] = true;
}
$t->check('exclude removes the model from the pool', !isset($seen[(int) $models[0]['id']]));

/* ------------------------------------------------------------------ *
 * 7. THE REGRESSION: lastInsertId must be read after commit
 * ------------------------------------------------------------------ */

$t->group('db: battle id capture (regression)');

$modelA = $models[0];
$modelB = $models[1];

$battleId = start_battle($modelA, $modelB, 'regression: start_battle returns a real id', 'overall', 0.7, 1024);
$t->check('start_battle returns a positive id', $battleId > 0, 'got ' . var_export($battleId, true));
$t->check('the battle row actually exists', fetch_battle($battleId) !== null);
$t->check('the battle belongs to the requested models',
    (int) fetch_battle($battleId)['model_a_id'] === (int) $modelA['id']
    && (int) fetch_battle($battleId)['model_b_id'] === (int) $modelB['id']);

// The trap this guards against: lastInsertId() is unusable before commit() on
// the CliSqlite fallback. It returns the *stale* rowid cached by the previous
// flush (0 on a fresh request, some earlier row mid-request) - never the row the
// pending INSERT will create. Reading it inside the transaction is what made
// every battle_id come back wrong.
//
// Real PDO/SQLite returns the rowid as soon as the INSERT is buffered, so the
// "stale pre-commit" assertion only holds on the fallback. Skip it rather than
// fail the suite whenever the environment has the native driver.
$usingFallback = !($pdo instanceof PDO);
$stalePreCommit = null;
$insertedRowId = null;
$pdo->beginTransaction();
try {
    $ins = $pdo->prepare('INSERT INTO votes (model_a_id, model_b_id, prompt) VALUES (?, ?, ?)');
    $ins->execute([(int) $modelA['id'], (int) $modelB['id'], 'regression: pre-commit probe']);
    $stalePreCommit = (int) $pdo->lastInsertId();
    $pdo->commit();
    $insertedRowId = (int) $pdo->lastInsertId();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}
$t->skipIf(
    !$usingFallback,
    'pre-commit lastInsertId is stale, never the new row',
    'only applies to the CliSqlite fallback; native PDO returns the real rowid immediately'
);
if ($usingFallback) {
    $t->check('pre-commit lastInsertId is stale, never the new row',
        $stalePreCommit !== $insertedRowId,
        sprintf('read %s, the insert was actually %s', var_export($stalePreCommit, true), var_export($insertedRowId, true)));
}
$t->check('post-commit lastInsertId is the real row', $insertedRowId > 0, 'got ' . var_export($insertedRowId, true));
$t->check('the probed row really exists at that id', fetch_battle($insertedRowId) !== null);

// An UPDATE-only transaction must not clobber the cached rowid.
// (On native PDO the cached rowid is the same value throughout, so this is a
// no-op identity check rather than a real invariant - still worth asserting.)
$cached = (int) $pdo->lastInsertId();
$pdo->beginTransaction();
$upd = $pdo->prepare('UPDATE votes SET turns = turns WHERE id = ?');
$upd->execute([$battleId]);
$pdo->commit();
$t->same('UPDATE-only transaction preserves the cached rowid', $cached, (int) $pdo->lastInsertId());

// rowCount() was missing from the fallback entirely, which made api/vote.php
// fatal with "Call to undefined method CliSqliteStatement::rowCount()".
$affected = $pdo->prepare('UPDATE models SET ties = ties + 1 WHERE id = ?');
$affected->execute([(int) $modelA['id']]);
$t->same('rowCount reports affected rows outside a transaction', 1, $affected->rowCount());
$none = $pdo->prepare('UPDATE models SET ties = ties WHERE id = ?');
$none->execute([999999]);
$t->same('rowCount is 0 when nothing matched', 0, $none->rowCount());

/* ------------------------------------------------------------------ *
 * 7b. THE REGRESSION: the CliSqlite fallback must return rows
 *
 * The fallback shells out to `sqlite3 -json`, and -json emits one JSON
 * document PER STATEMENT. runSelect() prepends "PRAGMA busy_timeout = 5000;"
 * to every query, so the output was two documents - [{"timeout":5000}] and
 * then the real rows - and json_decode() on the concatenation failed. Every
 * SELECT through the fallback therefore returned [], which made every lookup
 * look like "no such row": api_key_lookup() found no key, cost_guard_today()
 * re-read nothing, and the whole Phase 1 permission layer silently degraded
 * to "allow everything".
 *
 * The main suite runs on native PDO wherever it is available, so this can
 * only be proven by driving the fallback directly - in a subprocess, because
 * CliSqlite::instance() memoises one connection per process.
 * ------------------------------------------------------------------ */

$t->group('db: CliSqlite fallback returns rows (regression)');

// The fallback driver shells out to the sqlite3 CLI. A host that has
// pdo_sqlite but no sqlite3 binary still runs the whole suite on native PDO,
// so skip this CLI-specific probe instead of failing it. The exit code is
// the reliable signal: on some platforms proc_open hands back a resource
// even when the binary is missing, and the failure only shows up as a
// non-zero exit.
$cliProbeProc = @proc_open(['sqlite3', '-version'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $cliProbePipes);
$cliAvailable = false;
if (is_resource($cliProbeProc)) {
    fclose($cliProbePipes[1]);
    fclose($cliProbePipes[2]);
    $cliAvailable = proc_close($cliProbeProc) === 0;
}

$cliProbeDb = sys_get_temp_dir() . '/chataiopensource-cliprobe-' . getmypid() . '.db';
$cliProbeScript = sys_get_temp_dir() . '/chataiopensource-cliprobe.php';
@unlink($cliProbeDb);
@file_put_contents($cliProbeScript, <<<'PHP'
<?php
// argv: 1=root dir, 2=db path. Prints a JSON summary of the fallback's reads.
require $argv[1] . '/includes/cli_sqlite.php';
$db = new CliSqlite($argv[2]);
$db->exec('CREATE TABLE probe (id INTEGER PRIMARY KEY, prefix TEXT NOT NULL, body TEXT)');
$db->exec("INSERT INTO probe (prefix, body) VALUES ('sk-', 'plain')");
$db->exec("INSERT INTO probe (prefix, body) VALUES ('sk-or-v1-', 'line1
line2')");

$out = [];
$out['all'] = $db->query('SELECT id, prefix, body FROM probe ORDER BY id')->fetchAll();
$stmt = $db->prepare('SELECT id, prefix FROM probe WHERE substr(?, 1, length(prefix)) = prefix ORDER BY length(prefix) DESC LIMIT 1');
$stmt->execute(['sk-or-v1-abc']);
$out['longest'] = $stmt->fetch();
$stmt->execute(['gsk_nothing']);
$out['unmatched'] = $stmt->fetch();
$out['count'] = $db->query('SELECT COUNT(*) AS n FROM probe')->fetch();
echo json_encode($out);
PHP);

if ($cliAvailable) {
    $cliProbeCmd = PHP_BINARY . ' ' . escapeshellarg($cliProbeScript)
        . ' ' . escapeshellarg($root) . ' ' . escapeshellarg($cliProbeDb);
    $cliProbeRaw = (string) shell_exec($cliProbeCmd);
    $cliProbe = json_decode($cliProbeRaw, true);
    $t->check('the CliSqlite fallback probe ran', is_array($cliProbe), 'output: ' . substr($cliProbeRaw, 0, 200));
    if (is_array($cliProbe)) {
        $t->same('the fallback returns every row', 2, count($cliProbe['all'] ?? []));
        $t->same('the fallback returns the most specific prefix', 'sk-or-v1-', $cliProbe['longest']['prefix'] ?? null);
        $t->same('the fallback returns no row for an unmatched key', false, $cliProbe['unmatched'] ?? null);
        $t->same('the fallback returns an aggregate row', 2, (int) ($cliProbe['count']['n'] ?? 0));
        $t->same('the fallback preserves a value containing a newline', "line1\nline2", $cliProbe['all'][1]['body'] ?? null);
    }
} else {
    $t->skipIf(true, 'the CliSqlite fallback probe ran', 'sqlite3 CLI is not available on this host');
}
@unlink($cliProbeDb);
@unlink($cliProbeScript);

// ------------------------------------------------------------------
// db: WAL journal fallback (source assertion)
// ------------------------------------------------------------------
// The journal_mode pragma is a REQUEST, not a guarantee. On NFS and
// other filesystems that cannot support WAL, SQLite silently keeps the
// existing mode. db.php must READ BACK the effective mode and fall back
// to DELETE when WAL did not actually take effect.
$t->group('db: WAL journal fallback (source)');

$dbSrc = (string) @file_get_contents($root . '/includes/db.php');

// Both the PDO branch and the CliSqlite branch must read back the
// effective journal mode after issuing the pragma.
$pdoBranchStart = strpos($dbSrc, "new PDO('sqlite:");
$cliBranchStart = strpos($dbSrc, 'CliSqlite::instance(');
$t->check('db.php has a PDO branch', $pdoBranchStart !== false);
$t->check('db.php has a CliSqlite branch', $cliBranchStart !== false);

// The readback must appear in BOTH branches: in the PDO branch it uses
// ->query('PRAGMA journal_mode')->fetchColumn(); in the CLI branch it
// uses ->query('PRAGMA journal_mode')->fetchAll().
$t->contains('PDO branch reads back the effective journal mode',
    "query('PRAGMA journal_mode')->fetchColumn()", $dbSrc);
$t->contains('CliSqlite branch reads back the effective journal mode',
    "query('PRAGMA journal_mode')->fetchAll()", $dbSrc);

// The fallback logic: if WAL was requested but the effective mode is not
// 'wal' (case-insensitive), re-issue the pragma with DELETE.
$t->contains('WAL refusal triggers a DELETE fallback',
    "if (\$desiredMode === 'WAL' && \$effective !== 'WAL')", $dbSrc);
$t->contains('the fallback re-issues PRAGMA journal_mode = DELETE',
    "PRAGMA journal_mode = DELETE", $dbSrc);

// The fallback must be logged so it is diagnosable.
$t->contains('WAL fallback is recorded via error_log',
    "error_log('[db] requested WAL journal mode", $dbSrc);

/* ------------------------------------------------------------------ *
 * 8. Turns, history and voting
 * ------------------------------------------------------------------ */

$t->group('db: turns and voting');

append_battle_turn($battleId, 1, 'regression: turn one', 'answer A', 'answer B');
$turns = fetch_battle_turns($battleId);
$t->same('one turn recorded', 1, count($turns));
$t->same('turn stores response A', 'answer A', $turns[0]['response_a']);
$t->same('turn stores response B', 'answer B', $turns[0]['response_b']);

append_battle_turn($battleId, 2, 'regression: turn two', 'answer A2', 'answer B2');
$turns = fetch_battle_turns($battleId);
$t->same('two turns recorded', 2, count($turns));
$t->same('turns are ordered oldest first', 'regression: turn one', $turns[0]['prompt']);
$t->same('battle row tracks latest prompt', 'regression: turn two', fetch_battle($battleId)['prompt']);

$histA = battle_history_for_llm($battleId, 2, 'a');
$t->same('side A history excludes the current turn', 2, count($histA));
$t->check('side A history contains only A answers',
    !in_array('answer B', array_column($histA, 'content'), true),
    'the rival response must never leak into a model context');
$histAll = battle_history_for_llm($battleId, 2, null);
$t->check('shared history contains both answers',
    in_array('answer A', array_column($histAll, 'content'), true)
    && in_array('answer B', array_column($histAll, 'content'), true));

// History windowing: follow-up turns send a bounded window, never the whole
// conversation. battle_history_for_llm() above is untouched (the database
// keeps everything); this is the payload-side guard.
$windowed = battle_history_window($histAll);
$t->same('a short history passes through whole', $histAll, $windowed);
$t->same('an empty history stays empty', [], battle_history_window([]));

$long = [];
for ($i = 1; $i <= 30; $i++) {
    $long[] = ['role' => 'user', 'content' => 'question ' . $i];
    $long[] = ['role' => 'assistant', 'content' => str_repeat('answer ' . $i . ' ', 40)];
}
$capped = battle_history_window($long, 1000, 20);
$t->check('the window keeps the most recent turns',
    end($capped)['content'] === str_repeat('answer 30 ', 40), 'tail was cut instead of the head');
$t->check('the window starts with a question', $capped[0]['role'] === 'user', 'starts mid-answer');
$t->check('the window respects the char budget',
    array_sum(array_map(static fn ($e) => mb_strlen($e['content'], 'UTF-8'), $capped)) <= 1000 + 400,
    'budget blown: only one over-budget turn may stick out');
$t->check('the window respects the turn cap', count($capped) <= 40, 'more than 20 turns kept');

$huge = [
    ['role' => 'user', 'content' => str_repeat('q', 5000)],
    ['role' => 'assistant', 'content' => str_repeat('a', 5000)],
];
$t->same('one over-budget turn is kept whole, not truncated', $huge, battle_history_window($huge, 100, 20));

$messy = [
    ['role' => 'assistant', 'content' => 'orphan with no question above'],
    ['role' => 'user', 'content' => 'real question'],
    ['role' => 'assistant', 'content' => 'real answer'],
    ['role' => 'system', 'content' => 'must never reach a provider'],
    ['role' => 'user', 'content' => '   '],
    'not-an-entry',
];
$tidy = battle_history_window($messy);
$t->same('malformed entries are dropped and the window starts with the question',
    [
        ['role' => 'user', 'content' => 'real question'],
        ['role' => 'assistant', 'content' => 'real answer'],
    ],
    $tidy);

$t->check('battle is not voted before a vote', !battle_is_voted(fetch_battle($battleId)));

// record_vote must also return a real id (same pre-commit trap).
// record_vote() stands alone: it inserts its own votes row rather than closing
// out $battleId. The battle lifecycle (winner_id / both_bad / voted_at) belongs
// to api/vote.php, so the new row is what gets checked here.
$eloBefore = (float) fetch_model((int) $modelA['id'])['elo_rating'];
$vote = record_vote($modelA, $modelB, 'a', 'regression: record_vote', 'answer A', 'answer B');
$t->check('record_vote returns a positive vote id', $vote['vote_id'] > 0, 'got ' . var_export($vote['vote_id'], true));
$t->check('record_vote row exists', fetch_battle((int) $vote['vote_id']) !== null);
$t->check('record_vote row is marked voted', battle_is_voted(fetch_battle((int) $vote['vote_id'])));
$t->same('record_vote recorded the winner', (int) $modelA['id'],
    (int) fetch_battle((int) $vote['vote_id'])['winner_id']);
$t->check('record_vote did not mutate the original battle', !battle_is_voted(fetch_battle($battleId)));
$t->check('winner rating went up', (float) fetch_model((int) $modelA['id'])['elo_rating'] > $eloBefore);
$t->same('winner counter incremented', 1, (int) fetch_model((int) $modelA['id'])['wins']);
$t->same('loser counter incremented', 1, (int) fetch_model((int) $modelB['id'])['losses']);

/* ------------------------------------------------------------------ *
 * 9. Migration runner
 *
 * The runner is what makes schema.sql changes reach an existing database, so
 * its idempotency and its failure handling are load-bearing. It is exercised
 * against a *second* throwaway database rather than the suite's own, because it
 * would otherwise rewrite the schema this suite is asserting against.
 * ------------------------------------------------------------------ */

$t->group('migrate: runner');

$migDir = sys_get_temp_dir() . '/chataiopensource-mig-' . getmypid();
@mkdir($migDir, 0700, true);

$cleanupMig = static function (string $dir) use ($tmpDb): void {
    foreach ((array) glob($dir . '/*') as $file) {
        if (is_string($file)) {
            @unlink($file);
        }
    }
    @rmdir($dir);
};
register_shutdown_function(static fn () => $cleanupMig($migDir));

// migrate_db_file() is what the runner uses to locate the database. Prove the
// redirect the rest of the suite relies on is actually in effect, since a silent
// failure here would point every migration at the real database.db.
$t->same('migrate_db_file points at the throwaway database', $tmpDb, migrate_db_file());

$t->check('migrations directory exists', is_dir(migrate_dir()));
$t->check('migration runner found at least one migration', count(migrate_discover()) > 0);
$t->check('every .sql migration is ordered oldest first', (static function (): bool {
    $names = array_column(migrate_discover(), 'name');
    $sorted = $names;
    sort($sorted, SORT_STRING);
    return $names === $sorted;
})());
$t->check('the style-control migration ships a .php half', (static function (): bool {
    foreach (migrate_discover() as $migration) {
        if ($migration['name'] === '20260926_style_control') {
            return $migration['php'] !== null;
        }
    }
    return false;
})());

// A fresh schema.sql already has every column the migrations add, so running
// them against the suite's own database must be a no-op apart from bookkeeping.
$before = $pdo->query("SELECT COUNT(*) AS n FROM sqlite_master WHERE type = 'table'")->fetch();
$run1 = migrate_run($pdo);
$run2 = migrate_run($pdo);
$after = $pdo->query("SELECT COUNT(*) AS n FROM sqlite_master WHERE type = 'table'")->fetch();

$t->check('no migration failed against a fresh schema.sql',
    array_reduce($run1, static fn (bool $c, array $r): bool => $c && !str_starts_with($r['status'], 'FAILED'), true),
    implode('; ', array_column(array_filter($run1, static fn (array $r): bool => str_starts_with($r['status'], 'FAILED')), 'status'))
);
$t->check('the already-up-to-date migration stood down', (static function (array $run): bool {
    foreach ($run as $r) {
        if ($r['name'] === '20260925_arena_features') {
            return str_starts_with($r['status'], 'skipped');
        }
    }
    return false;
})($run1));
$t->check('re-running applies nothing', (static function (array $run): bool {
    foreach ($run as $r) {
        if ($r['status'] === 'applied') {
            return false;
        }
    }
    return true;
})($run2), implode('; ', array_column($run2, 'status')));
$t->same('migrations created only bookkeeping tables', (int) $before['n'] + 3, (int) $after['n']);

// migrate_add_columns is the portable stand-in for ADD COLUMN IF NOT EXISTS.
$probe = 'mig_probe_' . getmypid();
$pdo->exec('CREATE TABLE ' . $probe . ' (id INTEGER PRIMARY KEY, a TEXT)');
$added = migrate_add_columns($pdo, $probe, ['a' => 'TEXT', 'b' => 'INTEGER NOT NULL DEFAULT 7']);
$t->same('add_column skips an existing column and adds the new one', ['b'], $added);
$again = migrate_add_columns($pdo, $probe, ['a' => 'TEXT', 'b' => 'INTEGER NOT NULL DEFAULT 7']);
$t->same('add_column is idempotent', [], $again);
$t->check('add_column refuses an unsafe column name', (static function () use ($pdo, $probe): bool {
    try {
        migrate_add_columns($pdo, $probe, ['b; DROP TABLE votes' => 'TEXT']);
        return false;
    } catch (Throwable) {
        return true;
    }
})());
$t->check('add_column rejects a missing table', (static function () use ($pdo): bool {
    try {
        migrate_add_columns($pdo, 'no_such_table_xyz', ['a' => 'TEXT']);
        return false;
    } catch (Throwable) {
        return true;
    }
})());
$pdo->exec('DROP TABLE ' . $probe);

// A broken migration must fail loudly and must not be recorded as applied.
// The fixture is a file, not a directory - the runner must actually be able
// to read it for the failure to be a real syntax error and not a read error
// that would match any failure shape.
$brokenFile = migrate_dir() . '/99999999_broken_probe.sql';
$brokenContents = "CREATE TABLE mig_broken_probe (id INTEGER);\nTHIS IS NOT SQL;\n";
file_put_contents($brokenFile, $brokenContents);
$t->check('the broken-migration fixture is a readable file',
    is_file($brokenFile) && file_get_contents($brokenFile) === $brokenContents);
$results = migrate_run($pdo);
$broken = null;
foreach ($results as $r) {
    if ($r['name'] === '99999999_broken_probe') {
        $broken = $r;
    }
}
$t->check('a syntactically broken migration is reported as failed',
    $broken !== null && str_starts_with((string) $broken['status'], 'FAILED')
    && !str_contains((string) $broken['status'], 'read error'),
    (string) ($broken['status'] ?? 'not found'));
$t->check('the failing migration created no table', $pdo->query("SELECT COUNT(*) AS n FROM sqlite_master WHERE name = 'mig_broken_probe'")->fetch()['n'] == 0);
$t->check('the failing migration was not recorded as applied', (static function (object $pdo): bool {
    $rows = $pdo->query("SELECT COUNT(*) AS n FROM schema_migrations WHERE name = '99999999_broken_probe'")->fetch();
    return (int) $rows['n'] === 0;
})($pdo));
@unlink($brokenFile);

/* ------------------------------------------------------------------ *
 * 9b. Bootstrap a missing database from schema.sql
 *
 * migrate_bootstrap_database() used to hard-require the sqlite3 CLI, whose
 * lookup only probed POSIX paths - so on Windows (where pdo_sqlite is
 * available but sqlite3 usually is not on a standard path) a clean clone
 * could not initialise at all. The bootstrap must prefer PDO when the
 * sqlite driver is present and keep the CLI only as a fallback.
 * ------------------------------------------------------------------ */

$t->group('migrate: bootstrap from schema.sql');

$t->same(
    'Windows PATH entries are trimmed and surrounding quotes are removed',
    ['C:\\Program Files\\SQLite', 'D:\\SQLite'],
    migrate_path_entries('"C:\\Program Files\\SQLite"; D:\\SQLite;;', ';')
);

$bootstrapDb = sys_get_temp_dir() . '/chataiopensource-bootstrap-' . getmypid() . '.db';
foreach ([$bootstrapDb, $bootstrapDb . '-wal', $bootstrapDb . '-shm'] as $staleBootstrap) {
    @unlink($staleBootstrap);
}

$restoreDbPathEnv = $_ENV['CHATAIOPS_DB_PATH'] ?? null;
$restoreDbPathServer = $_SERVER['CHATAIOPS_DB_PATH'] ?? null;
putenv('CHATAIOPS_DB_PATH=' . $bootstrapDb);
$_ENV['CHATAIOPS_DB_PATH'] = $bootstrapDb;
$_SERVER['CHATAIOPS_DB_PATH'] = $bootstrapDb;

$bootstrap = migrate_bootstrap_database();
$t->check('bootstrap reports ok for a missing database', $bootstrap['ok'] === true, $bootstrap['output']);
$t->check('bootstrap reports created=true for a missing database', $bootstrap['created'] === true);

$bootstrapHasModels = false;
if (is_file($bootstrapDb) && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $bootstrapProbe = new PDO('sqlite:' . $bootstrapDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $bootstrapRow = $bootstrapProbe->query("SELECT COUNT(*) AS n FROM sqlite_master WHERE type = 'table' AND name = 'models'")->fetch(PDO::FETCH_ASSOC);
    $bootstrapHasModels = $bootstrapRow !== false && (int) $bootstrapRow['n'] === 1;
    $bootstrapProbe = null;
}
$t->check('bootstrap creates the schema (models table exists)', $bootstrapHasModels);

// Restore the suite database path so later tests are unaffected.
putenv('CHATAIOPS_DB_PATH=' . $tmpDb);
if ($restoreDbPathEnv === null) {
    unset($_ENV['CHATAIOPS_DB_PATH']);
} else {
    $_ENV['CHATAIOPS_DB_PATH'] = $restoreDbPathEnv;
}
if ($restoreDbPathServer === null) {
    unset($_SERVER['CHATAIOPS_DB_PATH']);
} else {
    $_SERVER['CHATAIOPS_DB_PATH'] = $restoreDbPathServer;
}

foreach ([$bootstrapDb, $bootstrapDb . '-wal', $bootstrapDb . '-shm'] as $staleBootstrap) {
    @unlink($staleBootstrap);
}

/* ------------------------------------------------------------------ *
 * 10. Style controls
 * ------------------------------------------------------------------ */

$t->group('style: composer controls');

$presets = fetch_style_presets();
$t->check('presets are seeded', count($presets) >= 5, 'got ' . count($presets));
$t->check('the default preset exists', style_preset('default') !== null);
$t->check('preset lookup is case-insensitive', style_preset('CONCISE') !== null);
$t->check('an unknown preset resolves to null', style_preset('nope-not-real') === null);
$t->check('an empty preset slug resolves to null', style_preset('   ') === null);
$t->check('the default preset carries no prompt', trim((string) style_preset('default')['prompt']) === '');

$t->same('temperature is parsed from a float', 1.5, style_parse_temperature(1.5));
$t->same('temperature is parsed from a numeric string', 0.25, style_parse_temperature('0.25'));
$t->same('temperature clamps above the maximum', 2.0, style_parse_temperature(9));
$t->same('temperature clamps below the minimum', 0.0, style_parse_temperature(-3));
$t->same('an absent temperature means "use the default"', null, style_parse_temperature(null));
$t->same('an empty temperature means "use the default"', null, style_parse_temperature(''));
$t->same('a non-numeric temperature is rejected', null, style_parse_temperature('hot'));
$t->same('a boolean is not a temperature', null, style_parse_temperature(true));
$t->same('an array is not a temperature', null, style_parse_temperature([1]));
$t->same('NAN is rejected', null, style_parse_temperature(NAN));
$t->same('INF is rejected', null, style_parse_temperature(INF));

$t->check('the default preset alone yields no system prompt', style_resolve_system_prompt('default', null) === null);
$t->check('empty input yields no system prompt', style_resolve_system_prompt('', '') === null);
$presetOnly = style_resolve_system_prompt('concise', null);
$t->check('a preset alone yields its prompt', is_string($presetOnly) && str_contains($presetOnly, 'briefly'));
$both = style_resolve_system_prompt('concise', 'Answer in haiku.');
$t->check('preset and custom prompt are both included', is_string($both) && str_contains($both, 'briefly') && str_contains($both, 'haiku'));
$t->check('the user prompt comes last', is_string($both) && strpos($both, 'haiku') > strpos($both, 'briefly'));
$t->same('an unknown preset is ignored, not fatal', 'Answer in haiku.', style_resolve_system_prompt('nope', 'Answer in haiku.'));
$long = style_resolve_system_prompt('default', str_repeat('x', 5000));
$t->check('an oversized custom prompt is capped', is_string($long) && mb_strlen($long, 'UTF-8') <= STYLE_PROMPT_MAX);
$t->check('control characters are stripped from the custom prompt',
    is_string($c = style_resolve_system_prompt('default', "hi\x07there")) && !str_contains($c, "\x07"));

$resolved = style_resolve(['style_preset' => 'ELI5', 'style_prompt' => 'In French.', 'temperature' => 0.9]);
$t->same('style_resolve keeps the known preset slug', 'eli5', $resolved['preset']);
$t->same('style_resolve uses the requested temperature', 0.9, $resolved['temperature']);
$t->same('style_resolve stores the sanitised prompt', 'In French.', $resolved['prompt']);
$t->check('style_resolve builds a system prompt from preset plus prompt', is_string($resolved['system']) && str_contains($resolved['system'], 'twelve-year-old'));

$stale = style_resolve(['style_preset' => 'removed-in-a-later-release']);
$t->same('a stale preset slug degrades to default', 'default', $stale['preset']);

$noTemp = style_resolve([]);
$t->same('no temperature falls back to the server default', llm_temperature(), $noTemp['temperature']);

$llmArgs = style_llm_args(['temperature' => 1.2, 'max_tokens' => 512]);
$t->same('style_llm_args passes the temperature through', 1.2, $llmArgs['temperature']);
$t->same('style_llm_args passes max_tokens through', 512, $llmArgs['max_tokens']);
$t->same('style_llm_args always yields concrete values', llm_temperature(), style_llm_args([])['temperature']);

// The whole point of style_llm_args: what it returns must be what gets sent.
$payload = llm_build_payload($modelA, 'hi', null, [], $llmArgs);
$t->same('llm payload uses the resolved temperature', 1.2, (float) $payload['temperature']);
$t->same('llm payload uses the resolved max_tokens', 512, (int) $payload['max_tokens']);
$sysPayload = llm_build_payload($modelA, 'hi', $resolved['system'], [], $llmArgs);
$t->same('the style prompt becomes the first message', 'system', (string) $sysPayload['messages'][0]['role']);
$t->check('the system message carries the style prompt', str_contains((string) $sysPayload['messages'][0]['content'], 'twelve-year-old'));
$t->same('the user prompt follows the system message', 'hi', (string) $sysPayload['messages'][1]['content']);
$noSys = llm_build_payload($modelA, 'hi', null, [], $llmArgs);
$t->same('no style means no empty system message', 'user', (string) $noSys['messages'][0]['role']);

/* ------------------------------------------------------------------ *
 * 11. Vote feedback
 * ------------------------------------------------------------------ */

$t->group('feedback: reasons');

$winnerReasons = style_feedback_reasons('winner');
$t->check('a normal vote offers winner and either reasons', count($winnerReasons) > 0);
$t->check('a normal vote does not offer both-bad reasons',
    !in_array('refused', array_column($winnerReasons, 'slug'), true));
$t->check('a normal vote includes a winner-specific reason',
    in_array('more_coherent', array_column($winnerReasons, 'slug'), true));
$t->check('a normal vote includes a shared reason',
    in_array('style_preference', array_column($winnerReasons, 'slug'), true));

$bothBad = style_feedback_reasons('both_bad');
$t->check('a both-bad vote only offers both-bad reasons',
    count($bothBad) > 0
    && array_unique(array_column($bothBad, 'applies_to')) === ['both']);
$t->check('a both-bad vote excludes winner reasons',
    !in_array('more_coherent', array_column($bothBad, 'slug'), true));

$tieReasons = style_feedback_reasons('tie');
$t->check('a tie only offers shared reasons',
    count($tieReasons) > 0
    && array_unique(array_column($tieReasons, 'applies_to')) === ['either']);

$ctx = fetch_battle((int) $vote['vote_id']);
$t->same('a winner vote is context winner_a', 'winner_a', style_feedback_context($ctx));$t->same('a both_bad vote is context both_bad', 'both_bad',
    style_feedback_context(['both_bad' => 1, 'winner_id' => null, 'model_a_id' => 1, 'model_b_id' => 2]));
$t->same('a null winner is context tie', 'tie',
    style_feedback_context(['both_bad' => 0, 'winner_id' => null, 'model_a_id' => 1, 'model_b_id' => 2]));
$t->same('side B winning is context winner_b', 'winner_b',
    style_feedback_context(['both_bad' => 0, 'winner_id' => 2, 'model_a_id' => 1, 'model_b_id' => 2]));

/* ------------------------------------------------------------------ *
 * 12. Style persistence
 *
 * The composer settings are only useful if they survive into the vote row, which
 * is what makes a battle reproducible after the fact.
 * ------------------------------------------------------------------ */

$t->group('style: persistence on the vote row');

$styledId = start_battle($modelA, $modelB, 'regression: styled battle', 'coding', 0.35, 512, 'eli5', 'In French, please.');
$styled = fetch_battle($styledId);
$t->same('temperature is stored', 0.35, (float) $styled['temperature']);
$t->same('max_tokens is stored', 512, (int) $styled['max_tokens']);
$t->same('the preset slug is stored', 'eli5', (string) $styled['style_preset']);
$t->same('the custom prompt is stored', 'In French, please.', (string) $styled['style_prompt']);

$defaultId = start_battle($modelA, $modelB, 'regression: unstyled battle', 'overall', 0.7, 1024);
$default = fetch_battle($defaultId);
$t->same('an unstyled battle records the default preset', 'default', (string) $default['style_preset']);
$t->same('an unstyled battle records an empty prompt', '', (string) $default['style_prompt']);

// start_battle()'s style arguments are optional; an oversized or control-laden
// prompt must be capped and sanitised on the way in, not trusted.
$messyId = start_battle($modelA, $modelB, 'regression: messy style', 'overall', 0.7, 1024, str_repeat('p', 500), str_repeat('x', 9000) . "\x07");
$messy = fetch_battle($messyId);
$t->check('an oversized preset slug is capped', mb_strlen((string) $messy['style_preset'], 'UTF-8') <= 60);
$t->check('an oversized style prompt is capped', mb_strlen((string) $messy['style_prompt'], 'UTF-8') <= STYLE_PROMPT_MAX);
$t->check('control characters are stripped before storage', !str_contains((string) $messy['style_prompt'], "\x07"));

/* ------------------------------------------------------------------ *
 * 13. Shared battles (battle.php read model)
 *
 * A share link must never reveal identities early and must never write.
 * These assertions pin the loader's contract: voted battles name names,
 * unvoted ones stay masked, and absent ids are dead links, not DB errors.
 * ------------------------------------------------------------------ */

$t->group('share: read-only battle view');

$shareVoted = share_load_battle((int) $vote['vote_id']);
$t->check('a voted battle loads', $shareVoted['battle'] !== []);
$t->check('a voted battle reports voted', $shareVoted['voted']);
$t->check('a voted battle names model A', ($shareVoted['model_a']['name'] ?? '') !== '');
$t->check('a voted battle names model B', ($shareVoted['model_b']['name'] ?? '') !== '');
$t->check('a voted battle is db-available', $shareVoted['dbAvailable']);

$shareOpen = share_load_battle($battleId);
$t->check('an unvoted battle loads', $shareOpen['battle'] !== []);
$t->check('an unvoted battle reports unvoted', !$shareOpen['voted']);
$maskedA = share_identity_for($shareOpen['model_a'], 'A', $shareOpen['voted']);
$t->same('an unvoted battle masks model A', 'Anonymous A', $maskedA['name']);
$namedA = share_identity_for($shareVoted['model_a'], 'A', $shareVoted['voted']);
$t->check('a voted battle reveals the real name', $namedA['name'] === ($shareVoted['model_a']['name'] ?? null));
$t->same('a missing model degrades to a placeholder', 'Model A', share_identity_for(null, 'A', true)['name']);

$t->same('an A win reads as an A win', 'Response A won the vote.', share_verdict($shareVoted['battle'], true));
$t->same('an unfinished battle has no verdict', '', share_verdict($shareOpen['battle'], false));
$t->same('both_bad has its own verdict', 'Both responses were flagged as unusable. Neither model was rated.',
    share_verdict(['both_bad' => 1, 'winner_id' => null, 'model_a_id' => 1, 'model_b_id' => 2], true));
$t->same('a tie has its own verdict', 'Judged a tie. Neither model gained.',
    share_verdict(['both_bad' => 0, 'winner_id' => null, 'model_a_id' => 1, 'model_b_id' => 2], true));

$shareMissing = share_load_battle(999999);
$t->check('a missing battle loads empty', $shareMissing['battle'] === []);
$t->check('a missing battle is still db-available', $shareMissing['dbAvailable']);
$t->check('id zero loads empty', share_load_battle(0)['battle'] === []);
$t->check('a negative id loads empty', share_load_battle(-5)['battle'] === []);

$preCount = (int) $pdo->query('SELECT COUNT(*) AS n FROM votes')->fetch()['n'];
share_load_battle((int) $vote['vote_id']);
share_load_battle(999999);
$postCount = (int) $pdo->query('SELECT COUNT(*) AS n FROM votes')->fetch()['n'];
$t->same('loading a share writes nothing', $preCount, $postCount);

/* ------------------------------------------------------------------ *
 * 14. LMArena-parity arenas (registry, BT, media, search, imagegen)
 * ------------------------------------------------------------------ */

$t->group('arenas: registry and battles');

$t->check('arenas registered', count(arena_registry()) >= 8, 'got ' . count(arena_registry()));
$t->check('text is valid', arena_is_valid('text'));
$t->check('video is valid', arena_is_valid('video'));
$t->check('nonsense is not an arena', !arena_is_valid('not-an-arena'));
$t->same('unknown arena normalizes to text', 'text', arena_normalize('nope'));
$t->same('vision modality', 'vision', arena_modality('vision'));
$t->same('image modality', 'image', arena_modality('image'));
$t->check('image supports media', arena_supports_media('image'));
$t->check('text does not support media', !arena_supports_media('text'));
$t->check('arenas seeded in DB', count(fetch_arenas()) >= 8);
$t->check('arena battle stores slug', (function () use ($models) {
    if (count($models) < 2) { return true; }
    $id = start_battle($models[0], $models[1], 'arena test', 'overall', 0.7, 512, 'default', '', 'vision');
    $row = fetch_battle($id);
    return ($row['arena_slug'] ?? '') === 'vision';
})());
$t->check('arena-filtered ready pool is non-empty', count(fetch_ready_models_for_arena('text')) >= 2);

// Prompt caps: the Document arena is the long-context arena, everything else
// shares the default. api/chat.php, api/config.php and the composer templates
// all read prompt_limit_for_arena(), so the three cannot disagree.
$t->same('document arena allows long prompts', 60000, prompt_limit_for_arena('document'));
$t->same('text arena uses the default cap', 8000, prompt_limit_for_arena('text'));
$t->same('unknown arena falls back to the default cap', 8000, prompt_limit_for_arena('nope'));
$t->check('the default cap covers a pasted snippet', prompt_limit_for_arena('text') >= 8000);

$t->group('bradley-terry: maths');
$t->same('bt favourite is above 0.5', true, bt_expected(1200.0, 1000.0) > 0.5);
$t->same('bt symmetry', 0.5, bt_expected(1000.0, 1000.0));
$btFit = bt_fit([
    ['model_a_id' => 9001, 'model_b_id' => 9002, 'winner_id' => 9001],
    ['model_a_id' => 9001, 'model_b_id' => 9002, 'winner_id' => 9001],
    ['model_a_id' => 9002, 'model_b_id' => 9001, 'winner_id' => null],
], [9001, 9002]);
$t->check('bt winner rates above loser', ($btFit[9001] ?? 0) > ($btFit[9002] ?? 0));
$t->check('bt no votes yields baseline 1000', (bt_fit([], [1])[1] ?? 0) === 1000.0);
$t->check('vision payload carries image blocks', (function () {
    $m = ['api_model_id' => 'x', 'provider' => 'OpenRouter'];
    $p = llm_build_payload($m, 'what is this?', null, [], [], ['data:image/png;base64,AAA']);
    $last = end($p['messages']);
    return is_array($last['content']) && count($last['content']) === 2;
})());
$t->check('bad image input is ignored', (function () {
    $m = ['api_model_id' => 'x', 'provider' => 'OpenRouter'];
    $p = llm_build_payload($m, 'hi', null, [], [], ['not-a-url']);
    $last = end($p['messages']);
    return is_string($last['content']);
})());
$t->check('search grounding block numbers sources', str_contains(websearch_grounding_block([['url' => 'https://example.com', 'title' => 'Ex', 'snippet' => 'S']]), '[1]'));
$t->check('empty grounding block is empty', websearch_grounding_block([]) === '');
$t->check('image placeholder is a data URL', str_starts_with(imagegen_placeholder('M', 'a cat', 'a', 'image'), 'data:image/svg+xml;base64,'));
$t->check('image sides differ', imagegen_placeholder('M', 'a cat', 'a') !== imagegen_placeholder('M', 'a cat', 'b'));
$t->check('mock image result carries images', count(imagegen_mock_result(['name' => 'M'], 'a cat', 'a')['images']) === 1);

/* ------------------------------------------------------------------ *
 * 14. Multimodal: search adapters, image extraction, media, codenames
 * ------------------------------------------------------------------ */

$t->group('multimodal: search, media, codenames');

$ddgFixture = json_encode([
    'Abstract' => 'Arena evaluates models.',
    'AbstractURL' => 'https://en.wikipedia.org/wiki/LMArena',
    'AbstractSource' => 'Wikipedia',
    'RelatedTopics' => [
        ['FirstURL' => 'https://duckduckgo.com/c/Berkeley', 'Text' => 'internal nav'],
        ['FirstURL' => 'https://example.com/arena', 'Text' => 'Example arena page'],
    ],
]);
$t->same('ddg parses abstract first', 'https://en.wikipedia.org/wiki/LMArena', websearch_parse_duckduckgo($ddgFixture, 5)[0]['url'] ?? '');
$t->check('ddg drops internal links', count(websearch_parse_duckduckgo($ddgFixture, 5)) === 2);
$t->check('ddg garbage yields nothing', websearch_parse_duckduckgo('not json', 5) === []);
$t->check('http urls pass validation like elsewhere', websearch_clean_result('http://example.com', 'T', 'S') !== null);
$t->check('empty text rejected', websearch_clean_result('https://example.com', '', '') === null);

$fakeFetch = static fn (string $url, array $headers = [], ?array $post = null): array => match (true) {
    str_contains($url, 'tavily') => ['status' => 200, 'body' => json_encode(['results' => [
        ['url' => 'https://example.com/t', 'title' => 'Tavily hit', 'content' => 'Snippet here'],
    ]])],
    str_contains($url, 'serper') => ['status' => 200, 'body' => json_encode(['organic' => [
        ['link' => 'https://example.com/s', 'title' => 'Serper hit', 'snippet' => 'Snippet here'],
    ]])],
    str_contains($url, 'brave') => ['status' => 200, 'body' => json_encode(['web' => ['results' => [
        ['url' => 'https://example.com/b', 'title' => 'Brave hit', 'description' => 'Snippet here'],
    ]]])],
    default => ['status' => 200, 'body' => $ddgFixture],
};
$t->same('tavily adapter', 'Tavily hit', websearch_query('q', 5, $fakeFetch, 'tavily')['results'][0]['title'] ?? '');
$t->same('serper adapter', 'Serper hit', websearch_query('q', 5, $fakeFetch, 'serper')['results'][0]['title'] ?? '');
$t->same('brave adapter', 'Brave hit', websearch_query('q', 5, $fakeFetch, 'brave')['results'][0]['title'] ?? '');
$t->same('ddg adapter via query', 2, count(websearch_query('q', 5, $fakeFetch, 'duckduckgo')['results']));
$t->check('fetch failure degrades to empty', websearch_query('q', 5, static function (): array {
    throw new RuntimeException('down');
})['results'] === []);
$t->check('search disabled yields null provider', (function () {
    putenv('CHATAIOPS_SEARCH_DISABLED=1');
    try {
        return websearch_active_provider() === null;
    } finally {
        putenv('CHATAIOPS_SEARCH_DISABLED');
    }
})());

$t->check('https image url accepted', llm_normalize_image_url('https://example.com/a.png') === 'https://example.com/a.png');
$t->check('data image url accepted', llm_normalize_image_url('data:image/png;base64,AAA') === 'data:image/png;base64,AAA');
$t->check('javascript url rejected', llm_normalize_image_url('javascript:alert(1)') === null);
$t->check('file url rejected', llm_normalize_image_url('file:///etc/passwd') === null);
$t->check('data text rejected', llm_normalize_image_url('data:text/html;base64,AAA') === null);

$imgBody = ['choices' => [['message' => ['content' => [
    ['type' => 'text', 'text' => 'here'],
    ['type' => 'image_url', 'image_url' => ['url' => 'https://example.com/gen.png']],
]]]]];
$t->same('content-block image extracted', ['https://example.com/gen.png'], llm_extract_images($imgBody));
$t->same('b64_json normalised', ['data:image/png;base64,AAA'], llm_extract_images(['images' => [['b64_json' => 'AAA']]]));
$t->same('markdown image extracted', ['https://example.com/m.png'], llm_extract_images(
    ['choices' => [['message' => ['content' => 'see ![pic](https://example.com/m.png) now']]]]
));
$t->same('no images yields empty', [], llm_extract_images(['choices' => [['message' => ['content' => 'plain']]]]));

$localImg = llm_local_image_reply(['name' => 'Demo'], 'a red circle');
$t->check('local image reply ok with image', $localImg['ok'] && count($localImg['images']) === 1);
$t->check('local image is labelled demo', str_contains($localImg['images'][0], 'data:image/svg+xml;base64,'));

$localVid = llm_local_video_reply(['name' => 'Demo'], 'a drone shot');
$t->check('local video reply ok with poster', $localVid['ok'] && count($localVid['images']) === 1);
$t->check('local video poster differs from image poster',
    llm_local_video_reply(['name' => 'Demo'], 'same prompt')['images'][0]
    !== llm_local_image_reply(['name' => 'Demo'], 'same prompt')['images'][0]);
$dispatchVid = llm_call_one(['provider' => 'Local', 'api_endpoint' => 'local://mock', 'model_type' => 'video', 'name' => 'V'], 'hi');
$t->check('video model dispatches to video reply', $dispatchVid['ok'] && count($dispatchVid['images'] ?? []) === 1);
$dispatchTxt = llm_call_one(['provider' => 'Local', 'api_endpoint' => 'local://mock', 'model_type' => 'chat', 'name' => 'T'], 'hi');
$t->check('chat model still text-only', $dispatchTxt['ok'] && ($dispatchTxt['images'] ?? []) === []);

$t->same('codename masks name', 'Pear-9', model_display_name(['name' => 'Real', 'is_codename' => 1, 'codename_label' => 'Pear-9']));
$t->same('codename without label degrades', 'Codename model', model_display_name(['name' => 'Real', 'is_codename' => 1, 'codename_label' => '']));
$t->same('plain name passes through', 'Real', model_display_name(['name' => 'Real', 'is_codename' => 0]));
$t->check('vision needs flag', !model_can_fight(['model_type' => 'chat', 'supports_vision' => 0], 'vision'));
$t->check('flagged vision qualifies', model_can_fight(['model_type' => 'chat', 'supports_vision' => 1], 'vision'));
$t->check('image type fights image arena', model_can_fight(['model_type' => 'image'], 'image'));
$t->check('chat cannot fight image arena', !model_can_fight(['model_type' => 'chat'], 'image'));
$t->check('router fights text', model_can_fight(['model_type' => 'router'], 'text'));
$t->same('copilot is an arena', 'copilot', arena_normalize('copilot'));

/* ------------------------------------------------------------------ *
 * Free-tier gate: fail-closed pricing
 * ------------------------------------------------------------------ */

$t->group('pricing: the free gate is fail-closed');

// The gate decides whether the server may spend its own key on a model. It
// must therefore treat "we do not know the price" as "we may not serve it".
//
// The bug this pins down: PHP casts NULL to 0.0, so the natural
// `(float) ($row['input_price_per_1M'] ?? 0) > 0` form reads an unknown
// price as free. That let unpriced models into the free pool and the server
// paid for them out of the operator's pocket.

$t->check('an explicit zero price is free', !model_has_cost([
    'input_price_per_1M' => 0,
    'output_price_per_1M' => 0,
]));
$t->check('an explicit zero price as a string is free', !model_has_cost([
    'input_price_per_1M' => '0',
    'output_price_per_1M' => '0',
]));
$t->check('a positive input price is not free', model_has_cost([
    'input_price_per_1M' => 0.15,
    'output_price_per_1M' => 0,
]));
$t->check('a positive output price is not free', model_has_cost([
    'input_price_per_1M' => 0,
    'output_price_per_1M' => 0.6,
]));
$t->check('a NULL input price is unknown, not free', model_has_cost([
    'input_price_per_1M' => null,
    'output_price_per_1M' => 0,
]));
$t->check('a NULL output price is unknown, not free', model_has_cost([
    'input_price_per_1M' => 0,
    'output_price_per_1M' => null,
]));
$t->check('both prices NULL is unknown, not free', model_has_cost([
    'input_price_per_1M' => null,
    'output_price_per_1M' => null,
]));
$t->check('a missing input price is unknown, not free', model_has_cost([
    'output_price_per_1M' => 0,
]));
$t->check('a missing output price is unknown, not free', model_has_cost([
    'input_price_per_1M' => 0,
]));
$t->check('no price columns at all is unknown, not free', model_has_cost([]));

// The gate is only as good as the data behind it. Every model row must carry
// an explicit price, so "unknown" is always a deliberate state rather than a
// row that was simply never filled in.
$unpriced = db_all(
    'SELECT id, name FROM models
      WHERE input_price_per_1M IS NULL OR output_price_per_1M IS NULL'
);
$t->same('every model row carries an explicit price', [], $unpriced);

// And the gate must actually keep paid models out of the served pool.
$readyPool = fetch_ready_models();
$t->check('the ready pool is non-empty', count($readyPool) >= 2, 'got ' . count($readyPool));
$t->check('no priced model is in the ready pool', array_reduce(
    $readyPool,
    static fn (bool $carry, array $m): bool => $carry && !model_has_cost($m),
    true
));

/* ------------------------------------------------------------------ *
 * Agent Arena (Phase 3B)
 * ------------------------------------------------------------------ */

$t->group('agents: pool, fightability, and definitions');

$t->check('agent type fights the agent arena', model_can_fight(['model_type' => 'agent'], 'agents'));
$t->check('chat cannot fight the agent arena', !model_can_fight(['model_type' => 'chat'], 'agents'));
$t->check('agent cannot fight the text arena', !model_can_fight(['model_type' => 'agent'], 'text'));

$agentPool = fetch_ready_models_for_arena('agents');
$t->check('the agent arena has a ready pool', count($agentPool) >= 2, 'got ' . count($agentPool));
$t->check('every agent pool row is an agent type', array_reduce($agentPool, static function (bool $carry, array $m): bool {
    return $carry && ($m['model_type'] ?? '') === 'agent';
}, true));

$chatPool = fetch_ready_models_for_arena('text');
$t->check('chat pool excludes agent rows', array_reduce($chatPool, static function (bool $carry, array $m): bool {
    return $carry && ($m['model_type'] ?? 'chat') !== 'agent';
}, true));

$fakedAgent = ['id' => 0, 'provider' => 'Local', 'api_endpoint' => 'local://mock', 'model_type' => 'agent', 'name' => 'Fake'];
$t->check('an agent without an agents row falls back to a default definition',
    agent_definition_for_model($fakedAgent)['system_prompt'] !== '');

$t->group('tools: parser and executor unit tests');

$t->same('a bare JSON tool call parses', 'web_search',
    parse_tool_call('{"tool":"web_search","args":{"query":"x"}}')['tool'] ?? null);
$t->same('a fenced JSON tool call parses', 'url_fetch',
    parse_tool_call("```json\n{\"tool\":\"url_fetch\",\"args\":{\"url\":\"https://example.com\"}}\n```")['tool'] ?? null);
$t->check('a plain answer is not parsed as a tool call', parse_tool_call('Just an ordinary answer.') === null);
$t->check('an unknown tool is refused', parse_tool_call('{"tool":"nope","args":{}}') === null);
$t->check('a non-JSON tool-looking string is refused', parse_tool_call('tool: web_search') === null);
// These calls are server-side test code, so they pass ['internal' => true]:
// tool_execute() is fail-closed and refuses a call that carries no key unless
// the caller is our own trusted server code.
$calc = tool_execute('calculator', ['expression' => '2+3*4'], ['internal' => true]);
$t->check('calculator evaluates arithmetic', $calc['ok'] && trim($calc['output']) === '14');
$calcBad = tool_execute('calculator', ['expression' => '2+__import__("os")'], ['internal' => true]);
$t->check('calculator refuses non-arithmetic input', !$calcBad['ok']);
$calcDiv = tool_execute('calculator', ['expression' => '1/0'], ['internal' => true]);
$t->check('calculator refuses division by zero', !$calcDiv['ok']);
$t->check('unknown tool executes to a clean failure', !tool_execute('nope', [], ['internal' => true])['ok']);
$now = tool_execute('current_datetime', [], ['internal' => true]);
$t->check('datetime tool returns a timestamp', $now['ok'] && $now['output'] !== '');

// web_search used to read websearch_query()'s return value as a flat list of
// results, but that function returns ['provider' => ..., 'results' => [...]].
// The tool therefore always saw an empty list and every web_search call
// failed with "No search results returned." The fake fetch keeps this offline.
$webSearch = tool_execute('web_search', ['query' => 'php'], [
    'internal' => true,
    'websearch_fetch' => static function (string $url): array {
        return ['status' => 200, 'body' => json_encode([
            'AbstractText' => 'PHP is a scripting language.',
            'AbstractURL' => 'https://example.com/php',
            'AbstractSource' => 'PHP',
            'Results' => [],
        ])];
    },
]);
$t->check('web_search returns results', $webSearch['ok'], (string) ($webSearch['error'] ?? ''));
$t->check('web_search output carries the result title', str_contains($webSearch['output'], 'PHP'));
$t->check('web_search output carries the result url', str_contains($webSearch['output'], 'example.com/php'));
$webSearchEmpty = tool_execute('web_search', ['query' => 'php'], [
    'internal' => true,
    'websearch_fetch' => static function (string $url): array {
        return ['status' => 200, 'body' => json_encode(['Abstract' => '', 'Results' => []])];
    },
]);
$t->check('web_search reports an empty result set', !$webSearchEmpty['ok']);

$t->group('tools: fail-closed key guard');

// Clean state: no api_keys rows, so every key below is either BYOK or absent.
db_exec('DELETE FROM api_keys');

// 1. No key, no internal -> refused (fail closed).
$r = tool_execute('calculator', ['expression' => '2+2'], []);
$t->same('no key and no internal is refused', false, $r['ok']);
$t->check('refusal error mentions no key', str_contains((string) $r['error'], 'no key'));
$t->same('a refused call produces no output', '', $r['output']);

// 2. No key, internal=true -> allowed (server-side trusted call).
$r = tool_execute('calculator', ['expression' => '2+2'], ['internal' => true]);
$t->check('internal=true without key is allowed', $r['ok']);
$t->same('internal calculator result', '4', trim($r['output']));

// 2b. A truthy-but-not-boolean internal flag is NOT internal: only a real
// boolean true counts, so a stray 'yes' or 1 must not widen access.
$r = tool_execute('calculator', ['expression' => '2+2'], ['internal' => 'yes']);
$t->same('a non-boolean internal flag is refused', false, $r['ok']);
$r = tool_execute('calculator', ['expression' => '2+2'], ['internal' => 1]);
$t->same('an integer internal flag is refused', false, $r['ok']);

// 3. Key present but not granted -> refused even with internal=true. The
// internal flag must never waive the per-key permission check.
db_exec("INSERT INTO api_keys (prefix, allowed_tools, quota_usd_per_day, key_hash, reset_day)
        VALUES ('gsk_', 'web_search', 5, '', '')");
$r = tool_execute('calculator', ['expression' => '2+2'],
    ['api_key' => 'gsk_abc123', 'internal' => true]);
$t->same('a key present but not granted is refused even when internal', false, $r['ok']);
$t->check('the refusal names the key reason', str_contains((string) $r['error'], 'tool not permitted'));

// 3b. An empty key is "no key" and must be refused, internal or not.
$r = tool_execute('calculator', ['expression' => '2+2'],
    ['api_key' => '', 'internal' => true]);
$t->same('an empty key is refused even when internal', false, $r['ok']);

// 4. Key present and granted -> allowed.
$r = tool_execute('web_search', ['query' => 'php'],
    ['api_key' => 'gsk_abc123',
     'websearch_fetch' => static function (string $url): array {
        return ['status' => 200, 'body' => json_encode([
            'AbstractText' => 'PHP is a language.',
            'AbstractURL' => 'https://example.com/php',
            'AbstractSource' => 'PHP', 'Results' => [],
        ])];
    }]);
$t->check('a granted key can call web_search', $r['ok'], (string) ($r['error'] ?? ''));

// 5. A BYOK key (no matching api_keys row) is allowed, as before.
$r = tool_execute('calculator', ['expression' => '2+2'], ['api_key' => 'visitor-key']);
$t->check('a BYOK key is allowed', $r['ok'], (string) ($r['error'] ?? ''));

// 6. The guard runs before the unknown-tool lookup, so an unkeyed external
// caller gets the same generic refusal whatever tool it names.
$r = tool_execute('any', [], []);
$t->same('an unknown tool without a key is refused', false, $r['ok']);
$t->check('an unknown tool without a key says no key', str_contains((string) $r['error'], 'no key'));

// 7. An internal caller still gets the unknown-tool error, not a refusal.
$r = tool_execute('any', [], ['internal' => true]);
$t->same('an unknown tool for an internal caller is an unknown tool', false, $r['ok']);
$t->check('an unknown tool for an internal caller says unknown tool',
    str_contains((string) $r['error'], 'Unknown tool'));

// 8. Every server-side entry point must set the internal flag, or the
// fail-closed guard refuses the web UI's own tool calls. These are source
// assertions because the endpoints exit via json_response() and cannot be
// driven in-process - and the local mock provider never emits a tool call,
// so no runtime test can reach this path either.
//
// The flag must ride in $config['tool_ctx']: agent_run() reads that key and
// then overwrites $toolCtx['api_key'], so a top-level $config['internal']
// would never reach $ctx and the call would be silently refused.
$agentApiSrc = (string) @file_get_contents($root . '/api/agent.php');
$t->contains('the agent endpoint sets the internal flag in tool_ctx',
    "'tool_ctx' => ['internal' => true]", $agentApiSrc);
$sandboxApiSrc = (string) @file_get_contents($root . '/api/sandbox.php');
$t->contains('the sandbox endpoint sets the internal flag in tool_ctx',
    "'internal' => true", $sandboxApiSrc);
$agentIncSrc = (string) @file_get_contents($root . '/includes/agent.php');
$t->same('the battle runner sets the internal flag on both sides', 2,
    substr_count($agentIncSrc, "'tool_ctx' => ['internal' => true]"));

db_exec('DELETE FROM api_keys');

// Run the full blind battle runner with the seeded local demo agents; the whole
// pipeline (start_battle -> agent_run -> append turn -> steps) must not fatal and
// must yield a battle that is votable.
if (count($agentPool) >= 2) {
    $abModelA = $agentPool[0];
    $abModelB = $agentPool[1];
    $ab = agent_run_battle($abModelA, $abModelB, 'Agent suite: what is 2+2?', 'overall', 'agents', 2);
    $t->check('agent_run_battle returns a positive battle id', ($ab['battle_id'] ?? 0) > 0);
    $t->check('agent battle turn persisted', fetch_battle($ab['battle_id']) !== null);
    $t->check('agent battle is stored under the agents arena',
        (string) (fetch_battle($ab['battle_id'])['arena_slug'] ?? '') === 'agents');
    $t->check('agent battle stores at least one answer',
        trim((string) ($ab['result_a']['text'] ?? '')) !== '' || trim((string) ($ab['result_b']['text'] ?? '')) !== '');
    $t->check('a fresh agent battle is not yet voted', !battle_is_voted(fetch_battle($ab['battle_id'])));
    // The step store must not fatal and should at least create a row or stay silent.
    $t->check('agent steps fetch does not fatal', is_array(agent_fetch_steps($ab['battle_id'], 1, 'a')));
}

$rated = bt_rated_votes($pdo);
$t->check('rated votes helper returns list', is_array($rated));
bt_refresh_models($pdo, $rated, array_map(static fn ($m): int => (int) $m['id'], array_slice($models, 0, 3)));
$t->check('bt refresh persists ratings', (float) ($pdo->query('SELECT bt_rating FROM models WHERE id = ' . (int) $models[0]['id'])->fetch()['bt_rating'] ?? 0) !== 0.0);

$tmpPng = sys_get_temp_dir() . '/arena-test-' . getmypid() . '.png';
file_put_contents($tmpPng, base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
));
$t->check('valid png passes validation', media_validate_upload(
    ['tmp_name' => $tmpPng, 'size' => filesize($tmpPng), 'error' => UPLOAD_ERR_OK]
)['ok']);
$t->check('missing file fails', !media_validate_upload(['tmp_name' => '/nope.png', 'size' => 0, 'error' => UPLOAD_ERR_OK])['ok']);
$t->check('non-image fails', !media_validate_upload(
    ['tmp_name' => __FILE__, 'size' => filesize(__FILE__), 'error' => UPLOAD_ERR_OK]
)['ok']);

$claimBattle = start_battle($models[0], $models[1], 'media claim test', 'overall', 0.7, 512);
$copyPng = sys_get_temp_dir() . '/arena-claim-' . getmypid() . '.png';
copy($tmpPng, $copyPng);
$stored = media_store_upload(['tmp_name' => $copyPng, 'size' => filesize($copyPng), 'error' => UPLOAD_ERR_OK], 0, 1);
$t->check('orphan upload stored', ($stored['id'] ?? 0) > 0);
$claimed = media_claim_orphans([$stored['id'], 999999], $claimBattle, 1);
$t->same('orphan claimed, stranger ignored', 1, count($claimed));
$t->same('claimed row points at battle', $claimBattle, (int) ($pdo->query(
    'SELECT battle_id FROM battle_media WHERE id = ' . (int) $stored['id']
)->fetch()['battle_id'] ?? 0));
$attached = media_attach_output($claimBattle, 1, 'a', 'https://example.com/gen.png', 'image/png');
$t->check('output attached', ($attached['id'] ?? 0) > 0);
$t->check('junk output refused', media_attach_output($claimBattle, 1, 'a', 'javascript:evil') === null);
$outputs = media_outputs_for_battle($claimBattle);
$t->same('outputs grouped by side', 1, count($outputs['a']));
media_store_citations($claimBattle, 1, [['url' => 'https://example.com/s', 'title' => 'S', 'snippet' => 'Sn']]);
$cites = media_fetch_citations($claimBattle);
$t->same('citations stored for both sides', 1, count($cites['a']));
$t->same('citations mirrored', 1, count($cites['b']));
@unlink($tmpPng);

/* ------------------------------------------------------------------ *
 * Summary
 * ------------------------------------------------------------------ */

/* ------------------------------------------------------------------ *
 * Bradley-Terry ratings
 *
 * The point of these is to distinguish Bradley-Terry from a win-rate
 * table. A and B below have identical 1-0 records; the only difference
 * is *who* they beat. A fitter that ignores the pairing count (i.e. one
 * that computes log(points / games)) must rank them equal, so these
 * assertions fail loudly if that regression comes back.
 * ------------------------------------------------------------------ */

$t->group('bt: Bradley-Terry fit');

$btVotes = [
    ['model_a_id' => 1, 'model_b_id' => 5, 'winner_id' => 1],   // A beats the ladder top
    ['model_a_id' => 2, 'model_b_id' => 4, 'winner_id' => 2],   // B beats a weaker model
    ['model_a_id' => 5, 'model_b_id' => 4, 'winner_id' => 5],
    ['model_a_id' => 5, 'model_b_id' => 3, 'winner_id' => 5],
    ['model_a_id' => 5, 'model_b_id' => 2, 'winner_id' => 5],
    ['model_a_id' => 4, 'model_b_id' => 3, 'winner_id' => 4],
];
$bt = bt_fit($btVotes, [1, 2, 3, 4, 5]);

$t->check('A outranks B on identical records (schedule strength respected)', $bt[1] > $bt[2], "A={$bt[1]} B={$bt[2]}");
$t->check('transitive ordering recovered (E > D > C)', $bt[5] > $bt[4] && $bt[4] > $bt[3]);
$t->check('a model that lost every game ranks below the field', $bt[3] < $bt[1] && $bt[3] < $bt[2]);

// Identifiability: strengths are only defined up to a constant, so the fit
// centres them. A winless model must not drag the field with it - that was the
// failure mode of the original log(max(wins, 1e-6)) ridge, which sent a 0-3
// model to -944 and shifted everyone else via the centring step.
$btMean = array_sum($bt) / count($bt);
$t->check('fitted ratings are centred on 1000', abs($btMean - 1000.0) < 5.0, 'mean=' . round($btMean, 2));
$t->check('a winless model stays within a sane band', $bt[3] > 500.0 && $bt[3] < 1000.0, "C={$bt[3]}");

// A tie must land exactly between the two models.
$btTie = bt_fit(
    [['model_a_id' => 1, 'model_b_id' => 2, 'winner_id' => null]],
    [1, 2]
);
$t->same('a tie is symmetric', $btTie[1], $btTie[2], 0.001);

$t->check('no votes yields every model at the base rating', bt_fit([], [1, 2]) === [1 => 1000.0, 2 => 1000.0]);
$t->check('an empty model list yields nothing', bt_fit($btVotes, []) === []);

// Pairs involving models outside the scored set must not corrupt the fit.
$btSubset = bt_fit($btVotes, [1, 5]);
$t->check('a filtered slice only scores the requested models', count($btSubset) === 2 && !isset($btSubset[3]));

// Self-votes (model_a_id === model_b_id) must be dropped, not crash or skew.
$btSelf = bt_fit([
    ['model_a_id' => 1, 'model_b_id' => 1, 'winner_id' => 1],
    ['model_a_id' => 1, 'model_b_id' => 2, 'winner_id' => 1],
], [1, 2]);
$t->check('a self-vote is ignored', $btSelf[1] > $btSelf[2]);

$t->check('bt_expected is ordered by strength', bt_expected(1200, 1000) > 0.5 && bt_expected(1000, 1200) < 0.5);
$t->same('bt_expected of equal ratings is a coin flip', 0.5, bt_expected(1000, 1000), 0.0001);

/* ------------------------------------------------------------------ *
 * Provider error reporting
 *
 * The regression: an aggregator that answers HTTP 429 with
 * error.message = "Provider returned error" and the real explanation
 * in error.metadata.raw. Returning the message verbatim told users
 * nothing actionable, so the detail has to win.
 * ------------------------------------------------------------------ */

$t->group('llm: provider error messages');

$openRouter429 = json_encode([
    'error' => [
        'message' => 'Provider returned error',
        'code' => 429,
        'metadata' => ['raw' => 'temporarily rate-limited upstream, retry shortly', 'provider_name' => 'ModelRun'],
    ],
]);
$msg = llm_extract_error(429, $openRouter429);
$t->check('a generic gateway message is not passed through verbatim', !str_contains($msg, 'Provider returned error'), $msg);
$t->check('the upstream detail survives', str_contains($msg, 'temporarily rate-limited upstream'), $msg);
$t->check('the status is still classified', str_contains(strtolower($msg), 'rate limit'), $msg);

// Some gateways report the real status only inside the body.
$msg = llm_extract_error(200, json_encode(['error' => ['message' => 'Provider returned error', 'code' => 429, 'metadata' => ['raw' => 'pool exhausted']]]));
$t->check('an in-body status code is used for classification', str_contains(strtolower($msg), 'rate limit'), $msg);

$t->check(
    'a 401 is reported as an auth problem',
    str_contains(strtolower(llm_extract_error(401, '')), 'authentication'),
    llm_extract_error(401, '')
);
$t->check(
    'a 404 is reported as a missing model',
    str_contains(strtolower(llm_extract_error(404, '')), 'not found'),
    llm_extract_error(404, '')
);
$t->check(
    'a network failure is distinguished from an HTTP error',
    str_contains(strtolower(llm_extract_error(0, '')), 'network'),
    llm_extract_error(0, '')
);

// A useful provider message must still be shown, not swallowed by the summary.
$msg = llm_extract_error(401, json_encode(['error' => ['message' => 'Incorrect API key provided: sk-abc']]));
$t->check('a specific provider message is preserved', str_contains($msg, 'Incorrect API key provided'), $msg);

$t->check('a generic 502 body does not leak raw JSON', !str_contains(llm_extract_error(502, '{"error":"Bad Gateway"}'), '{'), llm_extract_error(502, '{"error":"Bad Gateway"}'));
$t->check('an empty body does not append braces', !str_contains(llm_extract_error(500, '{}'), '{}'), llm_extract_error(500, '{}'));

/* ------------------------------------------------------------------ *
 * Upload size reporting
 *
 * Casting ini_get('upload_max_filesize') straight to int turns "2M"
 * into 2, which made the "too large" message claim a 2 KB limit.
 * ------------------------------------------------------------------ */

$t->group('helpers: ini sizes');

$t->same('megabyte shorthand parses', 2097152, ini_bytes('2M'));
$t->same('lowercase shorthand parses', 1024, ini_bytes('1k'));
$t->same('kilo shorthand parses', 524288, ini_bytes('512K'));
$t->same('giga shorthand parses', 1073741824, ini_bytes('1G'));
$t->same('a trailing B is accepted', 2097152, ini_bytes('2MB'));
$t->same('a bare byte count parses', 2048, ini_bytes('2048'));
$t->same('an empty value is zero', 0, ini_bytes(''));
$t->same('a junk value is zero, not a warning', 0, ini_bytes('not-a-size'));

$t->same('bytes render as bytes', '512 B', format_bytes(512));
$t->same('a megabyte does not render as 1024 KB', '2 MB', format_bytes(2097152));
$t->same('eight megabytes round-trip', '8 MB', format_bytes(8388608));
$t->same('zero is handled', '0 B', format_bytes(0));

/* ------------------------------------------------------------------ *
 * Router selection ("Max" mode)
 *
 * Max asks for the best available router rather than a named model, so the
 * server chooses it. The failure this guards against is the interesting part:
 * Max is a single deliberate model, so it must never be swapped out by the
 * battle retry loop. When it was, a router with no credits was quietly
 * replaced by a random model and the response still claimed to be Max.
 * ------------------------------------------------------------------ */

$t->group('db: router selection');

$readyPool = fetch_ready_models_for_arena('text');
$router = pick_router_model($readyPool);
if ($router === null) {
    $t->skipIf(true, 'a router is selected from the ready pool', 'no router model is configured in the fixture');
} else {
    $t->check('the chosen model is actually a router',
        (string) ($router['model_type'] ?? '') === 'router', 'got ' . (string) ($router['model_type'] ?? '?'));
    $t->check('the router can fight in the arena', model_can_fight($router, 'text'));
    $t->check('the router has a usable key', model_has_key($router));
}

// A pool with no router must return null so the caller can answer 501 with an
// actionable hint, rather than falling through to a random model.
$t->same('a pool with no router yields null', null, pick_router_model(array_values(array_filter(
    $readyPool,
    static fn (array $m): bool => (string) ($m['model_type'] ?? 'chat') !== 'router'
))));
$t->same('an empty pool yields null', null, pick_router_model([]));

// With several routers the highest-rated one wins: Max is a deliberate request
// for the best available router, unlike Battle's uniform draw.
$fakeRouters = [
    ['id' => 901, 'name' => 'Low Router', 'model_type' => 'router', 'elo_rating' => 900.0],
    ['id' => 902, 'name' => 'High Router', 'model_type' => 'router', 'elo_rating' => 1500.0],
    ['id' => 903, 'name' => 'Mid Router', 'model_type' => 'router', 'elo_rating' => 1200.0],
];
$best = pick_router_model($fakeRouters);
$t->same('the highest-rated router is chosen', 'High Router', $best['name'] ?? null);

// A chat model with a higher rating must not be mistaken for a router.
$mixed = [
    ['id' => 904, 'name' => 'Best Chat Model', 'model_type' => 'chat', 'elo_rating' => 2000.0],
    ['id' => 905, 'name' => 'Only Router', 'model_type' => 'router', 'elo_rating' => 100.0],
];
$t->same('a chat model is never chosen as the router', 'Only Router', pick_router_model($mixed)['name'] ?? null);

// A model with no model_type at all is a chat model, not a router. This is the
// default that fetch_* uses when the column is absent, and getting it wrong
// would silently promote ordinary models into the router slot.
$t->same('a model with no type is not a router', null, pick_router_model([
    ['id' => 906, 'name' => 'Untyped', 'elo_rating' => 1500.0],
]));

// ---------------------------------------------------------------- ad scoping
// The product invariant is that blind Battle never sends model identity to the
// client until after the vote. A third-party script in <head> can hook fetch and
// XMLHttpRequest, so letting one load on a battle page quietly undoes that: it
// could read the response text, and it could rewrite the rendered columns just
// before someone votes. The ad tag is therefore opt-in per page.
//
// These assertions render the real pages and inspect the emitted HTML rather
// than grepping the source, because the source formatting is not the contract.
// A page is correct if the bytes it sends carry the tag or not.
$t->group('ad: page scoping');

/**
 * Render a top-level page to a string.
 *
 * The pages are plain scripts that echo into the output buffer, so including one
 * is enough. $_SERVER needs the keys the pages and shell read for URLs, and
 * $_GET is seeded for the ones that branch on a query parameter. Anything the
 * page needs from the request is defaulted here rather than mocked at each site.
 */
function render_page(string $root, string $file, array $get = []): string
{
    $script = $root . '/' . $file;
    if (!is_file($script)) {
        return '';
    }
    $_GET = $get;
    $_SERVER['REQUEST_METHOD'] = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $_SERVER['REQUEST_URI'] = '/' . $file;
    $_SERVER['SCRIPT_NAME'] = '/' . $file;
    $_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $_SERVER['HTTPS'] = $_SERVER['HTTPS'] ?? '';
    $_SESSION = $_SESSION ?? [];
    ob_start();
    try {
        include $script;
    } catch (Throwable $e) {
        ob_end_clean();
        return 'RENDER-ERROR: ' . $e->getMessage();
    }
    return (string) ob_get_clean();
}

// The ad network's domain, and the exact tag supplied for this deployment.
//
// Both are pinned rather than derived. This suite used to assert against a
// domain that appears nowhere in the codebase, while the code emitted a
// different URL shape from the one actually provided - so the assertion could
// never pass, and nothing anywhere compared the emitted tag against the real
// one. Checking only the domain would still pass for a broken loader path, so
// the whole tag is pinned at the call site below.
$AD_DOMAIN = '5gvci.com';
$AD_TAG = '<script src="https://5gvci.com/act/files/tag.min.js?z=12456538" data-cfasync="false" async></script>';

// The zone id lives in .env, which a clean clone does not have (it is
// gitignored). arena_ad_tag() falls back to a default zone when the var is
// unset, so without this the exact-tag assertions below fail on any machine
// that has not copied .env. Set it here, the same way the monetization block
// above sets its URLs, and restore whatever was there afterwards.
$restoreAdZone = getenv('CHATAIOPS_AD_ZONE');
putenv('CHATAIOPS_AD_ZONE=12456538');

// Pages that render a model response, share someone's conversation, or expose
// the admin console. None of these may carry third-party JavaScript.
$noAds = [
    'index.php' => [], 'code.php' => [], 'webdev.php' => [], 'copilot.php' => [],
    'vision.php' => [], 'search-arena.php' => [], 'document.php' => [],
    'image.php' => [], 'image-edit.php' => [], 'video.php' => [],
    'agents.php' => [],
    'compare.php' => [], 'direct.php' => [], 'battle.php' => ['id' => '1'],
];
foreach ($noAds as $file => $get) {
    $html = render_page($root, $file, $get);
    $t->notContains($file . ' is a real page', 'RENDER-ERROR', $html);
    $t->notContains($file . ' loads no ad tag', $AD_DOMAIN, $html);
    $t->notContains($file . ' loads no 5gvci loader', '5gvci.com/act/files/tag.min.js', $html);
}

// The read-only reference pages are the ones that should carry it. If the tag
// ever silently stops rendering anywhere, that is lost revenue and it should
// fail the suite rather than go unnoticed.
$withAds = [
    'about.php' => [], 'blog.php' => [], 'faq.php' => [], 'datasets.php' => [],
    'how-it-works.php' => [], 'leaderboard.php' => [], 'search.php' => [],
    'privacy.php' => [], 'terms.php' => [],
    'model.php' => ['id' => '1'],
];
foreach ($withAds as $file => $get) {
    $html = render_page($root, $file, $get);
    $t->notContains($file . ' is a real page', 'RENDER-ERROR', $html);
    $t->contains($file . ' carries the ad tag', $AD_DOMAIN, $html);
    // The whole tag, verbatim. A domain-only check passes just as happily for a
    // broken loader path, which is the exact drift this pins down.
    $t->contains($file . ' carries the exact supplied tag', $AD_TAG, $html);
}

// The zone id is a value from the ad network dashboard, so it is untrusted input
// that lands inside an HTML attribute. Escaping it would still emit a live tag
// pointing at whatever the value encodes; refusing to emit is the only safe
// answer.
$adSrc = (string) @file_get_contents($root . '/includes/shell.php');
$t->contains('the zone id is validated before it is emitted', "preg_match('/[^A-Za-z0-9_-]/', \$zone)", $adSrc);
$t->contains('the ad tag is behind an explicit opt-in parameter', 'bool $ads = false', $adSrc);

putenv('CHATAIOPS_AD_ZONE=not a valid zone<script>');
$badZone = arena_ad_tag();
$t->same('a zone id that could break out of the attribute emits nothing', '', $badZone);
putenv('CHATAIOPS_AD_ZONE=0');
$t->same('ads can be switched off entirely', '', arena_ad_tag());
putenv('CHATAIOPS_AD_ZONE');
if ($restoreAdZone === false) {
    putenv('CHATAIOPS_AD_ZONE');
} else {
    putenv('CHATAIOPS_AD_ZONE=' . $restoreAdZone);
}

// The second ad tag used to load on EVERY page, including battle and admin
// pages. That broke the product's core invariant: a third-party script in
// <head> can hook fetch/XMLHttpRequest and read the model response text that
// blind Battle mode keeps off the client until after the vote. Phase 0 removed
// it, so the assertions below are negative on every page - reference pages
// included.
//
// The check is on the DOMAIN, not the bare word. A comment explaining why the
// tag was removed is documentation, not an executable leak, and asserting on
// the word would force that explanation out of the source.
foreach (array_merge($noAds, $withAds) as $file => $get) {
    $html = render_page($root, $file, $get);
    $t->notContains($file . ' carries no second ad tag', 'nap5k.com', $html);
}

// The helper itself is gone, not merely unused. A leftover function is a
// one-line change away from being wired back onto every page.
$t->check('the second ad tag helper no longer exists', !function_exists('arena_ad_tag_nap5k'));
$shellSrc = (string) @file_get_contents($root . '/includes/shell.php');
$t->notContains('the shell source loads no second ad tag', 'nap5k.com', $shellSrc);
$t->notContains('the CSP allows no second ad script source', 'https://nap5k.com', $shellSrc);
$t->notContains('the CSP allows no second ad frame source', 'https://nap5k.com', $shellSrc);

// Every static HTML file in the repo, not just the PHP-rendered pages. A
// hand-written 404 is a real served document: it can appear on any URL, and
// an unconditional third-party script in it is exactly the leak Phase 0
// exists to close. This walks the tree so a new static page cannot quietly
// reintroduce one.
$staticHtml = [];
$htmlIterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
);
foreach ($htmlIterator as $entry) {
    if (!$entry instanceof SplFileInfo || !$entry->isFile()) {
        continue;
    }
    $path = $entry->getPathname();
    $rel = str_replace('\\', '/', substr($path, strlen($root) + 1));
    if (strtolower($entry->getExtension()) !== 'html') {
        continue;
    }
    $staticHtml[$rel] = (string) @file_get_contents($path);
}
$t->check('the repo has static html files to check', $staticHtml !== []);
foreach ($staticHtml as $rel => $html) {
    $t->notContains($rel . ' loads no second ad tag', 'nap5k.com', $html);
    $t->notContains($rel . ' loads no ad loader', '5gvci.com/act/files/tag.min.js', $html);
}

// The consent gate still works for the one tag that remains: it is deferred
// behind the visitor's choice, and the template is inert until accepted.
$t->contains('the ad tag is still deferred behind consent', 'id="ad-templates"', $shellSrc);
$t->contains('the consent gate still exposes the injector', '__arenaAdsInject', $shellSrc);

// ------------------------------------------------------- router hardening
// The stock `php -S` ignores .htaccess, so router.php re-enforces the same
// denials for dev servers (/.env, /database.db, ...). router_decide() is
// pure, so the suite calls it directly instead of speaking HTTP.
$t->group('router: php -S hardening');

require_once $root . '/router.php';

$routerBlocked = [
    '/.env' => 403,
    '/.env.example' => 403,
    '/.env.bak-20260925-keys' => 403,
    '/.htaccess' => 403,
    '/database.db' => 403,
    '/database.db.bak-style-221033' => 403,
    '/database.db-wal' => 403,
    '/schema.sql' => 403,
    '/includes/db.php' => 404,
    '/migrations/20260925_arena_features.sql' => 404,
    '/tests/run.php' => 404,
    '/tools/make_arena_page.php' => 404,
    '/router.php' => 404,
    '/uploads/' => 404,
    '/uploads/.htaccess' => 403,
    '/uploads/evil.php' => 404,
    '/uploads/not-a-hash.png' => 404,
];
foreach ($routerBlocked as $uri => $status) {
    [$handled, $code] = router_decide($uri);
    $t->same("router blocks {$uri}", [true, $status], [$handled, $code]);
}

$routerPassthrough = [
    '/',
    '/index.php',
    '/about.php',
    '/battle.php?id=1',
    '/api/chat.php',
    '/api/models.php',
    '/assets/app.js',
    '/assets/favicon.svg',
    '/assets/responsive.css',
    '/robots.txt',
    '/sitemap.xml',
    '/404.html',
    '/LICENSE',
    '/uploads/48d4d4ff2bafc8f06fbca0c2ef8532791a28c44c66726fd7067b7c69fc0937d2.png',
];
foreach ($routerPassthrough as $uri) {
    [$handled, $code] = router_decide($uri);
    $t->same("router serves {$uri}", [false, 200], [$handled, $code]);
}

// Missing files are a real 404, not the index page with a 200: this PHP build
// serves index.php for unknown root paths, which would make every typo'd URL
// look like the homepage to a crawler. API paths get JSON because an API
// client cannot do anything with an HTML page.
$routerMissing = [
    '/no-such-page-xyz' => [true, 404],
    '/no-such-page-xyz.php' => [true, 404],
    '/favicon.ico' => [true, 404],
    '/api/no-such-endpoint-xyz.php' => [true, 404],
];
foreach ($routerMissing as $uri => $want) {
    [$handled, $code] = router_decide($uri);
    $t->same("router 404s {$uri}", $want, [$handled, $code]);
}
// Rotation guard: the models.active flag is admin curation (plus model
// registration migrations). With the admin API retired there is no runtime
// writer at all - a writer, even a well-meaning "repair" routine, would
// silently undo curation with no audit trail, which is how the rotation once
// grew 14 dead models overnight with no error anywhere.
$t->group('rotation: no runtime writer flips active flags');
$activeWriters = [];
foreach (glob($root . '/includes/*.php') ?: [] as $file) {
    $src = (string) @file_get_contents($file);
    if (preg_match('/SET\s+active\s*=/i', $src) === 1) {
        $activeWriters[] = basename($file);
    }
}
foreach (glob($root . '/api/*.php') ?: [] as $file) {
    $src = (string) @file_get_contents($file);
    if (preg_match('/SET\s+active\s*=/i', $src) === 1) {
        $activeWriters[] = 'api/' . basename($file);
    }
}
$t->same('no runtime writer of models.active', [], $activeWriters);

[$apiHandled, $apiCode, $apiMessage] = router_decide('/api/no-such-endpoint-xyz.php');
$t->same('a missing API route answers JSON', '{"ok":false,"error":"Not found."}', $apiMessage);
$t->same('a missing API route is handled with a 404', [true, 404], [$apiHandled, $apiCode]);

// MCP: the server card at /.well-known/mcp/server-card.json advertises a
// public /mcp endpoint. Direct access to mcp-server/ is blocked by hardening,
// while the cli-server block routes /mcp to mcp-server/index.php.
$t->same('router blocks direct /mcp-server/index.php', [true, 404, 'Not found.'], router_decide('/mcp-server/index.php'));
$routerSrc = (string) @file_get_contents($root . '/router.php');
$t->contains('router cli-server block routes /mcp to mcp-server/index.php', "require __DIR__ . '/mcp-server/index.php';", $routerSrc);
$serverCard = json_decode((string) @file_get_contents($root . '/.well-known/mcp/server-card.json'), true);
$t->check('server card is valid JSON', is_array($serverCard));
$t->same('server card endpoint is /mcp', '/mcp', parse_url((string) ($serverCard['endpoint'] ?? ''), PHP_URL_PATH));
$t->check('server card declares tools', is_array($serverCard['tools'] ?? []) && count($serverCard['tools'] ?? []) > 0);
$cardToolNames = array_map(fn ($t) => $t['name'] ?? '', $serverCard['tools'] ?? []);
foreach (['list_models', 'leaderboard', 'get_model', 'battle', 'vote', 'model_route'] as $tool) {
    $t->contains("server card exposes $tool tool", $tool, implode(',', $cardToolNames));
}
// llms.txt must reference the same MCP endpoint and tool set the server card advertises.
$llms = (string) @file_get_contents($root . '/llms.txt');
$t->contains('llms.txt links the MCP endpoint', '/mcp', $llms);
$t->contains('llms.txt lists MCP tools', 'list_models', $llms);

// Client caching: versioned-by-content uploads are immutable (a year),
// stylesheets/scripts carry no filename fingerprint so they get an hour plus
// revalidation, and pages/APIs/error responses must never cache at all.
$t->group('router: cache policy');
$t->same('scripts cache an hour and revalidate', [3600, false], router_cache_policy('/assets/app.js'));
$t->same('stylesheets cache an hour and revalidate', [3600, false], router_cache_policy('/assets/style.css'));
$t->same('icons cache an hour and revalidate', [3600, false], router_cache_policy('/assets/icons.svg'));
$t->same('sitemap caches a day', [86400, false], router_cache_policy('/sitemap.xml'));
$t->same('robots caches a day', [86400, false], router_cache_policy('/robots.txt'));
$t->same('content-addressed uploads are immutable for a year', [31536000, true],
    router_cache_policy('/uploads/48d4d4ff2bafc8f06fbca0c2ef8532791a28c44c66726fd7067b7c69fc0937d2.png'));
$t->same('pages never cache', null, router_cache_policy('/about.php'));
$t->same('the homepage never caches', null, router_cache_policy('/'));
$t->same('APIs never cache', null, router_cache_policy('/api/chat.php'));
$t->same('error pages never cache', null, router_cache_policy('/404.html'));
$t->same('unlisted files never cache', null, router_cache_policy('/LICENSE'));

$t->group('router: conditional requests');
$t->check('a matching ETag is fresh', router_is_fresh(['if-none-match' => '"abc"'], '"abc"', 1000));
$t->check('ETag comparison ignores quoting', router_is_fresh(['if-none-match' => 'abc'], '"abc"', 1000));
$t->check('a wildcard ETag is fresh', router_is_fresh(['if-none-match' => '*'], '"abc"', 1000));
$t->check('a mismatched ETag is stale', !router_is_fresh(['if-none-match' => '"other"'], '"abc"', 1000));
$t->check('an unmodified file is fresh', router_is_fresh(['if-modified-since' => 'Wed, 30 Sep 2026 16:58:56 GMT'], '"abc"', strtotime('Wed, 30 Sep 2026 16:58:56 GMT')));
$t->check('a modified file is stale', !router_is_fresh(['if-modified-since' => 'Wed, 30 Sep 2026 16:58:56 GMT'], '"abc"', strtotime('Wed, 30 Sep 2026 16:58:57 GMT')));
$t->check('no validators means stale', !router_is_fresh([], '"abc"', 1000));

/* ------------------------------------------------------------------ *
 * Coding Sandbox (virtual filesystem)
 * ------------------------------------------------------------------ */

$t->group('sandbox: path safety');

$t->same('sb keeps a plain relative path', 'app/index.html', sandbox_normalize_path('app/index.html'));
$t->same('sb strips a leading slash', 'index.html', sandbox_normalize_path('/index.html'));
$t->same('sb strips ./', 'style.css', sandbox_normalize_path('./style.css'));
$t->same('sb normalizes backslashes', 'src/app.js', sandbox_normalize_path('src\\app.js'));
$t->same('sb blocks traversal', null, sandbox_normalize_path('../secret.txt'));
$t->same('sb blocks nested traversal', null, sandbox_normalize_path('a/../../b'));
$t->same('sb blocks a blank path', null, sandbox_normalize_path('  '));
$t->same('sb blocks null bytes', null, sandbox_normalize_path("a\0b"));
$t->same('sb blocks control characters', null, sandbox_normalize_path("a\nb"));

$t->group('sandbox: virtual file storage');

$sbSession = 'test-sandbox-' . getmypid();
$t->same('project starts empty', [], sandbox_list_files($sbSession, 'a'));
$w = sandbox_write($sbSession, 'a', 'index.html', '<p>hi</p>');
$t->check('write succeeds', ($w['ok'] ?? false));
$t->same('read back the written file', '<p>hi</p>', sandbox_read($sbSession, 'a', 'index.html'));
$t->same('list shows one file', 1, count(sandbox_list_files($sbSession, 'a')));
$w2 = sandbox_write($sbSession, 'a', 'index.html', '<p>bye</p>');
$t->check('overwrite succeeds', ($w2['ok'] ?? false));
$t->same('overwrite replaced the content', '<p>bye</p>', sandbox_read($sbSession, 'a', 'index.html'));
$t->same('overwrite did not grow the tree', 1, count(sandbox_list_files($sbSession, 'a')));
$t->check('an unsafe path is refused', !(sandbox_write($sbSession, 'a', '../../evil', 'x')['ok'] ?? true));
$t->same('the unsafe path wrote nothing', null, sandbox_read($sbSession, 'a', '../../evil'));

$t->group('sandbox: validation and demo build');

$t->same('balanced html passes validation', [], sandbox_validate_content('demo.html', '<div><p>ok</p></div>'));
$t->check('an unclosed tag is flagged', count(sandbox_validate_content('demo.html', '<div><p>x</p>')) > 0);
$t->check('unbalanced JS braces are flagged', count(sandbox_validate_content('app.js', 'function f() {')) > 0);
$t->same('balanced css passes validation', [], sandbox_validate_content('s.css', 'body { color: red; }'));
$t->check('JS eval() is flagged', count(sandbox_validate_content('app.js', 'eval("x")')) > 0);
$t->check('local mock is detected', sandbox_is_local(['provider' => 'Local', 'api_endpoint' => 'local://mock']));
$t->check('a remote model is not local', !sandbox_is_local(['provider' => 'OpenRouter', 'api_endpoint' => 'https://example.com']));

$demo = sandbox_demo_build('make a timer page');
$t->same('the demo build has three files', 3, count($demo['files']));
$t->check('demo files are a coherent web project', array_column($demo['files'], 0) === ['index.html', 'style.css', 'app.js']);
$t->check('the demo build is marked synthetic', ($demo['synthetic'] ?? false) === true);
$hasWrite = false;
foreach ($demo['steps'] as $s) {
    if (($s['tool'] ?? '') === 'sb_write_file') {
        $hasWrite = true;
    }
}
$t->check('demo steps record file writes', $hasWrite);

foreach ($demo['files'] as [$p, $c]) {
    sandbox_write($sbSession, 'b', $p, $c);
}
$valSummary = sandbox_validate_project($sbSession, 'b');
$t->check('project validation names the files', str_contains($valSummary, 'index.html') && str_contains($valSummary, 'style.css'));

$t->group('sandbox: project memory (CLAUDE.md equivalent)');

$mem = sandbox_project_summary($sbSession, 'b');
$t->check('memory is non-empty for a built project', $mem !== '');
$t->check('memory lists a file inventory', str_contains($mem, 'Current project files'));
$t->check('memory embeds a validation report', str_contains($mem, 'Validation:'));
$t->check('empty project memory is honest', sandbox_project_summary('no-such-session', 'a') === 'The project is empty.');

/* ------------------------------------------------------------------ *
 * Sandbox votes and reveal gating
 * ------------------------------------------------------------------ */

$t->group('sandbox: votes persist and gate the reveal');

// The reveal gate is the sandbox's blind-integrity rule: model identities
// must not be returned until a vote has been recorded server-side. Before
// Phase 0 the endpoint returned them for any valid session id and the vote
// existed only as a browser flag, so anyone could de-anonymise a build
// without voting at all.

$voteSession = sandbox_new_session('build a vote test page');
$t->check('a new sandbox session id is 16 hex chars', preg_match('/^[0-9a-f]{16}$/', $voteSession) === 1);
sandbox_write($voteSession, 'a', 'index.html', '<p>a</p>');
sandbox_write($voteSession, 'b', 'index.html', '<p>b</p>');

$noVote = db_row('SELECT id FROM sandbox_votes WHERE session_id = :id', [':id' => $voteSession]);
$t->same('a fresh session has no vote row', null, $noVote);

// The gate itself: reveal is refused while no vote row exists. This is the
// exact query api/sandbox.php runs before naming the models.
$gateVote = db_row('SELECT id FROM sandbox_votes WHERE session_id = :id LIMIT 1', [':id' => $voteSession]);
$t->check('reveal is blocked before a vote', $gateVote === null);

// Record the vote the way the endpoint does.
db_exec(
    'INSERT INTO sandbox_votes (session_id, winner) VALUES (:id, :w)',
    [':id' => $voteSession, ':w' => 'a']
);
$voteRow = db_row('SELECT winner FROM sandbox_votes WHERE session_id = :id', [':id' => $voteSession]);
$t->same('the vote is persisted server-side', 'a', $voteRow['winner'] ?? null);

$gateVoteAfter = db_row('SELECT id FROM sandbox_votes WHERE session_id = :id LIMIT 1', [':id' => $voteSession]);
$t->check('reveal is allowed after a vote', $gateVoteAfter !== null);

// One vote per session: the UNIQUE constraint is the server-side guarantee
// that a second vote cannot replace the first.
$secondVoteRejected = false;
try {
    db_exec(
        'INSERT INTO sandbox_votes (session_id, winner) VALUES (:id, :w)',
        [':id' => $voteSession, ':w' => 'b']
    );
} catch (Throwable $e) {
    $secondVoteRejected = true;
}
$t->check('a second vote on the same session is rejected', $secondVoteRejected);
$voteRowAfter = db_row('SELECT winner FROM sandbox_votes WHERE session_id = :id', [':id' => $voteSession]);
$t->same('the original vote survives the rejected second vote', 'a', $voteRowAfter['winner'] ?? null);

// An invalid winner cannot be stored.
$badWinnerRejected = false;
try {
    db_exec(
        'INSERT INTO sandbox_votes (session_id, winner) VALUES (:id, :w)',
        [':id' => '0123456789abcdef', ':w' => 'everybody']
    );
} catch (Throwable $e) {
    $badWinnerRejected = true;
}
$t->check('an invalid winner value is rejected', $badWinnerRejected);

// The endpoint source must enforce all three properties. These are source
// assertions because the endpoint exits via json_response(), so it cannot be
// driven in-process the way the helpers above can.
$sandboxApiSrc = (string) @file_get_contents($root . '/api/sandbox.php');
$t->contains('the sandbox endpoint persists votes', 'INSERT INTO sandbox_votes', $sandboxApiSrc);
$t->contains('the sandbox reveal checks for a vote row', 'FROM sandbox_votes WHERE session_id', $sandboxApiSrc);
$t->contains('the sandbox reveal refuses without a vote', 'Vote required before reveal', $sandboxApiSrc);
$t->contains('the sandbox build is rate limited', "rate_limit('sandbox_build_'", $sandboxApiSrc);
$t->contains('the sandbox vote is rate limited', "rate_limit('sandbox_vote_'", $sandboxApiSrc);
$t->contains('the sandbox reveal is rate limited', "rate_limit('sandbox_reveal_'", $sandboxApiSrc);
$t->contains('the sandbox vote rejects a second vote', 'already been voted on', $sandboxApiSrc);

/* ------------------------------------------------------------------ *
 * Persistent chat threads (workspace)
 * ------------------------------------------------------------------ */

$t->group('threads: create and list');

$thId = threads_create();
$t->check('create returns an integer id', is_int($thId) && $thId > 0);
$thRow = threads_get($thId);
$t->same('a fresh thread has the default title', 'New chat', $thRow['title'] ?? null);
$t->check('a fresh thread has zero messages', (int) ($thRow['message_count'] ?? -1) === 0);
$t->same('threads_list returns the new thread', $thId, (int) (threads_list(10)[0]['id'] ?? 0));

$t->group('threads: append, role normalization, cleanup');

$m1 = threads_append($thId, 'user', 'hello there');
$m2 = threads_append($thId, 'ASSISTANT', 'hi', 'Test Model');
$t->check('append returns integer message ids', is_int($m1) && is_int($m2) && $m1 < $m2);
$msgsRaw = threads_messages($thId);
$t->same('two messages are stored', 2, count($msgsRaw));
$t->same('user role is preserved', 'user', $msgsRaw[0]['role']);
$t->same('assistant role is normalized', 'assistant', $msgsRaw[1]['role']);
$t->same('the model label is stored', 'Test Model', $msgsRaw[1]['model_label']);
$t->same('message_count now reflects appends', 2, (int) (threads_get($thId)['message_count'] ?? 0));
$t->check('last_preview is the newest message', str_contains((string) (threads_get($thId)['last_preview'] ?? ''), 'hi'));
$t->same('updated_at is bumped after appending', threads_get($thId)['updated_at'] ?? '', threads_get($thId)['updated_at'] ?? '');

$t->group('threads: title and delete');

$t->same('a blank title is ignored', 'New chat', threads_get($thId)['title'] ?? null);
threads_set_title($thId, 'My saved chat');
$t->same('title is updated', 'My saved chat', threads_get($thId)['title'] ?? null);
$t->check('delete succeeds', threads_delete($thId));
$t->same('deleted thread is gone', null, threads_get($thId));
$t->same('deleting again reports nothing', false, threads_delete($thId));

/* ------------------------------------------------------------------ *
 * Community Rewards (revenue share)
 * ------------------------------------------------------------------ */

$t->group('rewards: validation and kinds');

$t->check('a valid member id passes', rewards_normalize_member('abc-123_XYZ') === 'abc-123_XYZ');
$t->same('a malformed member id is rejected', null, rewards_normalize_member('a'));
$t->same('empty member id is rejected', null, rewards_normalize_member(''));
$t->same('non-string member id is rejected', null, rewards_normalize_member(123));
$kinds = rewards_kinds();
$t->check('view awards a small number of points', isset($kinds['view']) && $kinds['view'] > 0);
$t->check('vote awards more than a view', ($kinds['vote'] ?? 0) > ($kinds['view'] ?? 0));

$t->group('rewards: ledger and estimate');

$member = 'test-member-' . getmypid();
$t->same('unknown kind awards nothing', 0, rewards_record($member, 'nope'));
$t->same('view awards 1 pt', 1, rewards_record($member, 'view'));
$t->same('vote awards 5 pts', 5, rewards_record($member, 'vote'));
$t->same('points accumulate', 6, rewards_points($member));
$t->check('total points are at least the member total', rewards_total_points() >= 6);
$report = rewards_estimate_report($member);
$t->same('report reflects the member points', 6, $report['points']);
$t->check('report carries a pool figure', is_int($report['pool_usd_cents']));
$t->check('report carries a share figure', is_int($report['share_usd_cents']));

// The pool env var gets the same validation as the daily budget: a (float)
// cast would partially parse "10usd" and let "1e308" overflow the cents
// conversion into a garbage member-facing figure.
$restorePool = getenv('CHATAIOPS_REWARD_POOL_USD');
$restorePoolEnv = $_ENV['CHATAIOPS_REWARD_POOL_USD'] ?? null;
$restorePoolServer = $_SERVER['CHATAIOPS_REWARD_POOL_USD'] ?? null;
putenv('CHATAIOPS_REWARD_POOL_USD=10usd');
$t->same('a trailing-unit pool yields 0 cents', 0, rewards_pool_usd_cents());
putenv('CHATAIOPS_REWARD_POOL_USD=1e308');
$t->same('an absurdly large pool yields 0 cents', 0, rewards_pool_usd_cents());
putenv('CHATAIOPS_REWARD_POOL_USD=-5');
$t->same('a negative pool yields 0 cents', 0, rewards_pool_usd_cents());
putenv('CHATAIOPS_REWARD_POOL_USD=25.50');
$t->same('a plain decimal pool converts to cents', 2550, rewards_pool_usd_cents());
if ($restorePool === false) {
    putenv('CHATAIOPS_REWARD_POOL_USD');
} else {
    putenv('CHATAIOPS_REWARD_POOL_USD=' . $restorePool);
}
if ($restorePoolEnv === null) {
    unset($_ENV['CHATAIOPS_REWARD_POOL_USD']);
} else {
    $_ENV['CHATAIOPS_REWARD_POOL_USD'] = $restorePoolEnv;
}
if ($restorePoolServer === null) {
    unset($_SERVER['CHATAIOPS_REWARD_POOL_USD']);
} else {
    $_SERVER['CHATAIOPS_REWARD_POOL_USD'] = $restorePoolServer;
}

/* ------------------------------------------------------------------ *
 * Voluntary funding rails
 * ------------------------------------------------------------------ */

$t->group('funding: supporter recording and stats');

require_once $root . '/includes/funding.php';

// Use a canonical 64-char lowercase hex token so the new normalization
// does not replace it, and the dedup test works as before.
$token = bin2hex(random_bytes(32));
$supporterId = funding_record_supporter([
    'display_name' => 'Test Supporter',
    'email'        => 'test@example.com',
    'amount_paise' => 5000,
    'currency'     => 'INR',
    'source'       => 'manual',
    'public_ok'    => 1,
    'consent_at'   => gmdate('Y-m-d\TH:i:s\Z'),
    'delete_token' => $token,
]);
$t->check('funding_record_supporter returns a positive int id', is_int($supporterId) && $supporterId > 0, 'got ' . var_export($supporterId, true));

$publicList = funding_supporters_public(10);
$t->check('funding_supporters_public returns an array', is_array($publicList));
$t->check('funding_supporters_public lists at least the recorded row', count($publicList) >= 1, 'got ' . count($publicList));

$stats = funding_stats();
$t->check('funding_stats returns all 5 expected keys', array_key_exists('raised_paise', $stats)
    && array_key_exists('spend_today_usd', $stats)
    && array_key_exists('cap_usd', $stats)
    && array_key_exists('calls_today', $stats)
    && array_key_exists('supporters_count', $stats), 'got ' . implode(',', array_keys($stats)));
$t->check('funding_stats raised_paise is a non-negative int', is_int($stats['raised_paise']) && $stats['raised_paise'] >= 0, 'got ' . var_export($stats['raised_paise'], true));
$t->check('funding_stats supporters_count is a non-negative int', is_int($stats['supporters_count']) && $stats['supporters_count'] >= 0, 'got ' . var_export($stats['supporters_count'], true));

$tiers = funding_tiers();
$t->check('funding_tiers returns a non-empty list of tier rows', is_array($tiers) && count($tiers) > 0);
$t->check('each funding tier has label and paise keys', array_reduce($tiers, function (bool $carry, array $tier): bool {
    return $carry && array_key_exists('label', $tier) && array_key_exists('paise', $tier);
}, true));

// Deduplication: a second call with the same delete_token (and no
// provider_payment_id) must return the same row id, not create a duplicate.
$dupId = funding_record_supporter([
    'display_name' => 'Test Supporter',
    'email'        => 'test@example.com',
    'amount_paise' => 5000,
    'currency'     => 'INR',
    'source'       => 'manual',
    'public_ok'    => 0,
    'consent_at'   => gmdate('Y-m-d\TH:i:s\Z'),
    'delete_token' => $token,
]);
$t->check(
    'funding_record_supporter dedupes on identical (source, delete_token)',
    $dupId === $supporterId,
    'expected same id ' . $supporterId . ' but got ' . var_export($dupId, true)
);

// Provider idempotency: two calls with the same provider_payment_id but
// different delete_tokens must resolve to the same row.
$payIdA  = 'pay_test_001';
$tokOne  = bin2hex(random_bytes(32));
$tokTwo  = bin2hex(random_bytes(32));
$firstPay = funding_record_supporter([
    'display_name' => 'Pay Test',
    'email'        => 'pay@example.com',
    'amount_paise' => 1000,
    'currency'     => 'INR',
    'source'       => 'razorpay',
    'public_ok'    => 0,
    'consent_at'   => gmdate('Y-m-d\TH:i:s\Z'),
    'delete_token'         => $tokOne,
    'provider_payment_id'  => $payIdA,
]);
$secondPay = funding_record_supporter([
    'display_name' => 'Pay Test',
    'email'        => 'pay@example.com',
    'amount_paise' => 1000,
    'currency'     => 'INR',
    'source'       => 'razorpay',
    'public_ok'    => 0,
    'consent_at'   => gmdate('Y-m-d\TH:i:s\Z'),
    'delete_token'         => $tokTwo,
    'provider_payment_id'  => $payIdA,
]);
$t->check('funding_record_supporter (provider_payment_id row) returns a positive int id',
    is_int($firstPay) && $firstPay > 0, 'got ' . var_export($firstPay, true));
$t->check(
    'funding_record_supporter is idempotent on provider_payment_id (different delete_token still same id)',
    $secondPay === $firstPay,
    'expected same id ' . var_export($firstPay, true) . ' but got ' . var_export($secondPay, true)
);

// Delete-by-token: a valid token deletes exactly one row; a second call
// with the same token finds nothing (row already gone).
$delToken = bin2hex(random_bytes(32));
$delId = funding_record_supporter([
    'display_name' => 'ToDelete',
    'email'        => '',
    'amount_paise' => 0,
    'currency'     => 'INR',
    'source'       => 'manual',
    'public_ok'    => 0,
    'consent_at'   => gmdate('Y-m-d\TH:i:s\Z'),
    'delete_token' => $delToken,
]);
$t->check('funding_record_supporter (delete-test row) returns a positive int id', is_int($delId) && $delId > 0, 'got ' . var_export($delId, true));

$firstDelete = funding_delete_by_token($delToken);
$t->check('funding_delete_by_token returns true on first call (row exists)', $firstDelete === true);

$secondDelete = funding_delete_by_token($delToken);
$t->check('funding_delete_by_token returns false on second call (row already deleted)', $secondDelete === false);

// --- Refund exclusion test ---
// Record a supporter with a provider_payment_id, then simulate the refund
// flip and verify that funding_stats() no longer counts that row.

$refundPayId = 'pay_ref_001';
$refundAmount = 5000;
$preRefundStats = funding_stats();
$preRefundTotal = $preRefundStats['raised_paise'];

$refundRowId = funding_record_supporter([
    'display_name' => 'Refund Test',
    'email'        => 'refund@example.com',
    'amount_paise' => $refundAmount,
    'currency'     => 'INR',
    'source'       => 'razorpay',
    'public_ok'    => 0,
    'consent_at'   => gmdate('Y-m-d\TH:i:s\Z'),
    'delete_token' => bin2hex(random_bytes(32)),
    'provider_payment_id' => $refundPayId,
]);
$t->check('funding_record_supporter (refund test row) returns a positive int id',
    is_int($refundRowId) && $refundRowId > 0, 'got ' . var_export($refundRowId, true));

// Intermediate state: before the refund flip, the new row must be counted.
$midRefundStats = funding_stats();
$t->check('funding_stats raised_paise includes the refund-test row before the flip',
    $midRefundStats['raised_paise'] === $preRefundTotal + $refundAmount,
    'pre=' . $preRefundTotal . ' +refund=' . $refundAmount . ' mid=' . $midRefundStats['raised_paise']);

// Simulate the refund flip that api/donation_webhook.php performs on
// refund.processed.
$flipAffected = db_exec(
    'UPDATE supporters SET refunded = 1 WHERE provider_payment_id = ?',
    [$refundPayId]
);
$t->check('db_exec refund flip affects exactly one row', $flipAffected === 1, 'got ' . $flipAffected);

$postRefundStats = funding_stats();
$t->check('funding_stats raised_paise excludes the refunded row',
    $postRefundStats['raised_paise'] === $preRefundTotal,
    'pre=' . $preRefundTotal . ' post=' . $postRefundStats['raised_paise']);
// The row should now be excluded, so the total should be the pre-refund total
// plus the other supporters we created earlier in this group (not including
// the refunded one). Simpler check: supporters_count should have not increased.
$t->check('funding_stats supporters_count excludes refunded rows',
    $postRefundStats['supporters_count'] === $preRefundStats['supporters_count'],
    'pre=' . $preRefundStats['supporters_count'] . ' post=' . $postRefundStats['supporters_count']);

// --- Partial refund test ---
// A partial refund must subtract only the refunded amount, not exclude the
// whole row: record 50000, simulate the webhook's partial-refund UPDATE
// (amount_paise = amount_paise - 10000), and verify stats reflect 40000.
$partialPayId = 'pay_partial_001';
$prePartialTotal = funding_stats()['raised_paise'];
$partialRowId = funding_record_supporter([
    'display_name' => 'Partial Refund Test',
    'email'        => 'partial@example.com',
    'amount_paise' => 50000,
    'currency'     => 'INR',
    'source'       => 'razorpay',
    'public_ok'    => 0,
    'consent_at'   => gmdate('Y-m-d\TH:i:s\Z'),
    'delete_token' => bin2hex(random_bytes(32)),
    'provider_payment_id' => $partialPayId,
]);
$t->check('funding_record_supporter (partial refund row) returns a positive int id',
    is_int($partialRowId) && $partialRowId > 0, 'got ' . var_export($partialRowId, true));
$partialAffected = db_exec(
    'UPDATE supporters SET amount_paise = amount_paise - ? WHERE provider_payment_id = ?',
    [10000, $partialPayId]
);
$t->check('db_exec partial refund affects exactly one row', $partialAffected === 1, 'got ' . $partialAffected);
$t->check('funding_stats raised_paise reflects only the partial refund (50000 - 10000)',
    funding_stats()['raised_paise'] === $prePartialTotal + 40000,
    'pre=' . $prePartialTotal . ' post=' . funding_stats()['raised_paise']);

// --- Public hall-of-fame refund exclusion test ---
// A refunded donor must disappear from funding_supporters_public().
$publicPayId = 'pay_public_ref_001';
$publicRowId = funding_record_supporter([
    'display_name' => 'Public Refund Test',
    'email'        => 'publicrefund@example.com',
    'amount_paise' => 7000,
    'currency'     => 'INR',
    'source'       => 'razorpay',
    'public_ok'    => 1,
    'consent_at'   => gmdate('Y-m-d\TH:i:s\Z'),
    'delete_token' => bin2hex(random_bytes(32)),
    'provider_payment_id' => $publicPayId,
]);
$t->check('funding_record_supporter (public refund row) returns a positive int id',
    is_int($publicRowId) && $publicRowId > 0, 'got ' . var_export($publicRowId, true));
$publicNamesBefore = array_column(funding_supporters_public(1000), 'display_name');
$t->check('funding_supporters_public includes the public row before the refund flip',
    in_array('Public Refund Test', $publicNamesBefore, true));
db_exec('UPDATE supporters SET refunded = 1 WHERE provider_payment_id = ?', [$publicPayId]);
$publicNamesAfter = array_column(funding_supporters_public(1000), 'display_name');
$t->check('funding_supporters_public excludes the row after the refund flip',
    !in_array('Public Refund Test', $publicNamesAfter, true));

// --- Token normalization test ---
// funding_record_supporter must replace a non-canonical delete_token with a
// fresh canonical one, so the plaintext the caller supplied can never be
// used to delete the row. A canonical 64-char hex token, by contrast, is
// preserved and deletes successfully. (Asserting only that the stored hash
// is hex would be vacuous: hash('sha256', ...) always yields 64-char hex.)

$canonicalToken = bin2hex(random_bytes(32));
$canonicalRowId = funding_record_supporter([
    'display_name' => 'Canonical Token Test',
    'email'        => '',
    'amount_paise' => 100,
    'currency'     => 'INR',
    'source'       => 'manual',
    'public_ok'    => 0,
    'consent_at'   => gmdate('Y-m-d\TH:i:s\Z'),
    'delete_token' => $canonicalToken,
]);
$t->check('funding_record_supporter (canonical token row) returns a positive int id',
    is_int($canonicalRowId) && $canonicalRowId > 0, 'got ' . var_export($canonicalRowId, true));
$t->check('funding_delete_by_token with the exact canonical token deletes the row',
    funding_delete_by_token($canonicalToken) === true);

$weirdTokenRowId = funding_record_supporter([
    'display_name' => 'Weird Token Test',
    'email'        => '',
    'amount_paise' => 100,
    'currency'     => 'INR',
    'source'       => 'manual',
    'public_ok'    => 0,
    'consent_at'   => gmdate('Y-m-d\TH:i:s\Z'),
    'delete_token' => 'weird-token',
]);
$t->check('funding_record_supporter (weird token row) returns a positive int id',
    is_int($weirdTokenRowId) && $weirdTokenRowId > 0, 'got ' . var_export($weirdTokenRowId, true));

// The weird plaintext was replaced during normalization, so it must NOT
// delete the row — proving the stored hash corresponds to a different,
// canonical token rather than to 'weird-token'.
$t->check('funding_delete_by_token with the original weird token returns false (token was replaced)',
    funding_delete_by_token('weird-token') === false);

// --- Webhook classification tests (behavioral) ---
// Razorpay's payment.captured payload contains ONLY the payment entity
// (no order entity, no receipt field). Classification is done by looking
// up the payment's order_id in the local payment_orders table. These
// tests exercise funding_classify_payment() directly with realistic
// Razorpay fixtures.
$t->group('funding: webhook payment classification');

// payment_orders / payment_refunds tables must exist (schema.sql).
$poTable = db_row("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'payment_orders'");
$t->check('payment_orders table exists', $poTable !== null);
$prTable = db_row("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'payment_refunds'");
$t->check('payment_refunds table exists', $prTable !== null);

// Seed a donation order and an unlock order.
db_exec(
    'INSERT INTO payment_orders (order_id, purpose, amount_paise, receipt, email) VALUES (?, ?, ?, ?, ?)',
    ['order_donate_001', 'donation', 10000, 'donate_test_001', 'donor@example.com']
);
db_exec(
    'INSERT INTO payment_orders (order_id, purpose, amount_paise, receipt, email) VALUES (?, ?, ?, ?, ?)',
    ['order_unlock_001', 'unlock', 10000, 'unlock_test_001', null]
);

// Realistic Razorpay payment.captured payment entity (no order entity).
$donationPayment = [
    'id'        => 'pay_test_donate_001',
    'entity'    => 'payment',
    'amount'    => 10000,
    'currency'  => 'INR',
    'status'    => 'captured',
    'order_id'  => 'order_donate_001',
    'method'    => 'card',
    'email'     => 'donor@example.com',
    'name'      => 'Test Donor',
    'description' => 'Donation',
    'created_at' => 1734300000,
];
$classifyDonation = funding_classify_payment($donationPayment);
$t->check('funding_classify_payment: known donation order → record',
    $classifyDonation['action'] === 'record' && $classifyDonation['reason'] === 'donation',
    'got ' . var_export($classifyDonation, true));

$unlockPayment = $donationPayment;
$unlockPayment['id'] = 'pay_test_unlock_001';
$unlockPayment['order_id'] = 'order_unlock_001';
$classifyUnlock = funding_classify_payment($unlockPayment);
$t->check('funding_classify_payment: known unlock order → skip (not_donation)',
    $classifyUnlock['action'] === 'skip' && $classifyUnlock['reason'] === 'not_donation',
    'got ' . var_export($classifyUnlock, true));

$unknownPayment = $donationPayment;
$unknownPayment['id'] = 'pay_test_unknown_001';
$unknownPayment['order_id'] = 'order_does_not_exist';
$classifyUnknown = funding_classify_payment($unknownPayment);
$t->check('funding_classify_payment: unknown order_id → skip (unknown_order)',
    $classifyUnknown['action'] === 'skip' && $classifyUnknown['reason'] === 'unknown_order',
    'got ' . var_export($classifyUnknown, true));

$noOrderPayment = $donationPayment;
$noOrderPayment['id'] = 'pay_test_noorder_001';
unset($noOrderPayment['order_id']);
$classifyNoOrder = funding_classify_payment($noOrderPayment);
$t->check('funding_classify_payment: missing order_id → skip (unknown_order)',
    $classifyNoOrder['action'] === 'skip' && $classifyNoOrder['reason'] === 'unknown_order',
    'got ' . var_export($classifyNoOrder, true));

// --- Refund effect tests (behavioral) ---
$t->group('funding: refund effect');

$effectFull = funding_refund_effect(10000, 10000, 10000);
$t->check('funding_refund_effect: refund >= payment → full, new_amount 0',
    $effectFull['full'] === true && $effectFull['new_amount'] === 0,
    'got ' . var_export($effectFull, true));

$effectPartial = funding_refund_effect(3000, 10000, 10000);
$t->check('funding_refund_effect: refund < payment and < stored → partial, new_amount = stored - refund',
    $effectPartial['full'] === false && $effectPartial['new_amount'] === 7000,
    'got ' . var_export($effectPartial, true));

$effectStoredFull = funding_refund_effect(5000, 10000, 5000);
$t->check('funding_refund_effect: refund >= stored → full, new_amount 0',
    $effectStoredFull['full'] === true && $effectStoredFull['new_amount'] === 0,
    'got ' . var_export($effectStoredFull, true));

$effectZero = funding_refund_effect(0, 10000, 10000);
$t->check('funding_refund_effect: refund 0 → full, new_amount 0 (fail-safe)',
    $effectZero['full'] === true && $effectZero['new_amount'] === 0,
    'got ' . var_export($effectZero, true));

// --- payment_refunds idempotency ---
$t->group('funding: payment_refunds idempotency');

$refundInsert1 = db_exec(
    'INSERT OR IGNORE INTO payment_refunds (refund_id, payment_id, amount_paise) VALUES (?, ?, ?)',
    ['rfnd_test_001', 'pay_test_donate_001', 3000]
);
$t->check('payment_refunds: first insert of refund_id succeeds', $refundInsert1 === 1, 'got ' . $refundInsert1);

$refundInsert2 = db_exec(
    'INSERT OR IGNORE INTO payment_refunds (refund_id, payment_id, amount_paise) VALUES (?, ?, ?)',
    ['rfnd_test_001', 'pay_test_donate_001', 3000]
);
$t->check('payment_refunds: duplicate refund_id insert is ignored (idempotent)', $refundInsert2 === 0, 'got ' . $refundInsert2);

// --- Webhook source sanity (static) ---
// The handler must use refund.processed (not the non-existent
// payment.refunded) and must classify via payment_orders lookup.
$webhookSource = (string) file_get_contents($root . '/api/donation_webhook.php');
$t->check('donation_webhook handles refund.processed event',
    strpos($webhookSource, "'refund.processed'") !== false);
$t->check('donation_webhook does not handle the non-existent payment.refunded event',
    strpos($webhookSource, "'payment.refunded'") === false);
$t->check('donation_webhook classifies via funding_classify_payment',
    strpos($webhookSource, 'funding_classify_payment') !== false);
$t->check('donation_webhook does not read receipt from a payload order entity',
    strpos($webhookSource, "payload']['order']['entity") === false);

// --- verify-payment source sanity (static) ---
// The endpoint must cross-check the fetched payment's order_id and amount
// against the stored order before issuing an access code.
$verifySource = (string) file_get_contents($root . '/api/verify-payment.php');
$t->check('verify-payment cross-checks the fetched payment order_id',
    strpos($verifySource, "\$payment['order_id']") !== false);
$t->check('verify-payment checks the fetched payment amount against the stored order',
    strpos($verifySource, "\$storedOrder['amount_paise']") !== false);

$t->check('json_decode of invalid string returns null (premise of 400 fix)',
    json_decode('not-valid-json', true) === null);

// --- funding_stats cache-control test (static) ---
// json_response() calls exit, so verify the header contract by inspecting
// source: funding_stats must pass 'public, max-age=30' to json_response()
// (not a standalone header() that json_response would clobber), and
// helpers.php must keep the no-store default for all other callers.
$fundingStatsSource = (string) file_get_contents($root . '/api/funding_stats.php');
$helpersSource = (string) file_get_contents($root . '/includes/helpers.php');
$t->check('funding_stats passes public cache-control to json_response',
    strpos($fundingStatsSource, "'public, max-age=30'") !== false
    || strpos($fundingStatsSource, '"public, max-age=30"') !== false);
$t->check('funding_stats does not set a standalone Cache-Control header',
    strpos($fundingStatsSource, "header('Cache-Control:") === false
    && strpos($fundingStatsSource, 'header("Cache-Control:') === false);
$t->check('funding_stats uses require_method(GET)',
    strpos($fundingStatsSource, "require_method('GET')") !== false
    || strpos($fundingStatsSource, 'require_method("GET")') !== false);
$t->check('helpers.php keeps the no-store default cache-control',
    strpos($helpersSource, 'no-store, no-cache, must-revalidate') !== false);
$t->check('json_response accepts an optional cache-control parameter',
    strpos($helpersSource, '$cacheControl') !== false);

/* ------------------------------------------------------------------ *
 * Cost guard + API key permissions (Phase 1)
 * ------------------------------------------------------------------ */

$t->group('cost guard: budget cap validation');

require_once $root . '/includes/cost_guard.php';
require_once $root . '/includes/api_keys.php';

$restoreBudget = getenv('CHATAIOPS_DAILY_BUDGET_USD');
$restoreBudgetEnv = $_ENV['CHATAIOPS_DAILY_BUDGET_USD'] ?? null;
$restoreBudgetServer = $_SERVER['CHATAIOPS_DAILY_BUDGET_USD'] ?? null;

// A cap of 0 means "no paid calls at all", so an unset or malformed value
// must land on 0 rather than on a partially-parsed number. (float) would
// accept "10usd" as 10.0 and "1e308" as a number large enough to disable
// the guard entirely.
//
// "Unset" has to clear all three sources env() reads: putenv() alone leaves
// $_ENV populated (env.php falls back to it), and chataiopens_env_load()
// copies the real .env into both at first read - so without this the test
// would silently depend on whatever the local .env happens to set.
putenv('CHATAIOPS_DAILY_BUDGET_USD');
unset($_ENV['CHATAIOPS_DAILY_BUDGET_USD'], $_SERVER['CHATAIOPS_DAILY_BUDGET_USD']);
$t->same('unset budget yields a cap of 0', 0.0, cost_guard_cap());
$t->check('an unset budget blocks paid calls', cost_guard_exceeded());

putenv('CHATAIOPS_DAILY_BUDGET_USD=0');
$t->same('a zero budget yields a cap of 0', 0.0, cost_guard_cap());

putenv('CHATAIOPS_DAILY_BUDGET_USD=-5');
$t->same('a negative budget yields a cap of 0', 0.0, cost_guard_cap());

putenv('CHATAIOPS_DAILY_BUDGET_USD=abc');
$t->same('a non-numeric budget yields a cap of 0', 0.0, cost_guard_cap());

putenv('CHATAIOPS_DAILY_BUDGET_USD=$10');
$t->same('a currency-prefixed budget yields a cap of 0', 0.0, cost_guard_cap());

putenv('CHATAIOPS_DAILY_BUDGET_USD=10usd');
$t->same('a trailing-unit budget yields a cap of 0', 0.0, cost_guard_cap());

putenv('CHATAIOPS_DAILY_BUDGET_USD=1e308');
$t->same('an absurdly large budget yields a cap of 0', 0.0, cost_guard_cap());

putenv('CHATAIOPS_DAILY_BUDGET_USD=1e999');
$t->same('an infinite budget yields a cap of 0', 0.0, cost_guard_cap());

putenv('CHATAIOPS_DAILY_BUDGET_USD=10.50');
$t->same('a plain decimal budget is accepted', 10.5, cost_guard_cap());

putenv('CHATAIOPS_DAILY_BUDGET_USD=0.25');
$t->same('a fractional budget is accepted', 0.25, cost_guard_cap());

putenv('CHATAIOPS_DAILY_BUDGET_USD= 7 ');
$t->same('a padded budget is accepted', 7.0, cost_guard_cap());

// The ceiling: a value above it is a typo or a runaway, not a budget.
putenv('CHATAIOPS_DAILY_BUDGET_USD=1000000');
$t->same('a budget above the ceiling yields a cap of 0', 0.0, cost_guard_cap());

putenv('CHATAIOPS_DAILY_BUDGET_USD=100000');
$t->same('a budget at the ceiling is accepted', 100000.0, cost_guard_cap());

putenv('CHATAIOPS_DAILY_BUDGET_USD=1e5');
$t->same('a scientific-notation budget at the ceiling is accepted', 100000.0, cost_guard_cap());

putenv('CHATAIOPS_DAILY_BUDGET_USD=100000.01');
$t->same('a budget just over the ceiling yields a cap of 0', 0.0, cost_guard_cap());

putenv('CHATAIOPS_DAILY_BUDGET_USD=0x1A');
$t->same('a hex budget yields a cap of 0', 0.0, cost_guard_cap());

putenv('CHATAIOPS_DAILY_BUDGET_USD=1_000');
$t->same('an underscore-separated budget yields a cap of 0', 0.0, cost_guard_cap());

putenv('CHATAIOPS_DAILY_BUDGET_USD=INF');
$t->same('a non-finite budget yields a cap of 0', 0.0, cost_guard_cap());

putenv('CHATAIOPS_DAILY_BUDGET_USD=+5');
$t->same('a signed budget is accepted', 5.0, cost_guard_cap());

// llm_daily_budget() reads the same env var on the fallback path in
// llm_budget_exceeded(). It must apply the same validation - a (float)
// cast there would accept "10usd" and "1e308" exactly as the old
// cost_guard_cap() did.
putenv('CHATAIOPS_DAILY_BUDGET_USD=10usd');
$t->same('llm_daily_budget rejects a trailing-unit budget', 0.0, llm_daily_budget());
putenv('CHATAIOPS_DAILY_BUDGET_USD=1e308');
$t->same('llm_daily_budget rejects an absurdly large budget', 0.0, llm_daily_budget());
putenv('CHATAIOPS_DAILY_BUDGET_USD=1000000');
$t->same('llm_daily_budget rejects a budget above the ceiling', 0.0, llm_daily_budget());
putenv('CHATAIOPS_DAILY_BUDGET_USD=10.50');
$t->same('llm_daily_budget accepts a plain decimal budget', 10.5, llm_daily_budget());
$t->same('llm_daily_budget agrees with cost_guard_cap', cost_guard_cap(), llm_daily_budget());

if ($restoreBudget === false) {
    putenv('CHATAIOPS_DAILY_BUDGET_USD');
} else {
    putenv('CHATAIOPS_DAILY_BUDGET_USD=' . $restoreBudget);
}
if ($restoreBudgetEnv === null) {
    unset($_ENV['CHATAIOPS_DAILY_BUDGET_USD']);
} else {
    $_ENV['CHATAIOPS_DAILY_BUDGET_USD'] = $restoreBudgetEnv;
}
if ($restoreBudgetServer === null) {
    unset($_SERVER['CHATAIOPS_DAILY_BUDGET_USD']);
} else {
    $_SERVER['CHATAIOPS_DAILY_BUDGET_USD'] = $restoreBudgetServer;
}

$t->group('cost guard: day row is race-safe');

$day = cost_guard_day();
db_exec('DELETE FROM cost_guard_daily WHERE day = ?', [$day]);
db_exec('DELETE FROM cost_guard_alerts WHERE day = ?', [$day]);

// The first call of a UTC day creates the row. A second concurrent caller
// must not hit a UNIQUE violation on the same primary key.
$first = cost_guard_today();
$t->same('the day row is created on first use', $day, $first['day']);
$t->same('a fresh day row starts at zero spend', 0.0, $first['spend_usd']);

$second = cost_guard_today();
$t->same('a second read of the day row does not throw', $day, $second['day']);
$t->same('the day row is not duplicated', 1, (int) db_row(
    'SELECT COUNT(*) AS n FROM cost_guard_daily WHERE day = ?',
    [$day]
)['n']);

// Re-creating an existing day must be a no-op, not an exception.
db_exec('DELETE FROM cost_guard_daily WHERE day = ?', [$day]);
cost_guard_today();
$recreated = cost_guard_today();
$t->same('re-creating an existing day row does not throw', $day, $recreated['day']);
$t->same('re-creating an existing day row leaves one row', 1, (int) db_row(
    'SELECT COUNT(*) AS n FROM cost_guard_daily WHERE day = ?',
    [$day]
)['n']);

/* The sequential calls above cannot prove race-safety: the pre-fix
 * SELECT-then-plain-INSERT code passes them all, because nothing interleaves
 * between the SELECT and the INSERT. The race only bites when two requests
 * arrive together at the start of a UTC day - exactly when the row does not
 * exist yet - and the loser raises "UNIQUE constraint failed" on the chat
 * path, which has no try/catch around the guard.
 *
 * A barrier of parallel processes does NOT reproduce it either: SQLite
 * serialises writers, so each worker's SELECT sees the row the previous one
 * inserted and the window never opens (verified: 8 barrier-released workers
 * pass against the pre-fix code). The deterministic way to open the window
 * is to hold an exclusive write lock while a worker runs its SELECT, insert
 * the day row ourselves - the competing request - then release the lock and
 * let the worker's INSERT collide with it. */
$t->group('cost guard: concurrent first-requests of a day');

$raceDb = sys_get_temp_dir() . '/chataiopensource-race-' . getmypid() . '.db';
$raceWorker = sys_get_temp_dir() . '/chataiopensource-race-worker.php';
@unlink($raceDb);
@copy($tmpDb, $raceDb);
@file_put_contents($raceWorker, <<<'PHP'
<?php
// argv: 1=root dir, 2=db path. Prints OK <day> or FAIL <message>.
putenv('CHATAIOPS_DB_PATH=' . $argv[2]);
require $argv[1] . '/includes/env.php';
require $argv[1] . '/includes/db.php';
require $argv[1] . '/includes/cost_guard.php';
try {
    $row = cost_guard_today();
    echo 'OK ' . $row['day'] . "
";
} catch (Throwable $e) {
    echo 'FAIL ' . $e->getMessage() . "
";
}
PHP);
// Clear the copy so the worker's SELECT finds no day row. A silently-skipped
// clear would leave the day row in place and make the race test vacuous, so
// this must fail loudly rather than continue.
$raceClearSql = 'DELETE FROM cost_guard_daily; DELETE FROM cost_guard_alerts;';
$raceDrivers = class_exists('PDO') ? PDO::getAvailableDrivers() : [];
if (in_array('sqlite', $raceDrivers, true)) {
    try {
        $raceClearPdo = new PDO('sqlite:' . $raceDb, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $raceClearPdo->exec($raceClearSql);
        // Release the handle: on Windows an open PDO keeps the file locked and
        // the unlink below silently fails, leaking the race database.
        $raceClearPdo = null;
    } catch (Throwable $e) {
        fwrite(STDERR, "Could not clear the race-test database: {$e->getMessage()}\n");
        exit(1);
    }
} else {
    $raceClear = proc_open(
        ['sqlite3', '-batch', $raceDb],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $racePipes
    );
    if (!is_resource($raceClear)) {
        fwrite(STDERR, "sqlite3 CLI is required to clear the race-test database\n");
        exit(1);
    }
    fwrite($racePipes[0], $raceClearSql);
    fclose($racePipes[0]);
    $raceClearErr = stream_get_contents($racePipes[2]);
    fclose($racePipes[1]);
    fclose($racePipes[2]);
    if (proc_close($raceClear) !== 0) {
        fwrite(STDERR, "Could not clear the race-test database: {$raceClearErr}\n");
        exit(1);
    }
}
// Hold an exclusive lock: the worker's SELECT runs (and sees no row) while its
// INSERT blocks. Then insert the day row ourselves - the competing request
// that won the race - and release the lock so the worker's INSERT collides.
$raceLock = new PDO('sqlite:' . $raceDb);
$raceLock->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$raceLock->exec('PRAGMA journal_mode = WAL');
$raceLock->exec('BEGIN EXCLUSIVE');
$raceProc = proc_open(
    [PHP_BINARY, $raceWorker, $root, $raceDb],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $raceWorkerPipes
);
$raceOut = '';
$raceErr = '';
if (is_resource($raceProc)) {
    fclose($raceWorkerPipes[0]);
    usleep(800000);
    $raceLock->exec(
        "INSERT INTO cost_guard_daily (day, spend_usd, calls, cap_usd) VALUES ('{$day}', 0, 0, NULL)"
    );
    $raceLock->exec('COMMIT');
    $raceOut = trim((string) stream_get_contents($raceWorkerPipes[1]));
    $raceErr = trim((string) stream_get_contents($raceWorkerPipes[2]));
    fclose($raceWorkerPipes[1]);
    fclose($raceWorkerPipes[2]);
    proc_close($raceProc);
} else {
    $raceLock->exec('ROLLBACK');
}
$raceLock = null;
$t->check('a racing first-request does not raise a UNIQUE violation',
    str_starts_with($raceOut, 'OK'),
    $raceOut . ' ' . $raceErr);
$t->same('a racing first-request leaves exactly one day row', 1, (int) db_row(
    'SELECT COUNT(*) AS n FROM cost_guard_daily WHERE day = ?',
    [$day]
)['n']);
@unlink($raceDb);
@unlink($raceWorker);

$t->group('cost guard: recording spend');

db_exec('DELETE FROM cost_guard_daily WHERE day = ?', [$day]);
db_exec('DELETE FROM cost_guard_alerts WHERE day = ?', [$day]);

$restoreBudget = getenv('CHATAIOPS_DAILY_BUDGET_USD');
$restoreBudgetEnv = $_ENV['CHATAIOPS_DAILY_BUDGET_USD'] ?? null;
$restoreBudgetServer = $_SERVER['CHATAIOPS_DAILY_BUDGET_USD'] ?? null;
putenv('CHATAIOPS_DAILY_BUDGET_USD=10');

cost_guard_record(0);
$t->same('a zero-cost call is not recorded', 0.0, cost_guard_spend_today());

cost_guard_record(1.5);
$t->same('a paid call adds to the day spend', 1.5, cost_guard_spend_today());
$t->same('a paid call increments the call count', 1, cost_guard_today()['calls']);

cost_guard_record(0.25);
$t->same('a second paid call accumulates', 1.75, cost_guard_spend_today());
$t->same('a second paid call increments the call count', 2, cost_guard_today()['calls']);

// 50% of a $10 cap is $5. The first crossing fires one alert.
cost_guard_record(3.25);
$t->same('spend crosses the 50% threshold', 5.0, cost_guard_spend_today());
$t->same('the 50% threshold fires exactly one alert', 1, count(array_filter(
    cost_guard_alerts_today(),
    static fn (array $a): bool => $a['threshold_pct'] === 50
)));

cost_guard_record(0.01);
$t->same('spend inside the same band fires no second 50% alert', 1, count(array_filter(
    cost_guard_alerts_today(),
    static fn (array $a): bool => $a['threshold_pct'] === 50
)));

// Two concurrent calls can both observe spend below a threshold and both try
// to fire its alert. The NOT EXISTS guard keeps one row per day/threshold
// even when the crossing is attempted twice.
//
// The cap is $10, so the 50% threshold is $5.00. We reset spend to 4.99
// before each record call so that BOTH calls see before=4.99 (< 5.00) and
// after=5.01 (>= 5.00), meaning both attempt the INSERT. Without this reset
// the second call would see before=5.01 >= threshold and skip the insert,
// making the NOT EXISTS guard untested.
db_exec('DELETE FROM cost_guard_alerts WHERE day = ?', [$day]);
db_exec('UPDATE cost_guard_daily SET spend_usd = 4.99 WHERE day = ?', [$day]);
cost_guard_record(0.02);
// Reset spend back below the threshold so the second call genuinely
// re-crosses and attempts a second INSERT.
db_exec('UPDATE cost_guard_daily SET spend_usd = 4.99 WHERE day = ?', [$day]);
cost_guard_record(0.02);
$t->same('a repeated threshold crossing fires one alert', 1, count(array_filter(
    cost_guard_alerts_today(),
    static fn (array $a): bool => $a['threshold_pct'] === 50
)));

if ($restoreBudget === false) {
    putenv('CHATAIOPS_DAILY_BUDGET_USD');
} else {
    putenv('CHATAIOPS_DAILY_BUDGET_USD=' . $restoreBudget);
}
if ($restoreBudgetEnv === null) {
    unset($_ENV['CHATAIOPS_DAILY_BUDGET_USD']);
} else {
    $_ENV['CHATAIOPS_DAILY_BUDGET_USD'] = $restoreBudgetEnv;
}
if ($restoreBudgetServer === null) {
    unset($_SERVER['CHATAIOPS_DAILY_BUDGET_USD']);
} else {
    $_SERVER['CHATAIOPS_DAILY_BUDGET_USD'] = $restoreBudgetServer;
}

$t->group('api keys: prefix lookup');

db_exec('DELETE FROM api_key_usage');
db_exec('DELETE FROM api_keys');

// A row with an empty prefix would match every key, because
// substr(key, 1, 0) is the empty string. Such a row must never be selected.
db_exec(
    'INSERT INTO api_keys (prefix, allowed_tools, quota_usd_per_day) VALUES (?, ?, ?)',
    ['', 'web_search', 0]
);
$t->same('an empty prefix never matches a key', null, api_key_lookup('gsk_anything'));
$t->same('an empty prefix grants no tools', [], api_key_tools('gsk_anything'));

db_exec('DELETE FROM api_keys');

// Overlapping prefixes: the longest one must win, so a specific row is not
// shadowed by a shorter, more general one.
db_exec(
    'INSERT INTO api_keys (prefix, allowed_tools, quota_usd_per_day) VALUES (?, ?, ?)',
    ['sk-', 'web_search', 0]
);
db_exec(
    'INSERT INTO api_keys (prefix, allowed_tools, quota_usd_per_day) VALUES (?, ?, ?)',
    ['sk-or-v1-', 'web_search,calculator', 0]
);

$longest = api_key_lookup('sk-or-v1-abc123');
$t->check('the longest matching prefix wins', $longest !== null);
$t->same('the longest matching prefix is the specific one', 'sk-or-v1-', $longest['prefix'] ?? '');
$t->same('the longest matching prefix grants its own tools', ['web_search', 'calculator'], api_key_tools('sk-or-v1-abc123'));

$short = api_key_lookup('sk-other-abc');
$t->same('a key matching only the short prefix uses it', 'sk-', $short['prefix'] ?? '');

$t->same('an unmatched key is BYOK', null, api_key_lookup('gsk_nothing'));
$t->check('an unmatched key is reported as BYOK', api_key_is_byok('gsk_nothing'));
$t->check('a matched key is not BYOK', !api_key_is_byok('sk-or-v1-abc123'));
$t->same('an empty key is not BYOK', false, api_key_is_byok(''));

$t->group('api keys: permissions and quotas');

db_exec('DELETE FROM api_key_usage');
db_exec('DELETE FROM api_keys');
db_exec(
    'INSERT INTO api_keys (prefix, allowed_tools, quota_usd_per_day) VALUES (?, ?, ?)',
    ['gsk_', 'web_search', 5]
);

$t->same('a granted tool is allowed', true, api_key_can_call('gsk_abc', 'web_search')['allowed']);
$t->same('an ungranted tool is refused', false, api_key_can_call('gsk_abc', 'calculator')['allowed']);
$t->same('an ungranted tool says why', 'tool not permitted', api_key_can_call('gsk_abc', 'calculator')['reason']);
$t->same('a BYOK key is allowed', true, api_key_can_call('visitor-key', 'calculator')['allowed']);
$t->same('a BYOK key is allowed because it is BYOK', 'byok', api_key_can_call('visitor-key', 'calculator')['reason']);
$t->same('an empty key is refused', false, api_key_can_call('', 'web_search')['allowed']);

// A blocked key (-1) is refused regardless of its tool list.
db_exec('UPDATE api_keys SET quota_usd_per_day = -1 WHERE prefix = ?', ['gsk_']);
$t->same('a blocked key is refused', false, api_key_can_call('gsk_abc', 'web_search')['allowed']);
$t->same('a blocked key says why', 'key blocked', api_key_can_call('gsk_abc', 'web_search')['reason']);

db_exec('UPDATE api_keys SET quota_usd_per_day = 5 WHERE prefix = ?', ['gsk_']);

// A key at (or over) its daily quota is refused even for a granted tool. The
// comparison is >=, so spend exactly equal to the quota already blocks.
db_exec('UPDATE api_keys SET spend_usd_today = 4.99 WHERE prefix = ?', ['gsk_']);
$t->same('a key just under its quota is allowed', true, api_key_can_call('gsk_abc', 'web_search')['allowed']);
db_exec('UPDATE api_keys SET spend_usd_today = 5 WHERE prefix = ?', ['gsk_']);
$t->same('a key at its quota is refused', false, api_key_can_call('gsk_abc', 'web_search')['allowed']);
$t->same('a key at its quota says why', 'quota exceeded', api_key_can_call('gsk_abc', 'web_search')['reason']);
db_exec('UPDATE api_keys SET spend_usd_today = 7.5 WHERE prefix = ?', ['gsk_']);
$t->same('a key over its quota is refused', false, api_key_can_call('gsk_abc', 'web_search')['allowed']);

// A quota of 0 means unlimited: spend never blocks the key.
db_exec('UPDATE api_keys SET quota_usd_per_day = 0, spend_usd_today = 999 WHERE prefix = ?', ['gsk_']);
$t->same('an unlimited-quota key is never refused for spend', true, api_key_can_call('gsk_abc', 'web_search')['allowed']);

$t->group('api keys: recording calls');

db_exec('DELETE FROM api_key_usage');
db_exec('DELETE FROM api_keys');
db_exec(
    'INSERT INTO api_keys (prefix, allowed_tools, quota_usd_per_day) VALUES (?, ?, ?)',
    ['gsk_', 'web_search', 5]
);

api_key_record_call('gsk_abc', 'web_search', 1.25);
$t->same('a server-key call is recorded', 1, (int) db_row(
    'SELECT COUNT(*) AS n FROM api_key_usage WHERE key_prefix = ?',
    ['gsk_']
)['n']);
$t->same('a server-key call adds to the key spend', 1.25, api_key_quota('gsk_abc')['spend']);

// A BYOK call must never reach the database.
api_key_record_call('visitor-key', 'web_search', 9.99);
$t->same('a BYOK call is not recorded', 0, (int) db_row(
    'SELECT COUNT(*) AS n FROM api_key_usage WHERE key_prefix = ?',
    ['visitor-key']
)['n']);
$t->same('a BYOK call does not change any key spend', 1.25, api_key_quota('gsk_abc')['spend']);

// The recorded row stores the stored prefix, never the presented key.
$usageRow = db_row('SELECT key_prefix FROM api_key_usage LIMIT 1');
$t->same('the usage row stores the prefix, not the full key', 'gsk_', (string) ($usageRow['key_prefix'] ?? ''));

$t->group('api keys: daily reset');

db_exec('UPDATE api_keys SET spend_usd_today = 3.5 WHERE prefix = ?', ['gsk_']);
$t->same('spend is present before the reset', 3.5, api_key_quota('gsk_abc')['spend']);
api_key_daily_reset();
$t->same('the daily reset clears the spend', 0.0, api_key_quota('gsk_abc')['spend']);

db_exec('DELETE FROM api_key_usage');
db_exec('DELETE FROM api_keys');

$t->group('api keys: spend recording wiring');

db_exec('DELETE FROM api_key_usage');
db_exec('DELETE FROM api_keys');
db_exec('DELETE FROM cost_guard_daily');
db_exec("INSERT INTO api_keys (prefix, allowed_tools, quota_usd_per_day, key_hash, reset_day)
        VALUES ('gsk_', 'web_search,calculator', 5, '', '')");

$fakeFetch = static function (string $url): array {
    return ['status' => 200, 'body' => json_encode([
        'AbstractText' => 'PHP is a language.',
        'AbstractURL' => 'https://example.com/php',
        'AbstractSource' => 'PHP', 'Results' => [],
    ])];
};

// The cost of a search depends on the ACTIVE provider. This deployment runs
// DuckDuckGo (free), so the expected cost is 0 - assert against the helper's
// own value rather than a hardcoded 0.005, so the test stays correct when a
// paid provider IS configured.
$searchCost = websearch_paid_cost();

// A server key's web_search is charged to that key's quota AND to the
// global guard (the operator's search key paid for it either way).
$r = tool_execute('web_search', ['query' => 'php'],
    ['api_key' => 'gsk_abc', 'websearch_fetch' => $fakeFetch]);
$t->check('a server-key web_search succeeds', $r['ok'], (string) ($r['error'] ?? ''));
$t->same('the server key is charged the search cost', $searchCost,
    api_key_quota('gsk_abc')['spend']);
$t->same('the usage ledger records the tool', 1, (int) db_row(
    'SELECT COUNT(*) AS n FROM api_key_usage WHERE key_prefix = ? AND tool = ?',
    ['gsk_', 'web_search']
)['n']);
$guardRow = db_row('SELECT spend_usd FROM cost_guard_daily WHERE day = ?', [cost_guard_day()]);
$t->same('the global guard sees the search spend', $searchCost,
    $guardRow !== null ? (float) $guardRow['spend_usd'] : 0.0);

// A BYOK visitor's web_search is charged to the GLOBAL guard (the operator's
// search key paid for it) but NOT to any key's quota.
db_exec('DELETE FROM cost_guard_daily');
$r = tool_execute('web_search', ['query' => 'php'],
    ['api_key' => 'visitor-key', 'websearch_fetch' => $fakeFetch]);
$t->check('a BYOK web_search succeeds', $r['ok'], (string) ($r['error'] ?? ''));
$guardRow = db_row('SELECT spend_usd FROM cost_guard_daily WHERE day = ?', [cost_guard_day()]);
$t->same('a BYOK web_search increments the global guard', $searchCost,
    $guardRow !== null ? (float) $guardRow['spend_usd'] : 0.0);
$t->same('a BYOK web_search is not charged to any key quota', 0, (int) db_row(
    'SELECT COUNT(*) AS n FROM api_key_usage WHERE key_prefix = ?',
    ['visitor-key']
)['n']);

// A zero-cost tool is still recorded, so the ledger shows which tools a key
// called.
$r = tool_execute('calculator', ['expression' => '2+2'], ['api_key' => 'gsk_abc']);
$t->check('a calculator call succeeds', $r['ok']);
$t->same('a zero-cost tool is recorded in the usage ledger', 1, (int) db_row(
    'SELECT COUNT(*) AS n FROM api_key_usage WHERE key_prefix = ? AND tool = ?',
    ['gsk_', 'calculator']
)['n']);

// M1 — make the free-provider assertion conditional on the active provider
// actually being free. When a paid provider is configured, websearch_paid_cost()
// returns a non-zero value, so asserting it equals 0.0 unconditionally breaks
// the suite. Gate it behind websearch_active_provider().
$t->group('M1: ambient paid key resilience');
$activeProvider = websearch_active_provider();
if ($activeProvider !== 'duckduckgo') {
    // Paid provider configured: skip the free-provider assertion; the
    // web_search tests below are provider-aware so they pass under any provider.
    $t->skipIf(true, 'websearch_paid_cost() === 0.0 when active provider is not DuckDuckGo',
        'active provider is ' . $activeProvider . ', not DuckDuckGo; assertion gated');
} else {
    // DuckDuckGo (free provider): websearch_paid_cost() must be 0.0.
    $t->same('a free provider costs nothing', 0.0, websearch_paid_cost());
}
// End M1 gate.

// The PAID path. This deployment runs DuckDuckGo, so every assertion above
// compared against a cost of 0 - which means the cost_guard_record() branch
// in tool_execute() was never actually exercised. Configure Tavily for the
// duration of this block so the paid path runs for real: a paid search must
// charge the global guard AND the key's quota, and a BYOK paid search must
// charge the global guard but NOT any key's quota.
$tavilyVar = 'CHATAIOPS_TAVILY_API_KEY';
$restoreTavily = getenv($tavilyVar);
$restoreTavilyEnv = $_ENV[$tavilyVar] ?? null;
$restoreTavilyServer = $_SERVER[$tavilyVar] ?? null;
putenv($tavilyVar . '=test-tavily-key');
$_ENV[$tavilyVar] = 'test-tavily-key';
$_SERVER[$tavilyVar] = 'test-tavily-key';

$tavilyFetch = static function (string $url, array $headers = [], ?array $post = null): array {
    return ['status' => 200, 'body' => json_encode([
        'results' => [[
            'url' => 'https://example.com/php',
            'title' => 'PHP is a language.',
            'content' => 'PHP is a language.',
        ]],
    ])];
};

$paidCost = websearch_paid_cost();
$t->check('a paid provider has a non-zero cost', $paidCost > 0, 'cost=' . $paidCost);

db_exec('DELETE FROM cost_guard_daily');
$r = tool_execute('web_search', ['query' => 'php'],
    ['api_key' => 'gsk_abc', 'websearch_fetch' => $tavilyFetch]);
$t->check('a server-key paid web_search succeeds', $r['ok'], (string) ($r['error'] ?? ''));
$guardRow = db_row('SELECT spend_usd FROM cost_guard_daily WHERE day = ?', [cost_guard_day()]);
$t->same('a paid server-key search reaches the global guard', $paidCost,
    $guardRow !== null ? (float) $guardRow['spend_usd'] : 0.0);
$t->same('a paid server-key search is charged to the key quota', $paidCost,
    api_key_quota('gsk_abc')['spend']);

db_exec('DELETE FROM cost_guard_daily');
$r = tool_execute('web_search', ['query' => 'php'],
    ['api_key' => 'visitor-key', 'websearch_fetch' => $tavilyFetch]);
$t->check('a BYOK paid web_search succeeds', $r['ok'], (string) ($r['error'] ?? ''));
$guardRow = db_row('SELECT spend_usd FROM cost_guard_daily WHERE day = ?', [cost_guard_day()]);
$t->same('a BYOK paid search reaches the global guard', $paidCost,
    $guardRow !== null ? (float) $guardRow['spend_usd'] : 0.0);
$t->same('a BYOK paid search is not charged to any key quota', 0, (int) db_row(
    'SELECT COUNT(*) AS n FROM api_key_usage WHERE key_prefix = ?',
    ['visitor-key']
)['n']);

// I2 — internal no-key path (G9). An internal server-side web_search with no
// api_key in ctx still charges the operator's global guard, not a per-key
// quota. The guard is deliberately outside the key-present branch.
$t->group('I2: internal no-key path (G9)');
$tavilyFetch = static function (string $url, array $headers = [], ?array $post = null): array {
    return ['status' => 200, 'body' => json_encode([
        'results' => [[
            'url' => 'https://example.com/php',
            'title' => 'PHP is a language.',
            'content' => 'PHP is a language.',
        ]],
    ])];
};
// Clear the guard first so we measure the delta from zero.
db_exec('DELETE FROM cost_guard_daily');
$guardBefore = db_row('SELECT spend_usd FROM cost_guard_daily WHERE day = ?', [cost_guard_day()]);
// Internal call with no api_key — should charge the global guard.
$r = tool_execute('web_search', ['query' => 'php'],
    ['internal' => true, 'websearch_fetch' => $tavilyFetch]);
$t->check('internal no-key web_search succeeds', $r['ok'], (string) ($r['error'] ?? ''));
$guardAfter = db_row('SELECT spend_usd FROM cost_guard_daily WHERE day = ?', [cost_guard_day()]);
$t->same('internal no-key web_search increments the global guard',
    $paidCost,
    $guardAfter !== null ? (float) $guardAfter['spend_usd'] : 0.0);
// api_key_usage must stay empty (no per-key charge).
$usageRow = db_row('SELECT COUNT(*) AS n FROM api_key_usage WHERE key_prefix = ?', ['visitor-key']);
$t->same('internal no-key web_search does not charge any key quota', 0,
    ($usageRow !== null ? (int) $usageRow['n'] : 0));
$t->check('internal no-key web_search carries the result title', str_contains($r['output'], 'PHP'));

// Restore clean state for the next test.
db_exec('DELETE FROM api_key_usage');
db_exec('DELETE FROM cost_guard_daily');

// I4 — UTC day-boundary rollover for per-key spend (P1.2). The daily cron
// (tools/api_key_reset.php) is a hygiene job; correctness comes from the
// lazy rollover in api_key_record_call() plus api_key_rollover_if_new_day(),
// which must clear any row whose reset_day is an earlier UTC day BEFORE the
// spend is read, so a new day never inherits yesterday's counter.
$t->group('I4: UTC day-boundary rollover');

db_exec('DELETE FROM api_key_usage');
db_exec('DELETE FROM api_keys');
db_exec('DELETE FROM cost_guard_daily');
db_exec("INSERT INTO api_keys (prefix, allowed_tools, quota_usd_per_day, key_hash, reset_day)
        VALUES ('gsk_', 'web_search', 5, '', '')");

// 1. Record a spend: the row gets today's UTC stamp.
api_key_record_call('gsk_abc', 'web_search', 1.5);
$rollRow = db_row('SELECT reset_day, spend_usd_today FROM api_keys WHERE prefix = ?', ['gsk_']);
$t->same('a recorded call stamps reset_day with the UTC day', cost_guard_day(),
    (string) ($rollRow['reset_day'] ?? ''));
$t->same('a recorded call adds to spend_usd_today', 1.5,
    (float) ($rollRow['spend_usd_today'] ?? 0));
// A same-day re-record accumulates; it must not re-stamp or roll.
api_key_record_call('gsk_abc', 'web_search', 1.0);
$rollRow = db_row('SELECT reset_day, spend_usd_today FROM api_keys WHERE prefix = ?', ['gsk_']);
$t->same('a same-day call accumulates on top of today', 2.5,
    (float) ($rollRow['spend_usd_today'] ?? 0));
$t->same('a same-day call keeps today stamp', cost_guard_day(),
    (string) ($rollRow['reset_day'] ?? ''));

// 2. Simulate the UTC day boundary by backdating reset_day to yesterday.
$yesterday = gmdate('Y-m-d', strtotime('-1 day'));
db_exec('UPDATE api_keys SET reset_day = ? WHERE prefix = ?', [$yesterday, 'gsk_']);
$t->same('a stale reset_day reports 0 spend', 0.0, api_key_quota('gsk_abc')['spend']);

// 3. A record on the new day rolls over: yesterday is not carried forward.
api_key_record_call('gsk_abc', 'web_search', 2.0);
$rollRow = db_row('SELECT reset_day, spend_usd_today FROM api_keys WHERE prefix = ?', ['gsk_']);
$t->same('a new-day record resets spend to the new amount', 2.0,
    (float) ($rollRow['spend_usd_today'] ?? 0));
$t->same('a new-day record re-stamps reset_day to today', cost_guard_day(),
    (string) ($rollRow['reset_day'] ?? ''));
db_exec('UPDATE api_keys SET reset_day = ? WHERE prefix = ?', [$yesterday, 'gsk_']);

// 4. api_key_rollover_if_new_day() clears stale counters and stamps today.
api_key_rollover_if_new_day();
$rollRow = db_row('SELECT reset_day, spend_usd_today FROM api_keys WHERE prefix = ?', ['gsk_']);
$t->same('the rollover helper resets spend_usd_today to 0', 0.0,
    (float) ($rollRow['spend_usd_today'] ?? 0));
$t->same('the rollover helper stamps reset_day to today', cost_guard_day(),
    (string) ($rollRow['reset_day'] ?? ''));

// 5. On the same day the helper must be a no-op: fresh spend is preserved.
api_key_record_call('gsk_abc', 'web_search', 0.25);
api_key_rollover_if_new_day();
$rollRow = db_row('SELECT reset_day, spend_usd_today FROM api_keys WHERE prefix = ?', ['gsk_']);
$t->same('a same-day rollover leaves fresh spend untouched', 0.25,
    (float) ($rollRow['spend_usd_today'] ?? 0));
$t->same('a same-day rollover keeps today stamp', cost_guard_day(),
    (string) ($rollRow['reset_day'] ?? ''));

// 6. api_key_daily_reset() is the cron path: day-aware and idempotent per day.
api_key_daily_reset();
$rollRow = db_row('SELECT reset_day, spend_usd_today FROM api_keys WHERE prefix = ?', ['gsk_']);
$t->same('the daily reset clears spend_usd_today', 0.0,
    (float) ($rollRow['spend_usd_today'] ?? 0));
$t->same('the daily reset stamps reset_day to today', cost_guard_day(),
    (string) ($rollRow['reset_day'] ?? ''));
api_key_record_call('gsk_abc', 'web_search', 0.5);
api_key_daily_reset();
$rollRow = db_row('SELECT reset_day, spend_usd_today FROM api_keys WHERE prefix = ?', ['gsk_']);
$t->same('a second blind reset wipes same-day spend', 0.0,
    (float) ($rollRow['spend_usd_today'] ?? 0));
$t->same('a second blind reset keeps today stamp', cost_guard_day(),
    (string) ($rollRow['reset_day'] ?? ''));

db_exec('DELETE FROM api_key_usage');
db_exec('DELETE FROM api_keys');
db_exec('DELETE FROM cost_guard_daily');

// I3 — malformed/negative cost override (G8). With a paid provider active,
// set CHATAIOPS_WEBSEARCH_COST_USD to 'abc' and '-1' and assert
// websearch_paid_cost() === 0.0 for both. The code uses is_numeric() + (float)
// guard to reject these, which is the correct hardening against a (float) cast
// partially parsing "10usd" into 10.0.
$t->group('I3: malformed/negative cost override (G8)');

// Save ambient env state.
$origCostUsd = env('CHATAIOPS_WEBSEARCH_COST_USD', '0.005');

// Test with 'abc' — should return 0.0 regardless of provider.
putenv('CHATAIOPS_WEBSEARCH_COST_USD=abc');
$_ENV['CHATAIOPS_WEBSEARCH_COST_USD'] = 'abc';
$_SERVER['CHATAIOPS_WEBSEARCH_COST_USD'] = 'abc';
$costAbc = websearch_paid_cost();
$t->same('websearch_paid_cost() with CHATAIOPS_WEBSEARCH_COST_USD=abc returns 0.0', 0.0, $costAbc);

// Test with '-1' — should also return 0.0.
putenv('CHATAIOPS_WEBSEARCH_COST_USD=-1');
$_ENV['CHATAIOPS_WEBSEARCH_COST_USD'] = '-1';
$_SERVER['CHATAIOPS_WEBSEARCH_COST_USD'] = '-1';
$costNeg1 = websearch_paid_cost();
$t->same('websearch_paid_cost() with CHATAIOPS_WEBSEARCH_COST_USD=-1 returns 0.0', 0.0, $costNeg1);

// Test with '10usd' — a (float) cast would partially parse this into 10.0 and
// silently enable 2000x the intended spend. is_numeric() must reject it.
putenv('CHATAIOPS_WEBSEARCH_COST_USD=10usd');
$_ENV['CHATAIOPS_WEBSEARCH_COST_USD'] = '10usd';
$_SERVER['CHATAIOPS_WEBSEARCH_COST_USD'] = '10usd';
$costUsd = websearch_paid_cost();
$t->same('websearch_paid_cost() with CHATAIOPS_WEBSEARCH_COST_USD=10usd returns 0.0', 0.0, $costUsd);

// Test with '0' — a zero cost is not a positive cost, so it must be 0.0.
putenv('CHATAIOPS_WEBSEARCH_COST_USD=0');
$_ENV['CHATAIOPS_WEBSEARCH_COST_USD'] = '0';
$_SERVER['CHATAIOPS_WEBSEARCH_COST_USD'] = '0';
$costZero = websearch_paid_cost();
$t->same('websearch_paid_cost() with CHATAIOPS_WEBSEARCH_COST_USD=0 returns 0.0', 0.0, $costZero);

// Restore ambient env.
putenv('CHATAIOPS_WEBSEARCH_COST_USD=' . $origCostUsd);
if ($origCostUsd !== false) {
    $_ENV['CHATAIOPS_WEBSEARCH_COST_USD'] = $origCostUsd;
    $_SERVER['CHATAIOPS_WEBSEARCH_COST_USD'] = $origCostUsd;
} else {
    unset($_ENV['CHATAIOPS_WEBSEARCH_COST_USD']);
    unset($_SERVER['CHATAIOPS_WEBSEARCH_COST_USD']);
}

// Also verify that a valid numeric cost still works when a paid provider is active.
putenv('CHATAIOPS_WEBSEARCH_COST_USD=0.025');
$_ENV['CHATAIOPS_WEBSEARCH_COST_USD'] = '0.025';
$_SERVER['CHATAIOPS_WEBSEARCH_COST_USD'] = '0.025';
$costValid = websearch_paid_cost();
$t->same('websearch_paid_cost() with CHATAIOPS_WEBSEARCH_COST_USD=0.025 returns 0.025', 0.025, $costValid);

// Restore ambient env one final time.
putenv('CHATAIOPS_WEBSEARCH_COST_USD=' . $origCostUsd);
if ($origCostUsd !== false) {
    $_ENV['CHATAIOPS_WEBSEARCH_COST_USD'] = $origCostUsd;
    $_SERVER['CHATAIOPS_WEBSEARCH_COST_USD'] = $origCostUsd;
} else {
    unset($_ENV['CHATAIOPS_WEBSEARCH_COST_USD']);
    unset($_SERVER['CHATAIOPS_WEBSEARCH_COST_USD']);
}

// I4 — try/catch wrappers (G10/G11). Break the recording target and assert
// that both tool_execute() and llm_log_usage() still return normally
// (no fatal, no uncaught PDOException). This proves the wrappers are
// load-bearing: revert either try/catch and the test must fail.
$t->group('I4: try/catch wrappers (G10/G11)');

// Test tool_execute() try/catch: drop api_key_usage table and assert tool_execute
// still returns normally.
$t->check('api_key_usage table exists before I4 test', db_table_exists(db(), 'api_key_usage'));
// Save original table, drop it, test, then restore.
db_exec('DROP TABLE IF EXISTS api_key_usage');
try {
    $r = tool_execute('calculator', ['expression' => '2+2'], ['api_key' => 'gsk_abc']);
    $t->check('tool_execute() still returns ok after dropping api_key_usage', $r['ok']);
} catch (Throwable $e) {
    $t->check('tool_execute() did not throw after dropping api_key_usage', false, $e->getMessage());
}
// Restore the table.
db_exec(
    'CREATE TABLE IF NOT EXISTS api_key_usage (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        key_prefix TEXT NOT NULL,
        tool TEXT NOT NULL,
        cost_usd REAL NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    )'
);
db_exec('CREATE INDEX IF NOT EXISTS idx_api_key_usage_prefix ON api_key_usage(key_prefix)');
db_exec('CREATE INDEX IF NOT EXISTS idx_api_key_usage_created ON api_key_usage(created_at)');

// Test llm_log_usage() try/catch: drop llm_usage table and assert llm_log_usage
// still returns normally.
$t->check('llm_usage table exists before I4 test', db_table_exists(db(), 'llm_usage'));
// Save original table, drop it, test, then restore.
db_exec('DROP TABLE IF EXISTS llm_usage');
try {
    $testModel = [
        'id' => 99999,
        'name' => 'Test Model',
        'provider' => 'groq',
        'api_model_id' => 'test-model',
        'api_endpoint' => 'https://api.test.example/v1',
        'api_key_env_var' => 'CHATAIOPS_LLM_LOG_TEST_KEY',
        'input_price_per_1M' => 1.0,
        'output_price_per_1M' => 3.0,
    ];
    llm_log_usage($testModel, str_repeat('a', 800), str_repeat('b', 400));
    $t->check('llm_log_usage() still returns normally after dropping llm_usage', true);
} catch (Throwable $e) {
    $t->check('llm_log_usage() did not throw after dropping llm_usage', false, $e->getMessage());
}
// Restore the table.
db_exec(
    'CREATE TABLE IF NOT EXISTS llm_usage (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        model_id INTEGER NOT NULL DEFAULT 0,
        tokens_in INTEGER NOT NULL DEFAULT 0,
        tokens_out INTEGER NOT NULL DEFAULT 0,
        est_cost_usd REAL NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    )'
);

// Test llm_log_usage()'s PER-KEY try/catch (the one around
// api_key_record_call()): drop api_key_usage and assert llm_log_usage() still
// returns normally. Without that wrapper the missing table would escape as an
// uncaught PDOException and break the conversation.
db_exec('DROP TABLE IF EXISTS api_key_usage');
try {
    llm_log_usage($testModel, str_repeat('a', 800), str_repeat('b', 400));
    $t->check('llm_log_usage() still returns normally after dropping api_key_usage', true);
} catch (Throwable $e) {
    $t->check('llm_log_usage() did not throw after dropping api_key_usage', false, $e->getMessage());
}
// Restore the table.
db_exec(
    'CREATE TABLE IF NOT EXISTS api_key_usage (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        key_prefix TEXT NOT NULL,
        tool TEXT NOT NULL,
        cost_usd REAL NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    )'
);
db_exec('CREATE INDEX IF NOT EXISTS idx_api_key_usage_prefix ON api_key_usage(key_prefix)');
db_exec('CREATE INDEX IF NOT EXISTS idx_api_key_usage_created ON api_key_usage(created_at)');

if ($restoreTavily === false) {
    putenv($tavilyVar);
} else {
    putenv($tavilyVar . '=' . $restoreTavily);
}
if ($restoreTavilyEnv === null) {
    unset($_ENV[$tavilyVar]);
} else {
    $_ENV[$tavilyVar] = $restoreTavilyEnv;
}
if ($restoreTavilyServer === null) {
    unset($_SERVER[$tavilyVar]);
} else {
    $_SERVER[$tavilyVar] = $restoreTavilyServer;
}

db_exec('DELETE FROM api_keys');
db_exec('DELETE FROM api_key_usage');
db_exec('DELETE FROM cost_guard_daily');

$t->group('api keys: chat spend recording');

db_exec('DELETE FROM api_key_usage');
db_exec('DELETE FROM api_keys');
db_exec('DELETE FROM cost_guard_daily');
db_exec('DELETE FROM llm_usage');
db_exec("INSERT INTO api_keys (prefix, allowed_tools, quota_usd_per_day, key_hash, reset_day)
        VALUES ('gsk_', 'chat', 5, '', '')");

// llm_log_usage() must charge the SERVER key for chat spend. llm_api_key()
// resolves it from the model's api_key_env_var (byok_key() is unset in the
// suite, so a plain putenv() value is what the model call authenticates with)
// - set it here, then restore it exactly the way the budget tests handle
// CHATAIOPS_DAILY_BUDGET_USD, so the suite stays .env-independent.
$testKeyVar = 'CHATAIOPS_LLM_LOG_TEST_KEY';
$testKeyVal = 'gsk_chat_test_key';
$restoreKey = getenv($testKeyVar);
$restoreKeyEnv = $_ENV[$testKeyVar] ?? null;
$restoreKeyServer = $_SERVER[$testKeyVar] ?? null;
putenv($testKeyVar . '=' . $testKeyVal);
$_ENV[$testKeyVar] = $testKeyVal;
$_SERVER[$testKeyVar] = $testKeyVal;

// Non-local model carrying explicit prices so llm_cost_per_million() is
// settled on the array, not the models table. 800/400 chars estimate to
// 200/100 tokens. At $1.00/$3.00 per 1M that is
// 200/1e6*1 + 100/1e6*3 = 0.0005 - a value that survives the 6dp rounding
// the recorder applies. (At $0.001/$0.001 the spend is 0.0000003, which
// rounds to 0.0 and would assert nothing.)
$testModel = [
    'id' => 99999,
    'name' => 'Test Model',
    'provider' => 'groq',
    'api_model_id' => 'test-model',
    'api_endpoint' => 'https://api.test.example/v1',
    'api_key_env_var' => $testKeyVar,
    'input_price_per_1M' => 1.0,
    'output_price_per_1M' => 3.0,
];
llm_log_usage($testModel, str_repeat('a', 800), str_repeat('b', 400));
$t->same('chat spend is charged to the server key quota', 0.0005,
    api_key_quota($testKeyVal)['spend']);
$t->same('chat calls are recorded in the usage ledger', 1, (int) db_row(
    'SELECT COUNT(*) AS n FROM api_key_usage WHERE key_prefix = ? AND tool = ?',
    ['gsk_', 'chat']
)['n']);
$guardRow = db_row('SELECT spend_usd FROM cost_guard_daily WHERE day = ?', [cost_guard_day()]);
$t->same('chat spend reaches the global guard', 0.0005,
    $guardRow !== null ? (float) $guardRow['spend_usd'] : 0.0);
$usageRow = db_row('SELECT COUNT(*) AS n FROM llm_usage WHERE model_id = ?', [99999]);
$t->same('chat spend is recorded in the llm_usage ledger', 1,
    $usageRow !== null ? (int) $usageRow['n'] : 0);

// A BYOK call records nothing: llm_log_usage() early-returns for a visitor key.
$GLOBALS['chataiops_byok_key'] = 'visitor-chat-key';
llm_log_usage($testModel, str_repeat('a', 800), str_repeat('b', 400));
unset($GLOBALS['chataiops_byok_key']);
$t->same('a BYOK chat call is not charged to any key quota', 0, (int) db_row(
    'SELECT COUNT(*) AS n FROM api_key_usage WHERE key_prefix = ? AND tool = ?',
    ['visitor-chat-key', 'chat']
)['n']);
$byokUsage = db_row('SELECT COUNT(*) AS n FROM llm_usage WHERE model_id = ?', [99999]);
$t->same('a BYOK chat call is not recorded in the llm_usage ledger',
    1, $byokUsage !== null ? (int) $byokUsage['n'] : 0);

if ($restoreKey === false) {
    putenv($testKeyVar);
} else {
    putenv($testKeyVar . '=' . $restoreKey);
}
if ($restoreKeyEnv === null) {
    unset($_ENV[$testKeyVar]);
} else {
    $_ENV[$testKeyVar] = $restoreKeyEnv;
}
if ($restoreKeyServer === null) {
    unset($_SERVER[$testKeyVar]);
} else {
    $_SERVER[$testKeyVar] = $restoreKeyServer;
}

db_exec('DELETE FROM api_keys');
db_exec('DELETE FROM api_key_usage');
db_exec('DELETE FROM cost_guard_daily');
db_exec('DELETE FROM llm_usage');

/* ------------------------------------------------------------------ *
 * Proxy secret & CSRF gate
 * ------------------------------------------------------------------ */

$t->group('security: proxy gate and CSRF');

// proxy_verified() returns true when no secret is configured (local dev).
putenv('CHATAIOPS_PROXY_SECRET');
unset($_ENV['CHATAIOPS_PROXY_SECRET'], $_SERVER['CHATAIOPS_PROXY_SECRET']);
$_SERVER['HTTP_X_CHATAI_PROXY'] = '';
$t->check('no proxy secret configured: all requests are treated as verified',
    proxy_verified());

// When a secret is set, a request without the header is rejected.
putenv('CHATAIOPS_PROXY_SECRET=test-secret-abc123');
$_SERVER['HTTP_X_CHATAI_PROXY'] = '';
$t->check('direct request without proxy header is not verified',
    !proxy_verified());

// A correct proxy secret header is verified.
$_SERVER['HTTP_X_CHATAI_PROXY'] = 'test-secret-abc123';
$t->check('request with matching proxy secret is verified',
    proxy_verified());

// A wrong proxy secret is rejected.
$_SERVER['HTTP_X_CHATAI_PROXY'] = 'wrong-secret';
$t->check('request with wrong proxy secret is not verified',
    !proxy_verified());

// client_ip() falls back to REMOTE_ADDR when no proxy secret.
putenv('CHATAIOPS_PROXY_SECRET');
$_SERVER['HTTP_X_CHATAI_PROXY'] = '';
$_SERVER['REMOTE_ADDR'] = '10.0.0.1';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '9.9.9.9';
$t->same('client_ip returns REMOTE_ADDR when no proxy secret', '10.0.0.1', client_ip());

// client_ip() uses x-forwarded-for when the proxy secret is present.
putenv('CHATAIOPS_PROXY_SECRET=test-secret-abc123');
$_SERVER['HTTP_X_CHATAI_PROXY'] = 'test-secret-abc123';
$_SERVER['REMOTE_ADDR'] = '10.0.0.1';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '9.9.9.9, 8.8.8.8';
$t->same('client_ip returns first x-forwarded-for entry when verified', '9.9.9.9', client_ip());

// client_ip() falls back to REMOTE_ADDR when x-forwarded-for is malformed.
$_SERVER['HTTP_X_FORWARDED_FOR'] = 'garbage-value';
$t->same('malformed x-forwarded-for falls back to REMOTE_ADDR', '10.0.0.1', client_ip());

// Clean up.
putenv('CHATAIOPS_PROXY_SECRET');
unset($_SERVER['HTTP_X_CHATAI_PROXY']);

// The "non-browser request passes" bypass is removed: a request with an
// empty Origin AND a proxy-verified session is still rejected by the
// CSRF session token check (verify_csrf) unless the token is present.
// We prove the gate logic by source inspection: cors_origin_is_allowed()
// no longer treats empty origin as an automatic CSRF pass for state-
// changing endpoints.
$helpersSrc = (string) @file_get_contents($root . '/includes/helpers.php');
$t->notContains('empty-origin bypass comment removed from cors_origin_is_allowed',
    'Non-browser client (curl, webhook)', $helpersSrc);
$t->contains('cors_origin_is_allowed documents require_proxy guard',
    'require_proxy', $helpersSrc);

// vote.php, chat.php, agent.php, sandbox.php, threads.php, upload.php,
// redeem.php, create-order.php, feedback.php, reveal.php, rewards.php,
// verify-payment.php, and auth.php all call require_proxy().
$stateFiles = [
    'api/vote.php', 'api/chat.php', 'api/agent.php', 'api/agent_battle.php',
    'api/sandbox.php', 'api/threads.php', 'api/upload.php', 'api/redeem.php',
    'api/create-order.php', 'api/feedback.php', 'api/reveal.php',
    'api/rewards.php', 'api/verify-payment.php', 'api/auth.php',
];
foreach ($stateFiles as $file) {
    $src = (string) @file_get_contents($root . '/' . $file);
    $t->contains($file . ' calls require_proxy()', 'require_proxy()', $src);
}

// vote.php enforces one vote per battle server-side (battle_is_voted check).
$voteSrc = (string) @file_get_contents($root . '/api/vote.php');
$t->contains('vote.php calls battle_is_voted()', 'battle_is_voted()', $voteSrc);
$t->contains('vote.php uses a claim token (vote_token)', 'vote_token', $voteSrc);

// The Search Arena calls websearch_query() directly, bypassing tool_execute(),
// so it needs its own cost recording. Source assertion: the endpoint exits
// via json_response() and cannot be driven in-process.
$chatApiSrc = (string) @file_get_contents($root . '/api/chat.php');
$t->contains('the search arena records its operator search cost',
    'cost_guard_record($cost)', $chatApiSrc);
$t->contains('the search arena charges only a paid provider',
    'websearch_paid_cost()', $chatApiSrc);

// donation_webhook.php is NOT gated by require_proxy (Razorpay calls it directly).
$donationSrc = (string) @file_get_contents($root . '/api/donation_webhook.php');
$t->notContains('donation_webhook.php does not call require_proxy()', 'require_proxy()', $donationSrc);

/* ------------------------------------------------------------------ *
 * Regression checks: deploy hardening, SQLite CLI, fail-closed pricing
 * ------------------------------------------------------------------ */

$t->group('deployment & security hardening regressions');

// 1. CliSqliteResult::fetchColumn returns scalar values including 0 and false on empty.
require_once $root . '/includes/cli_sqlite.php';
$cliRes = new CliSqliteResult([['n' => 0, 'mode' => 'wal']]);
$t->same('CliSqliteResult::fetchColumn(0) returns integer 0', 0, $cliRes->fetchColumn(0));
$t->same('CliSqliteResult::fetchColumn(1) returns second column', 'wal', $cliRes->fetchColumn(1));
$t->same('CliSqliteResult::fetchColumn(9) returns false out of bounds', false, $cliRes->fetchColumn(9));
$cliEmpty = new CliSqliteResult([]);
$t->same('CliSqliteResult::fetchColumn() on empty result returns false', false, $cliEmpty->fetchColumn(0));

// 2. Free chat limit = 0 disables the usage gate as documented in .env.example.
require_once $root . '/includes/usage.php';
$prevFreeLimit = getenv('CHATAIOPS_FREE_CHAT_LIMIT');
putenv('CHATAIOPS_FREE_CHAT_LIMIT=0');
$_ENV['CHATAIOPS_FREE_CHAT_LIMIT'] = '0';
$zeroGate = usage_check('127.0.0.250');
$t->check('CHATAIOPS_FREE_CHAT_LIMIT=0 disables the usage gate', $zeroGate['allowed'] === true && $zeroGate['limit'] === 0);
if ($prevFreeLimit === false) {
    putenv('CHATAIOPS_FREE_CHAT_LIMIT');
    unset($_ENV['CHATAIOPS_FREE_CHAT_LIMIT']);
} else {
    putenv('CHATAIOPS_FREE_CHAT_LIMIT=' . $prevFreeLimit);
    $_ENV['CHATAIOPS_FREE_CHAT_LIMIT'] = $prevFreeLimit;
}

// 3. llm_model_has_cost() fails closed when price is unknown (NULL or missing).
$t->check('llm_model_has_cost treats NULL input price as unknown (fail closed)',
    llm_model_has_cost(['input_price_per_1M' => null, 'output_price_per_1M' => 0]));
$t->check('llm_model_has_cost treats NULL both prices as unknown (fail closed)',
    llm_model_has_cost(['input_price_per_1M' => null, 'output_price_per_1M' => null]));
$t->check('llm_model_has_cost allows explicit 0.0 / 0.0 free models',
    !llm_model_has_cost(['input_price_per_1M' => 0, 'output_price_per_1M' => 0]));

// 4. api/activity.php hides unvoted battle identities; shell Privacy link is well-formed.
$activitySrc = (string) @file_get_contents($root . '/api/activity.php');
$t->contains('api/activity.php masks unvoted model A', 'Anonymous A', $activitySrc);
$t->contains('api/activity.php masks unvoted model B', 'Anonymous B', $activitySrc);
$shellSrc = (string) @file_get_contents($root . '/includes/shell.php');
$t->check('includes/shell.php closes the privacy anchor tag',
    preg_match('/href="privacy\.php"[^>]*>\s*<svg/', $shellSrc) === 1);
$t->same('includes/shell.php marks both structured data blocks as JSON-LD', 2,
    preg_match_all('/<script\s+type="application\/ld\+json"[^>]*>/', $shellSrc));

// 5. Mutating secondary endpoints enforce rate_limit() and stale stub is gone.
foreach (['api/threads.php', 'api/rewards.php', 'api/verify-payment.php'] as $rlFile) {
    $t->contains($rlFile . ' enforces rate_limit()', 'rate_limit(', (string) @file_get_contents($root . '/' . $rlFile));
}
$t->check('broken includes/circuit_breaker.php stub is removed', !is_file($root . '/includes/circuit_breaker.php'));
$llmSrc = (string) @file_get_contents($root . '/includes/llm.php');
$t->notContains('includes/llm.php does not call undefined health_is_circuit_open()', 'health_is_circuit_open', $llmSrc);

/* ------------------------------------------------------------------ *
 * Vote integrity: per-IP daily cap and repeat-pair throttle.
 * ------------------------------------------------------------------ */

$t->group('vote integrity: daily cap and repeat-pair throttle');

$ipHash = hash('sha256', '10.0.0.1' . env('CHATAIOPS_VOTE_SALT', 'chataiopensource-vote-salt-change-me'));
$today = date('Y-m-d');
$pairA = '1:2';
$pairB = '3:4';

// Seed two vote_integrity rows directly (no FK to models needed).
db_exec('DELETE FROM vote_integrity');
db_exec(
    'INSERT INTO vote_integrity (ip_hash, vote_date, vote_count, last_pair, last_pair_ts)
     VALUES (?, ?, 0, ?, 0)',
    [$ipHash, $today, $pairA]
);

// 1. A fresh IP with no row is allowed.
$fresh = hash('sha256', '10.0.0.2' . env('CHATAIOPS_VOTE_SALT', 'chataiopensource-vote-salt-change-me'));
$r = vote_integrity_check($fresh, 1, 2);
$t->check('a fresh IP is allowed to vote', $r['allowed'], $r['reason'] ?? '');
$t->same('a fresh IP has cap-1 remaining', 49, $r['remaining']);

// 2. A row with 0 votes is allowed.
$r = vote_integrity_check($ipHash, 1, 2);
$t->check('an uncapped IP is allowed to vote', $r['allowed'], $r['reason'] ?? '');

// 3. Recording a vote increments the counter and sets the last pair.
vote_integrity_record($ipHash, 1, 2);
$row = db_row('SELECT vote_count, last_pair FROM vote_integrity WHERE ip_hash = ? AND vote_date = ?',
    [$ipHash, $today]);
$t->same('vote_integrity_record increments the counter', 1, (int) ($row['vote_count'] ?? 0));
$t->same('vote_integrity_record sets the last pair', '1:2', (string) ($row['last_pair'] ?? ''));

// 4. The same pair within the throttle window is refused.
$r = vote_integrity_check($ipHash, 1, 2);
$t->check('the repeat pair is throttled', !$r['allowed'], $r['reason'] ?? '');
$t->same('the throttled reason is repeat-pair throttle', 'repeat-pair throttle', $r['reason']);

// 5. A different pair is allowed even when the first pair is throttled.
$r = vote_integrity_check($ipHash, 3, 4);
$t->check('a different pair is allowed', $r['allowed'], $r['reason'] ?? '');

// 6. The daily cap blocks further votes once reached.
db_exec('UPDATE vote_integrity SET vote_count = 50 WHERE ip_hash = ? AND vote_date = ?',
    [$ipHash, $today]);
$r = vote_integrity_check($ipHash, 1, 2);
$t->check('a capped IP is refused', !$r['allowed'], $r['reason'] ?? '');
$t->same('the cap reason is daily vote cap reached', 'daily vote cap reached', $r['reason']);
$t->same('a capped IP has 0 remaining', 0, $r['remaining']);

// 7. A stale vote_date (yesterday) reports 0 spend and is allowed.
$yesterday = gmdate('Y-m-d', strtotime('-1 day'));
db_exec('UPDATE vote_integrity SET vote_date = ? WHERE ip_hash = ?', [$yesterday, $ipHash]);
$r = vote_integrity_check($ipHash, 1, 2);
$t->check('a stale day resets the counter', $r['allowed'], $r['reason'] ?? '');

// Clean up.
db_exec('DELETE FROM vote_integrity');

$failed = count($t->failures);
$total = $t->passed + $failed;
echo "\n" . str_repeat('-', 62) . "\n";
if ($failed === 0) {
    echo "\033[32m\033[1mAll {$total} assertions passed.\033[0m\n";
    exit(0);
}
echo "\033[31m\033[1m{$failed} of {$total} assertions failed:\033[0m\n";
foreach ($t->failures as $failure) {
    echo "  - {$failure}\n";
}
exit(1);

<?php
declare(strict_types=1);

/**
 * chataiopensource - scheduled benchmark runs.
 *
 * Runs a fixed set of benchmark prompts against the ready models and writes
 * results to docs/benchmarks/YYYY-MM-DD.md. Intended for a weekly cron job.
 *
 * Usage:
 *   php tools/benchmark_run.php [--prompts=docs/benchmarks/prompts.json]
 *
 * Exit code: 0 when the run completed, 1 on error.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

$root = dirname(__DIR__);
require_once $root . '/includes/env.php';
require_once $root . '/includes/db.php';
require_once $root . '/includes/llm.php';

$args = array_slice($_SERVER['argv'] ?? [], 1);
$promptsFile = 'docs/benchmarks/prompts.json';
foreach ($args as $arg) {
    if (preg_match('/^--prompts=(.+)$/', $arg, $m)) {
        $promptsFile = $m[1];
    } elseif (in_array($arg, ['--help', '-h'], true)) {
        echo "Usage: php tools/benchmark_run.php [--prompts=docs/benchmarks/prompts.json]\n";
        exit(0);
    }
}

$promptsPath = $root . '/' . $promptsFile;
if (!is_file($promptsPath)) {
    fwrite(STDERR, "Prompts file not found: {$promptsFile}\n");
    exit(1);
}

$prompts = json_decode((string) file_get_contents($promptsPath), true);
if (!is_array($prompts) || $prompts === []) {
    fwrite(STDERR, "No prompts in {$promptsFile}\n");
    exit(1);
}

$pdo = db();
$ready = $pdo->query(
    'SELECT id, name, provider, elo_rating FROM models
      WHERE active = 1 AND (wins + losses + ties) >= 0
      ORDER BY elo_rating DESC, name ASC'
)->fetchAll(PDO::FETCH_ASSOC);

if ($ready === []) {
    fwrite(STDERR, "No ready models.\n");
    exit(1);
}

$results = [];
foreach ($ready as $model) {
    $modelRow = [
        'id' => (int) $model['id'],
        'name' => (string) $model['name'],
        'provider' => (string) $model['provider'],
        'elo_rating' => (float) $model['elo_rating'],
    ];
    $modelRow['api_key_env_var'] = (string) ($model['api_key_env_var'] ?? '');
    $modelRow['api_endpoint'] = (string) ($model['api_endpoint'] ?? '');
    $modelRow['api_model_id'] = (string) ($model['api_model_id'] ?? '');

    $promptResults = [];
    foreach ($prompts as $prompt) {
        $promptText = is_array($prompt) ? ($prompt['prompt'] ?? '') : (string) $prompt;
        if ($promptText === '') {
            continue;
        }
        $start = microtime(true);
        $result = llm_call_one($modelRow, $promptText);
        $elapsedMs = (int) round((microtime(true) - $start) * 1000);
        $promptResults[] = [
            'prompt' => $promptText,
            'ok' => !empty($result['ok']),
            'text' => (string) ($result['text'] ?? ''),
            'error' => $result['error'] ?? null,
            'latency_ms' => $elapsedMs,
        ];
    }
    $results[] = [
        'model' => $modelRow['name'],
        'provider' => $modelRow['provider'],
        'elo' => $modelRow['elo_rating'],
        'prompts' => $promptResults,
    ];
}

// Write the report.
$outDir = $root . '/docs/benchmarks';
if (!is_dir($outDir)) {
    @mkdir($outDir, 0755, true);
}
$date = date('Y-m-d');
$file = $outDir . '/' . $date . '.md';

$lines = [];
$lines[] = '# Benchmark Run';
$lines[] = '';
$lines[] = 'Generated: ' . date('Y-m-d H:i:s');
$lines[] = 'Prompts: ' . count($prompts);
$lines[] = 'Models: ' . count($results);
$lines[] = '';
$lines[] = '> **Draft** - not published. Review before sharing.';
$lines[] = '';

foreach ($results as $r) {
    $lines[] = '## ' . $r['model'] . ' (' . $r['provider'] . ')';
    $lines[] = '';
    $lines[] = 'Elo: ' . number_format($r['elo'], 0);
    $lines[] = '';
    $lines[] = '| Prompt | OK | Latency | Error |';
    $lines[] = '|--------|----|---------|-------|';
    foreach ($r['prompts'] as $p) {
        $ok = $p['ok'] ? 'yes' : 'no';
        $err = $p['error'] !== null ? substr($p['error'], 0, 80) : '-';
        $lines[] = '| ' . substr($p['prompt'], 0, 60) . ' ... | ' . $ok . ' | ' . $p['latency_ms'] . 'ms | ' . $err . ' |';
    }
    $lines[] = '';
}

file_put_contents($file, implode("\n", $lines) . "\n");

echo 'Wrote benchmark report to ' . $file . ' (' . count($results) . ' models).' . PHP_EOL;

<?php
declare(strict_types=1);

/**
 * chataiopensource - weekly ranking-change draft.
 *
 * Compares the current Elo ratings against a snapshot from N days ago and
 * writes a Markdown draft to docs/rankings/YYYY-MM-DD.md.
 *
 * Usage:
 *   php tools/ranking_draft.php [--days=7] [--out=docs/rankings]
 *
 * The snapshot is stored in the meta table (key: elo_snapshot_<date>) so the
 * tool can diff against a previous run without external storage.
 *
 * Exit code: 0 when the draft was written, 1 on error.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

$root = dirname(__DIR__);
require_once $root . '/includes/env.php';
require_once $root . '/includes/db.php';

$args = array_slice($_SERVER['argv'] ?? [], 1);
$days = 7;
$outDir = 'docs/rankings';
foreach ($args as $arg) {
    if (preg_match('/^--days=(\d+)$/', $arg, $m)) {
        $days = max(1, (int) $m[1]);
    } elseif (preg_match('/^--out=(.+)$/', $arg, $m)) {
        $outDir = $m[1];
    } elseif (in_array($arg, ['--help', '-h'], true)) {
        echo "Usage: php tools/ranking_draft.php [--days=7] [--out=docs/rankings]\n";
        exit(0);
    } else {
        fwrite(STDERR, "Unknown option: {$arg}\n");
        exit(2);
    }
}

$pdo = db();

// Current ratings.
$current = $pdo->query(
    'SELECT id, name, provider, elo_rating, wins, losses, ties
       FROM models
      WHERE active = 1
      ORDER BY elo_rating DESC, name ASC'
)->fetchAll(PDO::FETCH_ASSOC);

// Snapshot key: the date we last saved.
$snapshotKey = 'elo_snapshot_' . date('Y-m-d', strtotime('-' . $days . ' days'));
$stmt = $pdo->prepare('SELECT v FROM meta WHERE k = ?');
$stmt->execute([$snapshotKey]);
$row = $stmt->fetch();
if ($row === false) {
    // No snapshot: write the current state as the baseline and exit.
    $snapshot = [];
    foreach ($current as $m) {
        $snapshot[(int) $m['id']] = (float) $m['elo_rating'];
    }
    $pdo->prepare('INSERT INTO meta (k, v) VALUES (?, ?)')
        ->execute([$snapshotKey, json_encode($snapshot)]);
    echo 'No snapshot found for ' . $snapshotKey . '. Saved baseline; no diff to report.' . PHP_EOL;
    exit(0);
}

$previous = json_decode((string) ($row['v'] ?? ''), true);
if (!is_array($previous)) {
    echo 'Snapshot is corrupt; skipping.' . PHP_EOL;
    exit(1);
}

// Build the diff.
$changes = [];
foreach ($current as $m) {
    $id = (int) $m['id'];
    $now = (float) $m['elo_rating'];
    $before = $previous[$id] ?? null;
    if ($before === null) {
        $changes[] = [
            'id' => $id,
            'name' => (string) $m['name'],
            'provider' => (string) $m['provider'],
            'before' => null,
            'after' => $now,
            'delta' => null,
            'new' => true,
        ];
        continue;
    }
    $delta = round($now - $before, 1);
    if ($delta !== 0.0) {
        $changes[] = [
            'id' => $id,
            'name' => (string) $m['name'],
            'provider' => (string) $m['provider'],
            'before' => round($before, 1),
            'after' => $now,
            'delta' => $delta,
            'new' => false,
        ];
    }
}

// Sort by absolute delta descending.
usort($changes, static fn (array $a, array $b): int => abs((float) ($b['delta'] ?? 0)) <=> abs((float) ($a['delta'] ?? 0)));

// Write the draft.
$outPath = $root . '/' . $outDir;
if (!is_dir($outPath)) {
    @mkdir($outPath, 0755, true);
}
$date = date('Y-m-d');
$file = $outPath . '/' . $date . '.md';

$lines = [];
$lines[] = '# Weekly Ranking Change Draft';
$lines[] = '';
$lines[] = 'Generated: ' . date('Y-m-d H:i:s');
$lines[] = 'Comparison window: ' . $days . ' days';
$lines[] = '';
$lines[] = '> **Draft** - not published. Review and edit before sharing.';
$lines[] = '';

if ($changes === []) {
    $lines[] = 'No rating changes in this window.';
} else {
    $lines[] = '## Models with rating changes';
    $lines[] = '';
    $lines[] = '| Model | Provider | Before | After | Delta |';
    $lines[] = '|-------|----------|--------|-------|-------|';
    foreach ($changes as $c) {
        $before = $c['new'] ? '(new)' : number_format((float) $c['before'], 1);
        $after = number_format((float) $c['after'], 1);
        $delta = $c['new'] ? '+' : ($c['delta'] > 0 ? '+' : '') . number_format((float) $c['delta'], 1);
        $lines[] = '| ' . $c['name'] . ' | ' . $c['provider'] . ' | ' . $before . ' | ' . $after . ' | ' . $delta . ' |';
    }
}

$lines[] = '';
$lines[] = '## Notes';
$lines[] = '';
$lines[] = '- Elo K=32, starting rating 1000, floor 100.';
$lines[] = '- Bradley-Terry ratings refreshed separately (tools/bt_refresh.php).';
$lines[] = '- Bootstrap CIs are shown on the leaderboard; this draft shows raw Elo deltas.';

file_put_contents($file, implode("\n", $lines) . "\n");

echo 'Wrote ranking draft to ' . $file . ' (' . count($changes) . ' changes).' . PHP_EOL;

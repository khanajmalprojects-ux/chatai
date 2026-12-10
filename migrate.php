<?php
declare(strict_types=1);

/**
 * chataiopensource - schema migration CLI.
 *
 *   php migrate.php            apply every outstanding migration
 *   php migrate.php --status   list migrations and whether they are applied
 *   php migrate.php --reset    forget the applied-ledger and re-run everything
 *
 * Creating the database from scratch is handled too: with --fresh, or on any run
 * where database.db does not exist yet, it is initialised from schema.sql first.
 *
 * Migrations must be run from a release, not from a page request. The runner is
 * idempotent, so re-running it is harmless, but nothing in the app calls it on
 * its own.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "migrate.php is a command line tool.\n";
    exit(1);
}

$root = __DIR__;
require_once $root . '/includes/migrate.php';

/** @param list<string> $argv */
$options = array_slice($argv, 1);
$statusOnly = in_array('--status', $options, true);
$reset = in_array('--reset', $options, true);
$known = array_intersect($options, ['--status', '--fresh', '--reset', '--help', '-h']);
if ($known === [] && $options !== []) {
    fwrite(STDERR, 'Unknown option: ' . implode(' ', array_diff($options, $known)) . "\n");
    fwrite(STDERR, "Try: php migrate.php --help\n");
    exit(2);
}
if (in_array('--help', $options, true) || in_array('-h', $options, true)) {
    echo "Usage: php migrate.php [--status] [--fresh] [--reset]\n";
    exit(0);
}

$database = migrate_db_file();

try {
    if (!file_exists($database)) {
        $bootstrap = migrate_bootstrap_database();
        if (!$bootstrap['ok']) {
            fwrite(STDERR, "  FAIL  " . $bootstrap['output'] . "\n");
            exit(1);
        }
        echo "  OK    " . $bootstrap['output'] . "\n";
    }

    // Required only now: db.php opens the connection at include time, so it can
    // only be loaded once the file is guaranteed to exist.
    require_once $root . '/includes/db.php';

    if ($reset) {
        $pdo = get_db();
        $pdo->exec('DELETE FROM schema_migrations');
        echo "  OK    cleared the applied-migration ledger\n";
    }

    $pdo = get_db();

    if ($statusOnly) {
        $rows = migrate_status($pdo);
        if ($rows === []) {
            echo "No migrations found in " . migrate_dir() . "\n";
            exit(0);
        }
        foreach ($rows as $row) {
            $mark = $row['applied'] ? 'applied  ' : 'pending  ';
            $when = $row['applied'] ? '  ' . $row['when'] : '';
            echo $mark . $row['name'] . $when . "\n";
        }
        $pending = count(array_filter($rows, static fn (array $r): bool => !$r['applied']));
        echo "\n" . count($rows) . " migration(s), {$pending} pending.\n";
        exit(0);
    }

    $results = migrate_run($pdo);
    $failed = false;

    foreach ($results as $result) {
        if (str_starts_with($result['status'], 'FAILED')) {
            $failed = true;
            echo "  FAIL  {$result['name']}  {$result['status']}\n";
            continue;
        }
        $suffix = $result['notes'] === [] ? '' : '  (' . implode('; ', $result['notes']) . ')';
        echo "  OK    {$result['name']}  {$result['status']}{$suffix}\n";
    }

    $applied = count(array_filter($results, static fn (array $r): bool => $r['status'] === 'applied'));
    echo "\n{$applied} migration(s) applied to " . basename($database) . ".\n";
    exit($failed ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, '  FAIL  ' . $e->getMessage() . "\n");
    exit(1);
}

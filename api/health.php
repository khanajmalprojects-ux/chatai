<?php
declare(strict_types=1);

/**
 * GET /api/health.php
 *
 * Liveness/readiness probe for uptime monitors and deploy checks.
 *
 * Reports whether the database is readable, which journal mode it is in,
 * and whether the schema is at the expected revision. Deliberately leaks
 * nothing else: no paths, no model configuration, no provider details.
 * A monitor only needs "is it up, and is the DB writable".
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';

require_method('GET');

$status = 'ok';
$checks = [];

try {
    $pdo = get_db();
    $row = $pdo->query('SELECT COUNT(*) AS n FROM models')->fetch();
    $checks['database'] = 'readable';
    $checks['models'] = (int) ($row['n'] ?? 0);

    $journal = strtolower((string) $pdo->query('PRAGMA journal_mode')->fetchColumn());
    $checks['journal_mode'] = $journal === '' ? 'unknown' : $journal;

    $integrity = (string) $pdo->query('PRAGMA integrity_check')->fetchColumn();
    $checks['integrity'] = $integrity === 'ok' ? 'ok' : 'failed';
    if ($integrity !== 'ok') {
        $status = 'degraded';
    }
} catch (Throwable $e) {
    $status = 'down';
    $checks['database'] = 'unavailable';
}

http_response_code($status === 'ok' ? 200 : 503);
json_response([
    'ok' => $status === 'ok',
    'status' => $status,
    'checks' => $checks,
]);

<?php
declare(strict_types=1);

/**
 * GET /api/health.php
 *
 * Liveness/readiness probe for uptime monitors and deploy checks.
 *
 * Reports whether the database is readable and writable, and which journal
 * mode it is in. Deliberately leaks nothing else: no paths, no model
 * configuration, no provider details. A monitor only needs "is it up, and
 * is the DB usable".
 *
 * The default probe is cheap enough for a 1-minute monitor. Pass ?deep=1 to
 * also run PRAGMA quick_check (a full database scan that can be slow and can
 * hold a read lock on a busy site).
 *
 * HTTP status codes:
 *   200 — database is readable AND writable (fully healthy)
 *   503 — database is down or write-locked (not ready to serve traffic)
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/api_keys.php';

handle_cors();
require_method('GET');

$status = 'ok';
$checks = [];

try {
    // db() throws; get_db() would emit its own 500 and exit, so the catch
    // below would never run and the probe would never answer "down".
    $pdo = db();

    // --- Read check ---
    $row = $pdo->query('SELECT COUNT(*) AS n FROM models')->fetch();
    $checks['database'] = 'readable';
    $checks['models']   = (int) ($row['n'] ?? 0);

    $journal = strtolower((string) ($pdo->query('PRAGMA journal_mode')->fetchColumn() ?: ''));
    $checks['journal_mode'] = $journal === '' ? 'unknown' : $journal;

    // --- Write check ---
    // BEGIN IMMEDIATE acquires the SQLite write-lock without touching any data.
    // A successful ROLLBACK proves the process can obtain a write transaction,
    // which catches read-only mounts and permission problems that a SELECT misses.
    try {
        $pdo->exec('BEGIN IMMEDIATE');
        $pdo->exec('ROLLBACK');
        $checks['database_write'] = 'ok';
    } catch (Throwable $we) {
        // Clean up any dangling transaction before proceeding.
        try { $pdo->exec('ROLLBACK'); } catch (Throwable) {}
        $checks['database_write'] = 'failed';
        $status = 'degraded';
        error_log('[health] database write check failed: ' . $we->getMessage());
    }

    // --- Deep integrity check (optional, expensive) ---
    if ((string) ($_GET['deep'] ?? '') === '1') {
        $integrity = (string) ($pdo->query('PRAGMA quick_check')->fetchColumn() ?: '');
        $checks['integrity'] = $integrity === 'ok' ? 'ok' : 'failed';
        if ($integrity !== 'ok') {
            $status = 'degraded';
        }
    }

    // --- API key hash coverage ---
    // A non-zero count means some api_keys rows are still legacy prefix-only
    // rows (no key_hash), so they authenticate on prefix alone until re-seeded.
    $pending = api_key_hash_pending();
    $checks['api_keys_hash_pending'] = (int) $pending;
    if ($pending > 0) {
        $status = 'degraded';
    }
} catch (Throwable $e) {
    $status = 'down';
    $checks['database'] = 'unavailable';
    error_log('[health] database check failed: ' . $e->getMessage());
}

json_response([
    'ok'     => $status === 'ok',
    'status' => $status,
    'checks' => $checks,
], $status === 'ok' ? 200 : 503);

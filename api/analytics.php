<?php
declare(strict_types=1);

/**
 * POST /api/analytics.php — first-party analytics beacon.
 *
 * Consent-gated client-side (only fires after the visitor accepts the consent
 * dialog), so there is no IP, user-agent or cookie here — just an event kind
 * and the visited path. Nothing here can identify a person.
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';

require_method('POST');

if (!rate_limit('analytics_' . client_ip(), 120, 60)) {
    json_error('Rate limit exceeded. Please try again later.', 429);
}

$input = $_POST;
if ($input === []) {
    $input = request_json();
}
$allowedEvents = ['pageview'];
$event = strtolower(trim((string) ($input['event'] ?? '')));
if (!in_array($event, $allowedEvents, true)) {
    json_error('Unknown event', 400);
}

$path = trim((string) ($input['path'] ?? ''));
$referrer = trim((string) ($input['referrer'] ?? ''));

try {
    $stmt = db()->prepare(
        'INSERT INTO analytics_events (event, path, referrer) VALUES (:event, :path, :referrer)'
    );
    $stmt->execute([
        ':event' => $event,
        ':path' => $path === '' ? '/' : substr($path, 0, 200),
        ':referrer' => substr($referrer, 0, 200),
    ]);
} catch (Throwable $e) {
    // A beacon must never produce a 500: an unmigrated table or a busy DB is
    // not an error the page needs to see.
    error_log('[analytics] write failed: ' . $e->getMessage());
    json_response(['ok' => false, 'error' => 'Analytics unavailable.'], 503);
}

json_response(['ok' => true]);

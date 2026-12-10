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

$allowedEvents = ['pageview'];
$event = strtolower(trim((string) ($_POST['event'] ?? '')));
if (!in_array($event, $allowedEvents, true)) {
    json_error('Unknown event', 400);
}

$path = trim((string) ($_POST['path'] ?? ''));
$referrer = trim((string) ($_POST['referrer'] ?? ''));

$pdo = get_db();
$stmt = $pdo->prepare(
    'INSERT INTO analytics_events (event, path, referrer) VALUES (:event, :path, :referrer)'
);
$stmt->execute([
    ':event' => $event,
    ':path' => $path === '' ? '/' : substr($path, 0, 200),
    ':referrer' => substr($referrer, 0, 200),
]);

json_response(['ok' => true]);

<?php
declare(strict_types=1);

/**
 * Razorpay payment.captured webhook receiver.
 *
 * Razorpay signs the raw request body with HMAC-SHA256 using the webhook
 * secret configured on the dashboard and sends the hex digest in the
 * X-Razorpay-Signature header. The signature is verified against
 * RAZORPAY_WEBHOOK_SECRET before the JSON is even decoded, and a
 * supporter row is recorded idempotently: the raw payment id is stored
 * in provider_payment_id, so a redelivery of the same event finds the
 * existing row and returns 200 without double-counting.
 */

require_once __DIR__ . '/../includes/env.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/funding.php';

// Webhooks are POST-only; anything else gets 405 so clients stop probing.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    json_response(['ok' => false, 'error' => 'Method not allowed.'], 405);
}

// Reject oversized bodies before they can be slurped into memory for the HMAC.
$contentLength = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
if ($contentLength > 1048576) {
    json_response(['ok' => false, 'error' => 'Request body too large.'], 413);
}

// The signature is computed over the raw body, so the JSON has to stay
// untouched until the check passes. request_json() would have already
// consumed and re-encoded it.
$rawBody = (string) file_get_contents('php://input');

$secret = trim((string) (env('RAZORPAY_WEBHOOK_SECRET') ?? ''));
if ($secret === '') {
    json_response(['ok' => false, 'error' => 'Razorpay webhook secret not configured.'], 503);
}

$signature = strtolower((string) ($_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? ''));
$expected  = hash_hmac('sha256', $rawBody, $secret);
if ($signature === '' || !hash_equals($expected, $signature)) {
    json_response(['ok' => false, 'error' => 'Invalid webhook signature.'], 401);
}

$event = json_decode($rawBody, true);
if (!is_array($event)) {
    // Malformed or non-object JSON — not a known event type.
    json_response(['ok' => false, 'error' => 'Invalid or non-object JSON payload.'], 400);
}
if (($event['event'] ?? '') !== 'payment.captured') {
    // Known event types other than payment.captured (e.g. payment.created,
    // order.allocated) get a 200 so Razorpay does not retry them forever.
    json_response(['ok' => true, 'ignored' => true]);
}

$entity = (array) (($event['payload']['payment']['entity'] ?? []));
$paymentId  = trim((string) ($entity['id'] ?? ''));
$orderRef   = trim((string) ($entity['order_id'] ?? ''));
$email      = trim((string) ($entity['email'] ?? ''));
$name       = trim((string) ($entity['name'] ?? ''));
$amountPaise = (int) ($entity['amount'] ?? 0);
$currency   = trim((string) ($entity['currency'] ?? 'INR')) ?: 'INR';

if ($paymentId === '') {
    json_response(['ok' => false, 'error' => 'Payment entity is missing an id.'], 400);
}

// Idempotency: the unique index idx_supporters_source_payment
// (source, provider_payment_id WHERE provider_payment_id IS NOT NULL) is
// the authoritative guard. INSERT-then-check-pattern: if the constraint
// fires, no row is created and changes() === 0; re-SELECT confirms the
// existing row.
$pdo = db();
$stmt = $pdo->prepare(
    "INSERT OR IGNORE INTO supporters
        (display_name, email, amount_paise, currency, provider_payment_id, source, public_ok, consent_at, delete_token)
     VALUES (?, ?, ?, ?, ?, 'razorpay', 0, ?, ?)"
);
$stmt->execute([
    $name !== '' ? $name : $email,
    $email !== '' ? $email : null,
    $amountPaise,
    $currency,
    $paymentId,
    gmdate('Y-m-d\TH:i:s\Z'),
    null,
]);

$changes = (int) $stmt->rowCount();
if ($changes === 0) {
    // The unique constraint fired — the row already exists.
    $row = db_row(
        "SELECT id FROM supporters WHERE source = 'razorpay' AND provider_payment_id = ?",
        [$paymentId]
    );
    json_response([
        'ok'         => true,
        'duplicate'  => true,
        'payment_id' => $paymentId,
    ], 200);
}

// $changes === 1: new row created; read back its id.
$supporterId = (int) $pdo->lastInsertId();
json_response([
    'ok'           => true,
    'supporter_id' => $supporterId,
    'payment_id'   => $paymentId,
    'order_ref'    => $orderRef,
]);

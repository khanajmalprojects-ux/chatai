<?php
declare(strict_types=1);

/**
 * Razorpay payment.captured webhook receiver.
 *
 * Razorpay signs the raw request body with HMAC-SHA256 using the webhook
 * secret configured on the dashboard and sends the hex digest in the
 * X-Razorpay-Signature header. The signature is verified against
 * RAZORPAY_WEBHOOK_SECRET before the JSON is even decoded, and a
 * supporter row is recorded idempotently: the SHA-256 of the payment id
 * is the delete_token, so a redelivery of the same event finds the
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
if (!is_array($event) || ($event['event'] ?? '') !== 'payment.captured') {
    // Unknown event types get a 200 so Razorpay does not retry them forever.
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

// Idempotency: funding_record_supporter() hashes the delete_token (here the
// payment id) with SHA-256 before storing it, so the same check applies.
$deleteHash = hash('sha256', $paymentId);
$existing = db_row(
    "SELECT id FROM supporters WHERE source = 'razorpay' AND delete_token = ?",
    [$deleteHash]
);
if ($existing !== null) {
    json_response(['ok' => true, 'duplicate' => true, 'payment_id' => $paymentId]);
}

$supporterId = funding_record_supporter([
    'display_name' => $name !== '' ? $name : $email,
    'email'        => $email,
    'amount_paise' => $amountPaise,
    'currency'     => $currency,
    'source'       => 'razorpay',
    'public_ok'    => 0,
    'consent_at'   => gmdate('Y-m-d\TH:i:s\Z'),
    'delete_token' => $paymentId,
]);

json_response(['ok' => true, 'supporter_id' => $supporterId, 'payment_id' => $paymentId, 'order_ref' => $orderRef]);

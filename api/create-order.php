<?php
declare(strict_types=1);

/**
 * POST /api/create-order.php  { amount (paise), currency?, receipt? }
 *
 * Creates a Razorpay order for a donation. Returns the order_id the frontend
 * passes to the checkout modal. Only the KEY_ID is ever available to the
 * client; the KEY_SECRET stays server-side.
 */
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/helpers.php';

require_method('POST');

$key = env('RAZORPAY_KEY_ID');
$secret = env('RAZORPAY_KEY_SECRET');
if ($key === null || $key === '' || $secret === null || $secret === '') {
    json_error('Razorpay is not configured.', 503);
}

if (!rate_limit('razorpay_order_' . client_ip(), 20, 60)) {
    json_error('Rate limit exceeded. Please try again later.', 429);
}

$data = request_json();

$amount = $data['amount'] ?? null;
if (!is_int($amount) && !(is_string($amount) && preg_match('/^\d+$/', $amount))) {
    json_error('amount must be a positive integer in paise.', 400);
}
$amount = (int) $amount;
if ($amount < 100) {
    json_error('amount must be at least 100 paise (₹1).', 400);
}
if ($amount > 10000000000) {
    json_error('amount is too large.', 400);
}

$currency = strtoupper(trim((string) ($data['currency'] ?? 'INR')));
if (!preg_match('/^[A-Z]{3}$/', $currency)) {
    json_error('currency must be a 3-letter ISO code.', 400);
}
if ($currency !== 'INR') {
    json_error('Only INR is supported.', 400);
}

$receipt = clean_text((string) ($data['receipt'] ?? ''), 40);
if ($receipt === '') {
    $receipt = 'donate_' . gmdate('YmdHis') . '_' . bin2hex(random_bytes(3));
}

$payload = json_encode([
    'amount'   => $amount,
    'currency' => $currency,
    'receipt'  => $receipt,
], JSON_UNESCAPED_SLASHES);

$ch = curl_init('https://api.razorpay.com/v1/orders');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST            => true,
    CURLOPT_POSTFIELDS      => $payload,
    CURLOPT_HTTPHEADER      => ['Content-Type: application/json'],
    CURLOPT_USERPWD         => $key . ':' . $secret,
    CURLOPT_TIMEOUT         => 20,
]);
$response = curl_exec($ch);
$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$error = curl_error($ch);
curl_close($ch);

if ($error !== '') {
    json_error('Could not reach the payment provider.', 500);
}
if ($status < 200 || $status >= 300) {
    $decoded = json_decode((string) $response, true);
    $reason = (string) ($decoded['error']['description'] ?? 'Order creation failed.');
    json_error('Razorpay: ' . $reason, $status ?: 500);
}

$order = json_decode((string) $response, true);
if (!is_array($order) || empty($order['id']) || !isset($order['amount'])) {
    json_error('Unexpected response from the payment provider.', 502);
}

json_ok([
    'order_id' => (string) $order['id'],
    'amount'   => (int) $order['amount'],
    'currency' => (string) ($order['currency'] ?? $currency),
]);

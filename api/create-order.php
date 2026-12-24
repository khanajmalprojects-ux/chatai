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
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/monetize.php';

require_method('POST');
require_proxy();

$key = env('RAZORPAY_KEY_ID');
$secret = env('RAZORPAY_KEY_SECRET');
if ($key === null || $key === '' || $secret === null || $secret === '') {
    json_error('Razorpay is not configured.', 503);
}

if (!rate_limit('razorpay_order_' . client_ip(), 20, 60)) {
    json_error('Rate limit exceeded. Please try again later.', 429);
}

$data = request_json();

$purpose = strtolower(trim((string) ($data['purpose'] ?? 'donation')));
if (!in_array($purpose, ['donation', 'unlock', 'monthly'], true)) {
    json_error('Unknown order purpose.', 400);
}

if ($purpose === 'unlock') {
    // Fixed-price product: the server sets the amount so the client cannot
    // buy the Unlimited Pass for less than the configured price.
    $amount = monetize_pass_price_paise();
} elseif ($purpose === 'monthly') {
    // $1 thank-you donation: server-authoritative amount. Client cannot set it.
    $amount = monetize_monthly_price_paise();
} else {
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
    $prefix = match ($purpose) {
        'unlock'  => 'unlock_',
        'monthly' => 'monthly_',
        default   => 'donate_',
    };
    $receipt = $prefix . gmdate('YmdHis') . '_' . bin2hex(random_bytes(3));
}

$email = trim((string) ($data['email'] ?? ''));
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $email = '';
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

// Record the order locally so the webhook can classify the payment by
// order_id lookup (Razorpay's payment.captured payload has no order
// entity or receipt). Best-effort: a DB failure must not break order
// creation — the client still gets the order to complete checkout.
try {
    db_exec(
        'INSERT OR IGNORE INTO payment_orders (order_id, purpose, plan_type, amount_paise, receipt, email) VALUES (?, ?, ?, ?, ?, ?)',
        [
            (string) $order['id'],
            $purpose,
            $purpose === 'monthly' ? 'monthly' : 'lifetime',
            (int) $order['amount'],
            $receipt,
            $email !== '' ? $email : null,
        ]
    );
} catch (Throwable $e) {
    // Order creation already succeeded at Razorpay, so the client still gets
    // the order. But the webhook will skip this payment and verify-payment
    // will refuse the code, so the failure must not be silent.
    error_log('create-order: payment_orders insert failed: ' . $e->getMessage());
}

json_ok([
    'order_id'    => (string) $order['id'],
    'amount'      => (int) $order['amount'],
    'currency'    => (string) ($order['currency'] ?? $currency),
    'purpose'     => $purpose,
    'description' => match ($purpose) {
        'monthly' => 'Donation · thank you! 30 days of unlimited AI (non-refundable)',
        'unlock'  => 'Lifetime Unlimited Pass · unlimited chats forever',
        default   => 'Donation · thank you!',
    },
]);

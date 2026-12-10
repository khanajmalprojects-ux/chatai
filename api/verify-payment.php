<?php
declare(strict_types=1);

/**
 * POST /api/verify-payment.php
 *   { razorpay_order_id, razorpay_payment_id, razorpay_signature }
 *
 * Verifies the Razorpay signature (HMAC-SHA256 of order|payment with the
 * KEY_SECRET). Only returns ok:true when the signature matches — a fresh
 * client cannot mark a payment as verified.
 */
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/usage.php';
require_once __DIR__ . '/../includes/mail.php';

require_method('POST');

$secret = env('RAZORPAY_KEY_SECRET');
if ($secret === null || $secret === '') {
    json_error('Razorpay is not configured.', 503);
}

$data = request_json();

$orderId = trim((string) ($data['razorpay_order_id'] ?? ''));
$paymentId = trim((string) ($data['razorpay_payment_id'] ?? ''));
$signature = trim((string) ($data['razorpay_signature'] ?? ''));

if ($orderId === '' || $paymentId === '' || $signature === '') {
    json_error('Missing payment verification fields.', 400);
}

$expected = hash_hmac('sha256', $orderId . '|' . $paymentId, $secret);
if (!hash_equals($expected, $signature)) {
    json_error('Signature mismatch. Payment could not be verified.', 400);
}

// Issue the access code for this order (idempotent per order).
$email = trim((string) ($data['email'] ?? ''));
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    json_error('A valid email is required to receive your code.', 400);
}
$issued = access_code_for_payment($orderId, $email);
$code = $issued['code'];

// Email the code when an address was provided.
$emailed = false;
if ($email !== '') {
    $emailed = mail_send(
        $email,
        'Your chataiopensource unlimited access code',
        '<p>Thanks for supporting chataiopensource!</p>'
            . '<p>Your unlimited access code is:</p>'
            . '<p style="font-size:22px;font-weight:bold">' . htmlspecialchars($code) . '</p>'
            . '<p>Redeem it at <a href="' . htmlspecialchars((string) env('CHATAIOPS_SITE_URL', 'https://chataiopensource.com')) . '/support.php">chataiopensource.com/support</a> to unlock unlimited chats on your device.</p>'
    );
}

json_ok([
    'order_id'   => $orderId,
    'payment_id' => $paymentId,
    'code'       => $code,
    'emailed'    => $emailed,
    'message'    => $emailed
        ? 'Payment verified. Your unlimited access code is below and has been emailed to you.'
        : 'Payment verified. Your unlimited access code is below — save it somewhere safe.',
]);

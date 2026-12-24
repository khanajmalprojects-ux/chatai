<?php
declare(strict_types=1);

/**
 * POST /api/verify-payment.php
 *   { razorpay_order_id, razorpay_payment_id, razorpay_signature }
 *
 * Verifies the Razorpay signature (HMAC-SHA256 of order|payment with the
 * KEY_SECRET). Only returns ok:true when the signature matches — a fresh
 * client cannot mark a payment as verified. A monthly order activates a
 * 30-day unlimited pass; a lifetime order issues a lifetime access code.
 */
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/usage.php';
require_once __DIR__ . '/../includes/mail.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/env.php';

require_method('POST');
require_proxy();
if (!rate_limit('verify_payment_' . client_ip(), 20, 60)) {
    json_error('Rate limit exceeded. Please try again later.', 429);
}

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

// Revenue-integrity check: the signature proves the payment id belongs
// to the order but says nothing about the amount. The amount is
// client-supplied at order creation (floor ₹1), so a client could pay
// ₹1 and receive the ₹100-tier unlimited code. Fetch the payment from
// Razorpay and compare its amount to the stored order price.
$storedOrder = db_row(
    'SELECT order_id, amount_paise, purpose, email FROM payment_orders WHERE order_id = ? LIMIT 1',
    [$orderId]
);
if ($storedOrder === null) {
    json_error('Unknown order.', 400);
}

$keyId = trim((string) (env('RAZORPAY_KEY_ID') ?? ''));
if ($keyId === '') {
    json_error('Razorpay is not configured.', 503);
}

$ch = curl_init('https://api.razorpay.com/v1/payments/' . rawurlencode($paymentId));
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
    CURLOPT_USERPWD        => $keyId . ':' . $secret,
    CURLOPT_TIMEOUT        => 20,
]);
$paymentResponse = curl_exec($ch);
$paymentStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$paymentError = curl_error($ch);
curl_close($ch);

if ($paymentError !== '' || $paymentStatus < 200 || $paymentStatus >= 300) {
    json_error('Could not verify the payment with the provider.', 502);
}

$payment = json_decode((string) $paymentResponse, true);
if (!is_array($payment)) {
    json_error('Could not verify the payment with the provider.', 502);
}

if ((string) ($payment['status'] ?? '') !== 'captured') {
    json_error('Payment was not completed.', 400);
}

if (trim((string) ($payment['order_id'] ?? '')) !== $orderId) {
    json_error('Payment does not belong to this order.', 400);
}

if ((int) ($payment['amount'] ?? 0) !== (int) $storedOrder['amount_paise']) {
    json_error('Payment amount does not match the order.', 400);
}

// Issue the access code / 30-day access gift for this order (idempotent per order).
$email = trim((string) ($data['email'] ?? ''));
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    json_error('A valid email is required to receive your code.', 400);
}
$orderEmail = trim((string) ($storedOrder['email'] ?? ''));
if ($email === '' && $orderEmail !== '' && filter_var($orderEmail, FILTER_VALIDATE_EMAIL)) {
    $email = $orderEmail;
}
$purpose = (string) ($storedOrder['purpose'] ?? 'donation');

// --- $1 donation for unlimited AI (non-refundable, thanks to the developer) ---
if ($purpose === 'monthly') {
    require_once __DIR__ . '/../includes/auth.php';
    $authUser = auth_user();
    $userId   = $authUser !== null ? (int) $authUser['id'] : null;
    $clientIp = client_ip();

    $issued = monthly_pass_activate($orderId, $clientIp, $email, $userId);

    // Email the confirmation when we have an address.
    $emailed = false;
    if ($issued['created'] && $email !== '') {
        $expiryFormatted = gmdate('d M Y', strtotime($issued['expires_at']));
        $emailed = mail_send(
            $email,
            'Your chataiopensource unlimited AI access is active — thanks!',
            '<p>Thanks for supporting chataiopensource!</p>'
                . '<p>This is a non-refundable thank-you to the developer — not a service purchase.</p>'
                . '<p>Your unlimited AI access is <strong>active now</strong> and expires on <strong>'
                . htmlspecialchars($expiryFormatted) . '</strong>.</p>'
                . '<p>Your access code (redeem on another device):</p>'
                . '<p style="font-size:22px;font-weight:bold">' . htmlspecialchars($issued['code']) . '</p>'
                . '<p>Visit <a href="' . htmlspecialchars((string) env('CHATAIOPS_SITE_URL', 'https://chataiopensource.com')) . '/support.php">chataiopensource.com/support</a> to manage your access.</p>'
        );
    }

    $expiryDisplay = gmdate('d M Y', strtotime($issued['expires_at']));
    json_ok([
        'order_id'   => $orderId,
        'payment_id' => $paymentId,
        'purpose'    => 'monthly',
        'plan'       => 'monthly',
        'active'     => true,
        'expires_at' => $issued['expires_at'],
        'expires_display' => $expiryDisplay,
        'code'       => $issued['code'],
        'emailed'    => $emailed,
        'message'    => '🎉 Thanks for supporting the developer! Your unlimited AI access is active until ' . $expiryDisplay . '. Non-refundable thank-you.',
    ]);
}

// --- Lifetime Unlimited Pass or donation ------------------------------------
$issued = access_code_for_payment($orderId, $email);
$code = $issued['code'];
$product = $purpose === 'unlock' ? 'Unlimited Pass' : 'unlimited access';

// Email the code when an address was provided. A webhook that already created
// the code has also already emailed the stored address, so skip a duplicate.
$emailed = false;
if ($email !== '' && ($issued['created'] || $orderEmail === '')) {
    $emailed = mail_send(
        $email,
        'Your chataiopensource ' . $product . ' code',
        '<p>Thanks for supporting chataiopensource!</p>'
            . '<p>Your ' . htmlspecialchars($product) . ' code is:</p>'
            . '<p style="font-size:22px;font-weight:bold">' . htmlspecialchars($code) . '</p>'
            . '<p>Redeem it at <a href="' . htmlspecialchars((string) env('CHATAIOPS_SITE_URL', 'https://chataiopensource.com')) . '/support.php">chataiopensource.com/support</a> to unlock unlimited chats on your device.</p>'
    );
}

json_ok([
    'order_id'   => $orderId,
    'payment_id' => $paymentId,
    'purpose'    => $purpose,
    'code'       => $code,
    'emailed'    => $emailed,
    'message'    => $emailed
        ? 'Payment verified. Your ' . $product . ' code is below and has been emailed to you.'
        : 'Payment verified. Your ' . $product . ' code is below — save it somewhere safe.',
]);

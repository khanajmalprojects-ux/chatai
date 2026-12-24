<?php
declare(strict_types=1);

/**
 * Razorpay payment webhook receiver.
 *
 * Razorpay signs the raw request body with HMAC-SHA256 using the webhook
 * secret configured on the dashboard and sends the hex digest in the
 * X-Razorpay-Signature header. The signature is verified against
 * RAZORPAY_WEBHOOK_SECRET before the JSON is even decoded.
 *
 * Event handling:
 * - payment.captured: records a supporter row idempotently (raw payment id
 *   stored in provider_payment_id, so a redelivery finds the existing row
 *   and returns 200 without double-counting). Razorpay's payment.captured
 *   payload contains ONLY the payment entity — there is no order entity
 *   and the payment entity has no receipt field. Classification is done
 *   by looking up the payment's order_id in the local payment_orders
 *   table (populated by api/create-order.php). Orders with purpose='donation'
 *   produce a supporter row. Orders with purpose='unlock' (lifetime) or
 *   purpose='monthly' are fulfilled here too: the access code / 30-day pass
 *   is issued and emailed even if the buyer closed the browser before
 *   verify-payment ran. Unknown orders are skipped.
 * - refund.processed: adjusts the matching supporter row so it stops
 *   counting the refunded amount in funding_stats(). A full refund flips
 *   `refunded = 1`; a partial refund subtracts the refund amount from
 *   `amount_paise` and leaves `refunded = 0`. Idempotent via the
 *   payment_refunds table (UNIQUE refund_id). If no row matches, returns ignored.
 * - payment.failed: no-op — a failed payment never produced a captured row,
 *   so there is nothing to exclude. Returns ignored.
 * - all other events: returns ignored (200 so Razorpay does not retry).
 */

require_once __DIR__ . '/../includes/env.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/funding.php';
require_once __DIR__ . '/../includes/usage.php';
require_once __DIR__ . '/../includes/monetize.php';
require_once __DIR__ . '/../includes/mail.php';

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
$eventType = $event['event'] ?? '';

switch ($eventType) {
    case 'payment.captured':
        // fall through to the order-lookup-gated supporter recording below
        break;
    case 'refund.processed':
        // A refunded payment must stop counting the refunded amount in
        // funding stats. Razorpay fires this event for partial refunds too,
        // so compare the refund amount (payload.refund.entity.amount)
        // against the payment amount: a full refund flips refunded = 1, a
        // partial refund subtracts from amount_paise and leaves refunded = 0.
        // If nothing matches, there's nothing to do.
        //
        // Idempotency: the refund entity's id is recorded in payment_refunds
        // BEFORE the amount change is applied. The UNIQUE constraint on
        // refund_id means a redelivery of the same webhook fails the insert
        // and returns 200 without subtracting the amount a second time.
        $refundEntity = (array) (($event['payload']['payment']['entity'] ?? []));
        $refundPaymentId = trim((string) ($refundEntity['id'] ?? ''));
        $refundEntityArr = (array) (($event['payload']['refund']['entity'] ?? []));
        $refundId = trim((string) ($refundEntityArr['id'] ?? ''));
        $refundAmount = (int) ($refundEntityArr['amount'] ?? 0);
        $paymentAmount = (int) ($refundEntity['amount'] ?? 0);
        if ($refundPaymentId !== '') {
            $row = db_row(
                "SELECT id, amount_paise FROM supporters WHERE source = 'razorpay' AND provider_payment_id = ? LIMIT 1",
                [$refundPaymentId]
            );
            if ($row !== null) {
                // Record the refund id first. A duplicate insert means this
                // refund was already processed — return 200 without touching
                // the supporter amount again.
                $alreadyProcessed = false;
                if ($refundId !== '') {
                    try {
                        $refundStmt = db()->prepare(
                            'INSERT OR IGNORE INTO payment_refunds (refund_id, payment_id, amount_paise) VALUES (?, ?, ?)'
                        );
                        $refundStmt->execute([$refundId, $refundPaymentId, $refundAmount]);
                        $alreadyProcessed = (int) $refundStmt->rowCount() === 0;
                    } catch (Throwable) {
                        // The refunds table may not exist yet (unmigrated DB).
                        // Fall through and apply the refund once.
                        $alreadyProcessed = false;
                    }
                }
                if ($alreadyProcessed) {
                    json_response(['ok' => true, 'refunded' => true, 'duplicate' => true]);
                }
                $storedAmount = (int) $row['amount_paise'];
                $effect = funding_refund_effect($refundAmount, $paymentAmount, $storedAmount);
                if ($effect['full']) {
                    // Full refund (or a refund that covers everything left):
                    // exclude the row entirely and clamp the amount to 0.
                    db_exec(
                        'UPDATE supporters SET refunded = 1, amount_paise = 0 WHERE id = ?',
                        [(int) $row['id']]
                    );
                } else {
                    // Partial refund: subtract only the refunded amount.
                    db_exec(
                        'UPDATE supporters SET amount_paise = amount_paise - ? WHERE id = ?',
                        [$refundAmount, (int) $row['id']]
                    );
                }
                json_response(['ok' => true, 'refunded' => true]);
            }
        }
        json_response(['ok' => true, 'ignored' => true]);
    case 'payment.failed':
        // A failed payment never produced a captured row, so there is
        // nothing to exclude. No supporter row is created or modified.
        json_response(['ok' => true, 'ignored' => true]);
    default:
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

// Classification gate: Razorpay's payment.captured payload contains ONLY
// the payment entity — there is no order entity and the payment entity
// has no receipt field. The payment entity carries order_id, which joins
// to the local payment_orders table (populated by api/create-order.php).
// Only orders with purpose='donation' produce a supporter row; unknown
// orders and non-donation purposes are skipped.
$classification = funding_classify_payment($entity);
if ($classification['action'] !== 'record') {
    // Paid Unlimited Pass orders are fulfilled here too, so a customer who
    // closes the browser before verify-payment still receives a code.
    $maybeOrder = $classification['order'] ?? null;
    if (is_array($maybeOrder)) {
        $orderPurpose  = (string) ($maybeOrder['purpose'] ?? '');
        $unlockOrderId = trim((string) ($maybeOrder['order_id'] ?? ''));
        if (in_array($orderPurpose, ['unlock', 'monthly'], true) && $unlockOrderId !== '') {
            $unlockEmail = trim((string) ($maybeOrder['email'] ?? ''));
            if ($unlockEmail === '' && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $unlockEmail = $email;
            }

            if ($orderPurpose === 'monthly') {
                // $1 donation gift: create the 30-day access code. The client
                // IP is not available from a webhook, so the code stays unowned
                // until the buyer redeems it on /support.php or verify-payment
                // binds it to the paying browser.
                $issued = monthly_pass_activate($unlockOrderId, '0.0.0.0', $unlockEmail, null);
                $emailed = false;
                if ($issued['created'] && $unlockEmail !== '' && !empty($issued['expires_at'])) {
                    $expiryFormatted = gmdate('d M Y', strtotime((string) $issued['expires_at']));
                    $emailed = mail_send(
                        $unlockEmail,
                        'Thank you for your donation — 1 month of unlimited AI is active',
                        '<p>Thank you for donating to support the developer! Donations are non-refundable.</p>'
                            . '<p>As a thank-you, your unlimited AI is valid for 30 days and expires on <strong>' . htmlspecialchars($expiryFormatted) . '</strong>.</p>'
                            . '<p>Your code (redeem it to activate your device or account, and use it as your AI API key):</p>'
                            . '<p style="font-size:22px;font-weight:bold">' . htmlspecialchars($issued['code']) . '</p>'
                            . '<p>Visit <a href="' . htmlspecialchars((string) env('CHATAIOPS_SITE_URL', 'https://chataiopensource.com')) . '/support.php">chataiopensource.com/support</a> to manage your access.</p>'
                    );
                }
                json_response([
                    'ok'       => true,
                    'monthly'  => true,
                    'order_id' => $unlockOrderId,
                    'code'     => $issued['code'],
                    'emailed'  => $emailed,
                ]);
            }

            // Lifetime Unlimited Pass
            $issued = access_code_for_payment($unlockOrderId, $unlockEmail);
            $emailed = false;
            if ($issued['created'] && $unlockEmail !== '') {
                $emailed = mail_send(
                    $unlockEmail,
                    'Your chataiopensource Unlimited Pass code',
                    '<p>Thanks for buying the Unlimited Pass!</p>'
                        . '<p>Your code is:</p>'
                        . '<p style="font-size:22px;font-weight:bold">' . htmlspecialchars($issued['code']) . '</p>'
                        . '<p>Redeem it at <a href="' . htmlspecialchars((string) env('CHATAIOPS_SITE_URL', 'https://chataiopensource.com')) . '/support.php">chataiopensource.com/support</a> to unlock unlimited chats.</p>'
                );
            }
            json_response([
                'ok'       => true,
                'unlock'   => true,
                'order_id' => $unlockOrderId,
                'code'     => $issued['code'],
                'emailed'  => $emailed,
            ]);
        }
    }
    json_response(['ok' => true, 'ignored' => true]);
}
$order = $classification['order'];

// Fall back to the stored order email when the payment entity has none.
if ($email === '') {
    $email = trim((string) ($order['email'] ?? ''));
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

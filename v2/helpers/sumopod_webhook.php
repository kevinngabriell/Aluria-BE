<?php
// SumoPod payment webhook: the business rules, without HTTP.
//
// subscription/webhook.php verifies the Svix signature, parses the body and sends the response.
// This file does the rest, and returns the response instead of sending it (jsonResponse() exits),
// so the rules can be tested against a real DB (tests/security/SubscriptionWebhookTest.php).
//
// Behaviour is identical to the original handler. Only the output changed.

require_once __DIR__ . '/uuid.php';
require_once __DIR__ . '/audit_log.php';
require_once __DIR__ . '/sumopod.php';
require_once __DIR__ . '/subscription.php';

/**
 * Process one verified SumoPod event.
 *
 * @param string $event_id Svix message id (svix-id). Used for dedupe: Svix retries reuse it.
 * @param array  $event    Decoded JSON body: event_type, data.
 * @param string $now      Server time, Y-m-d H:i:s.
 * @return array{code: int, message: string}
 */
function processSumoPodWebhookEvent($conn, string $event_id, array $event, string $now): array {
    $event_type = $event['event_type'] ?? '';
    $data       = $event['data'] ?? [];
    $order_id   = isset($data['order_id']) ? mysqli_real_escape_string($conn, (string)$data['order_id']) : '';

    if ($event_type === 'payment.test') {
        return ['code' => 200, 'message' => 'Test event received'];
    }

    if (!in_array($event_type, ['payment.completed', 'payment.failed', 'payment.expired'], true) || $order_id === '') {
        return ['code' => 200, 'message' => 'Event ignored'];
    }

    $conn->begin_transaction();
    try {
        $event_id_escaped = mysqli_real_escape_string($conn, $event_id);
        $event_type_escaped = mysqli_real_escape_string($conn, $event_type);

        // Svix retries reuse svix-id, so a duplicate PK means this delivery was already handled.
        $dedupe = mysqli_query($conn, "INSERT IGNORE INTO " . APP_SCHEMA . ".payment_webhook_event
            (id, event_type, order_id, received_at) VALUES ('$event_id_escaped', '$event_type_escaped', '$order_id', '$now')");
        if (mysqli_affected_rows($conn) === 0) {
            $conn->rollback();
            return ['code' => 200, 'message' => 'Event already processed'];
        }

        $result = mysqli_query($conn, "SELECT * FROM " . APP_SCHEMA . ".subscription_payment
            WHERE order_id = '$order_id' LIMIT 1 FOR UPDATE");
        $payment = $result ? mysqli_fetch_assoc($result) : null;

        if (!$payment) {
            $conn->commit();
            return ['code' => 200, 'message' => 'Unknown order, ignored'];
        }

        if ($payment['status'] !== 'pending') {
            $conn->commit();
            return ['code' => 200, 'message' => 'Payment already ' . $payment['status']];
        }

        $payment_id = $payment['id'];

        if ($event_type === 'payment.failed' || $event_type === 'payment.expired') {
            $new_status = $event_type === 'payment.failed' ? 'failed' : 'expired';
            mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".subscription_payment SET status = '$new_status', updated_at = '$now' WHERE id = '$payment_id'");
            insertAuditLog($conn, $payment['company_id'], 'subscription', $payment_id, 'payment_' . $new_status, 'sumopod', "order_id=$order_id");
            $conn->commit();
            return ['code' => 200, 'message' => 'Payment marked ' . $new_status];
        }

        // Never activate on an amount we didn't ask for — an underpaid link must not buy a full period.
        if ((int)($data['amount'] ?? -1) !== (int)$payment['amount']) {
            error_log("SumoPod webhook amount mismatch for $order_id: expected {$payment['amount']}, got " . ($data['amount'] ?? 'null'));
            $conn->rollback();
            return ['code' => 409, 'message' => 'Amount mismatch'];
        }

        $paid_at_ts = !empty($data['paid_at']) ? strtotime($data['paid_at']) : false;
        $paid_at    = $paid_at_ts !== false ? date('Y-m-d H:i:s', $paid_at_ts) : $now;
        $fee_sql        = isset($data['fee']) ? (int)$data['fee'] : 'NULL';
        $net_amount_sql = isset($data['net_amount']) ? (int)$data['net_amount'] : 'NULL';

        $subscription_id = activateSubscriptionFromPayment($conn, $payment, $now);

        mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".subscription_payment SET
                status = 'completed', subscription_id = '$subscription_id', fee = $fee_sql, net_amount = $net_amount_sql,
                paid_at = '$paid_at', activated_at = '$now', updated_at = '$now'
            WHERE id = '$payment_id'");
        insertAuditLog($conn, $payment['company_id'], 'subscription', $payment_id, 'payment_completed', 'sumopod', "order_id=$order_id subscription_id=$subscription_id");

        $conn->commit();
        return ['code' => 200, 'message' => 'Payment completed and subscription activated'];
    } catch (Exception $e) {
        $conn->rollback();
        error_log('SumoPod webhook processing failed: ' . $e->getMessage());
        return ['code' => 500, 'message' => 'Webhook processing failed'];
    }
}

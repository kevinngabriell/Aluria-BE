<?php

// Staff confirmation of a subscription payment that is still 'pending'.
//   - Bank transfer (the normal path): the owner transfers to Movira's account and confirms over
//     WhatsApp. Staff check the transfer on the bank statement (mutasi rekening), then mark it
//     completed here, which activates the subscription.
//   - Legacy SumoPod payment whose webhook never arrived: confirm on SumoPod's dashboard first.
//
// CLI ONLY, run on the server by staff. This is deliberately NOT exposed over HTTP:
// a tenant must never be able to mark its own payment as completed (BE-CORE-02).
//
// Usage:
//   php v2/subscription/manual_reconcile.php --payment-id=<uuid> --resolution=completed|failed|expired --by=<staff name> [--note="..."]
//
// The --by value is recorded in audit_log as the actor, so it must identify the
// staff member who confirmed the outcome.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/audit_log.php';
require_once __DIR__ . '/../helpers/subscription.php';

function fail(string $message, int $exit_code = 1): void {
    fwrite(STDERR, $message . PHP_EOL);
    exit($exit_code);
}

$options = getopt('', ['payment-id:', 'resolution:', 'by:', 'note::']);
$payment_id = trim((string)($options['payment-id'] ?? ''));
$resolution = trim((string)($options['resolution'] ?? ''));
$by         = trim((string)($options['by'] ?? ''));
$note       = isset($options['note']) ? trim((string)$options['note']) : null;

if ($payment_id === '' || $resolution === '' || $by === '') {
    fail('Usage: php manual_reconcile.php --payment-id=<uuid> --resolution=completed|failed|expired --by=<staff name> [--note="..."]', 2);
}
if (!in_array($resolution, ['completed', 'failed', 'expired'], true)) {
    fail('resolution must be one of: completed, failed, expired', 2);
}

$conn = getConn();
$payment_id_sql = mysqli_real_escape_string($conn, $payment_id);
$actor_sql      = 'cli:' . $by;
$now            = date('Y-m-d H:i:s');

$conn->begin_transaction();
try {
    $result  = mysqli_query($conn, "SELECT * FROM " . APP_SCHEMA . ".subscription_payment
        WHERE id = '$payment_id_sql' LIMIT 1 FOR UPDATE");
    $payment = $result ? mysqli_fetch_assoc($result) : null;

    if (!$payment) {
        $conn->rollback();
        fail("Payment not found: $payment_id", 3);
    }
    if ($payment['status'] !== 'pending') {
        $conn->rollback();
        fail("Payment already {$payment['status']}, nothing to do", 3);
    }

    $company_id = $payment['company_id'];
    $order_id   = $payment['order_id'];

    if ($resolution === 'completed') {
        $subscription_id = activateSubscriptionFromPayment($conn, $payment, $now);
        mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".subscription_payment SET
                status = 'completed', subscription_id = '$subscription_id',
                paid_at = '$now', activated_at = '$now', updated_at = '$now'
            WHERE id = '$payment_id_sql'");
        insertAuditLog($conn, $company_id, 'subscription', $payment_id, 'payment_manually_completed', $actor_sql, "order_id=$order_id subscription_id=$subscription_id note=" . ($note ?? ''));
        $conn->commit();
        echo "Payment $payment_id marked completed; subscription $subscription_id activated" . PHP_EOL;
        exit(0);
    }

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".subscription_payment SET status = '$resolution', updated_at = '$now' WHERE id = '$payment_id_sql'");
    insertAuditLog($conn, $company_id, 'subscription', $payment_id, 'payment_manually_' . $resolution, $actor_sql, "order_id=$order_id note=" . ($note ?? ''));
    $conn->commit();
    echo "Payment $payment_id marked $resolution" . PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    $conn->rollback();
    fail('Reconcile failed: ' . $e->getMessage(), 1);
}

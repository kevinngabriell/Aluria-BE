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
//   php v2/subscription/manual_reconcile.php --list-pending
//   php v2/subscription/manual_reconcile.php --payment-id=<uuid> --resolution=completed|failed|expired --by=<staff name> [--note="..."] [--yes]
//
// R2-BE-41: before anything is written the script prints the company, amount and order id and asks
// for confirmation (type "ya"). --yes skips the prompt for scripted runs; without a TTY and without
// --yes the script refuses. After a payment is completed, the owner receives an email.
// R2-BE-37 / D5: a transfer past its 7-day window has status 'expired'. Staff may still complete it,
// and then --note is REQUIRED (the reason for accepting a late transfer).
//
// The --by value is recorded in audit_log as the actor, so it must identify the
// staff member who confirmed the outcome.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/audit_log.php';
require_once __DIR__ . '/../helpers/subscription.php';
require_once __DIR__ . '/../helpers/mailer.php';

function fail(string $message, int $exit_code = 1): void {
    fwrite(STDERR, $message . PHP_EOL);
    exit($exit_code);
}

$options = getopt('', ['payment-id:', 'resolution:', 'by:', 'note::', 'list-pending', 'yes']);
$payment_id = trim((string)($options['payment-id'] ?? ''));
$resolution = trim((string)($options['resolution'] ?? ''));
$by         = trim((string)($options['by'] ?? ''));
$note       = isset($options['note']) ? trim((string)$options['note']) : null;
$assume_yes = array_key_exists('yes', $options);

$conn = getConn();

// R2-BE-41: daftar pembayaran yang menunggu konfirmasi (pending dan expired), terbaru dulu.
if (array_key_exists('list-pending', $options)) {
    $result = mysqli_query($conn, "SELECT p.id, p.order_id, p.amount, p.status, p.created_at, p.expires_at, c.company_name
        FROM " . APP_SCHEMA . ".subscription_payment p
        LEFT JOIN " . CORE_SCHEMA . ".app_company c ON c.company_id = p.company_id AND c.app_id = '" . mysqli_real_escape_string($conn, APP_ID) . "'
        WHERE p.status IN ('pending', 'expired')
        ORDER BY p.created_at DESC LIMIT 200");
    $rows = $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
    if (!$rows) {
        echo "Tidak ada pembayaran yang menunggu konfirmasi." . PHP_EOL;
        exit(0);
    }
    foreach ($rows as $row) {
        echo sprintf("%s | %-9s | Rp %s | %s | dibuat %s | berlaku sampai %s | %s",
            $row['id'], $row['status'], number_format((int)$row['amount'], 0, ',', '.'),
            $row['order_id'], $row['created_at'], $row['expires_at'] ?? '-', $row['company_name'] ?? '(perusahaan tidak ditemukan)') . PHP_EOL;
    }
    exit(0);
}

if ($payment_id === '' || $resolution === '' || $by === '') {
    fail('Usage: php manual_reconcile.php --list-pending | --payment-id=<uuid> --resolution=completed|failed|expired --by=<staff name> [--note="..."] [--yes]', 2);
}
if (!in_array($resolution, ['completed', 'failed', 'expired'], true)) {
    fail('resolution must be one of: completed, failed, expired', 2);
}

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
    // R2-BE-37 / D5: 'expired' (transfer past 7 days) may only be completed, and only with a note.
    $confirmable = $payment['status'] === 'pending' || ($payment['status'] === 'expired' && $resolution === 'completed');
    if (!$confirmable) {
        $conn->rollback();
        fail("Payment is {$payment['status']}: resolution '$resolution' is not allowed", 3);
    }
    if ($payment['status'] === 'expired' && ($note === null || $note === '')) {
        $conn->rollback();
        fail('Payment is expired: --note is required (reason for accepting a late transfer)', 2);
    }

    $company_id = $payment['company_id'];
    $order_id   = $payment['order_id'];

    $company_result = mysqli_query($conn, "SELECT company_name FROM " . CORE_SCHEMA . ".app_company
        WHERE company_id = '" . mysqli_real_escape_string($conn, $company_id) . "' AND app_id = '" . mysqli_real_escape_string($conn, APP_ID) . "' LIMIT 1");
    $company      = $company_result ? mysqli_fetch_assoc($company_result) : null;
    $company_name = $company['company_name'] ?? '(tidak ditemukan)';

    // R2-BE-41: tampilkan rincian sebelum menulis apa pun.
    echo "Pembayaran : $payment_id" . PHP_EOL;
    echo "Status     : {$payment['status']}" . PHP_EOL;
    echo "Perusahaan : $company_name" . PHP_EOL;
    echo "Nominal    : Rp " . number_format((int)$payment['amount'], 0, ',', '.') . PHP_EOL;
    echo "Order      : $order_id" . PHP_EOL;
    echo "Hasil      : $resolution" . PHP_EOL;
    if (!$assume_yes) {
        if (!stream_isatty(STDIN)) {
            $conn->rollback();
            fail('Tidak ada TTY untuk konfirmasi. Jalankan lagi dengan --yes bila sudah yakin.', 2);
        }
        echo 'Ketik "ya" untuk melanjutkan: ';
        $answer = trim((string)fgets(STDIN));
        if (strcasecmp($answer, 'ya') !== 0) {
            $conn->rollback();
            fail('Dibatalkan.', 1);
        }
    }

    if ($resolution === 'completed') {
        $subscription_id = activateSubscriptionFromPayment($conn, $payment, $now);
        mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".subscription_payment SET
                status = 'completed', subscription_id = '$subscription_id',
                paid_at = '$now', activated_at = '$now', updated_at = '$now'
            WHERE id = '$payment_id_sql'");
        insertAuditLog($conn, $company_id, 'subscription', $payment_id, 'payment_manually_completed', $actor_sql, "order_id=$order_id subscription_id=$subscription_id status_before={$payment['status']} note=" . ($note ?? ''));
        $conn->commit();
        notifySubscriptionActivated($conn, $company_id, $company_name);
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

// R2-BE-41: email ke owner setelah langganan aktif. Gagal kirim tidak membatalkan aktivasi.
function notifySubscriptionActivated($conn, string $company_id, string $company_name): void {
    $company_sql = mysqli_real_escape_string($conn, $company_id);
    $app_sql     = mysqli_real_escape_string($conn, APP_ID);
    $result = mysqli_query($conn, "SELECT u.email FROM " . CORE_SCHEMA . ".app_user u
        JOIN " . CORE_SCHEMA . ".app_role r ON r.app_role_id = u.app_role_id
        WHERE u.company_id = '$company_sql' AND u.app_id = '$app_sql' AND r.role_name = 'Business Owner'
          AND u.account_status = 'verified' AND u.email IS NOT NULL AND u.email <> ''");
    if (!$result) return;
    while ($owner = mysqli_fetch_assoc($result)) {
        try {
            sendEmail($owner['email'], 'Langganan Aluria aktif',
                "Pembayaran langganan untuk perusahaan $company_name sudah kami konfirmasi dan langganan kini aktif.\n\n"
                . "Terima kasih.");
        } catch (Throwable $e) {
            error_log('manual_reconcile: gagal kirim email aktivasi: ' . $e->getMessage());
        }
    }
}

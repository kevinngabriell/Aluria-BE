<?php

// Reconciliation sweep for legacy SumoPod subscription payments stuck in 'pending'
// past STALE_PENDING_MINUTES — e.g. the buyer paid but the webhook never
// arrived or failed (SumoPod has no documented endpoint to query a single
// order's status, so this cannot auto-verify against the gateway; it only
// surfaces the order_id so a human can reconcile manually against the
// SumoPod dashboard). Bank-transfer payments have no payment_link_url and
// stay pending on purpose until staff confirm them, so they are never swept here. Dual-mode script, same pattern as
// v2/notification/digest.php: CLI (cron) runs unconditionally over every
// company; HTTP requires ?debug=1 gated by platform.digest.run.
//
// Crontab line (install per v2/docs/NOTIFICATION_CRON_WEBSOCKET_DEPLOY_GUIDE.md):
//   */5 * * * * php /home/ubuntu/apps/erpAPI-dev/v2/subscription/reconcile.php >> /var/log/subscription_reconcile.log 2>&1

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/audit_log.php';
require_once __DIR__ . '/../helpers/notification.php';
require_once __DIR__ . '/../helpers/permission.php';

const STALE_PENDING_MINUTES = 10;

function getStalePendingPayments($conn, $company_id) {
    $company_id_sql = mysqli_real_escape_string($conn, $company_id);

    $result = mysqli_query($conn, "SELECT id AS payment_id, order_id, amount, created_at
            FROM " . APP_SCHEMA . ".subscription_payment
            WHERE company_id = '$company_id_sql' AND status = 'pending'
                AND payment_link_url IS NOT NULL
                AND created_at < DATE_SUB(NOW(), INTERVAL " . STALE_PENDING_MINUTES . " MINUTE)");

    return $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
}

// One alert per payment per day — otherwise every 10-minute cron tick would
// re-notify for the same still-unresolved payment.
function alreadyAlertedToday($conn, $payment_id) {
    $payment_id_sql = mysqli_real_escape_string($conn, $payment_id);

    $result = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".audit_log
            WHERE reference_id = '$payment_id_sql' AND action = 'payment_stale_pending' AND action_at > DATE_SUB(NOW(), INTERVAL 1 DAY) LIMIT 1");

    return $result && mysqli_fetch_assoc($result) !== null;
}

function runReconcileForCompany($conn, $company) {
    $company_id = $company['company_id'];
    $payments   = getStalePendingPayments($conn, $company_id);
    if (empty($payments)) {
        return ['company_id' => $company_id, 'company_name' => $company['company_name'], 'stale_count' => 0];
    }

    $recipients  = resolveSubscriptionManageRecipients($conn, $company_id);
    $alerted_ids = [];

    foreach ($payments as $payment) {
        if (alreadyAlertedToday($conn, $payment['payment_id'])) continue;

        $age_minutes = (int)floor((time() - strtotime($payment['created_at'])) / 60);

        if (!empty($recipients)) {
            notify($conn, [
                'company_id'         => $company_id,
                'type'               => 'subscription_payment_stale',
                'source_module'      => 'subscription',
                'source_document_id' => $payment['payment_id'],
                'title'              => 'Pembayaran Subscription Belum Terkonfirmasi',
                'body'               => "Order *{$payment['order_id']}* (Rp " . number_format($payment['amount'], 0, ',', '.') . ") masih berstatus pending sejak {$age_minutes} menit lalu. Cek order ini di dashboard SumoPod untuk konfirmasi manual.",
                'created_by'         => 'system_reconcile_cron',
                'recipients'         => $recipients,
            ]);
        }

        insertAuditLog($conn, $company_id, 'subscription', $payment['payment_id'], 'payment_stale_pending', 'system_reconcile_cron', "order_id={$payment['order_id']} age_minutes=$age_minutes");
        $alerted_ids[] = $payment['order_id'];
    }

    return ['company_id' => $company_id, 'company_name' => $company['company_name'], 'stale_count' => count($payments), 'alerted_order_ids' => $alerted_ids];
}

// ── Entry point ──────────────────────────────────────────────────────────────

$isCli       = php_sapi_name() === 'cli';
$isDebugHttp = !$isCli && ($_GET['debug'] ?? '') === '1';

if ($isDebugHttp) {
    // BE-NTF-01: platform.digest.run tidak pernah diberikan ke role tenant, jadi jalur HTTP hanya untuk operator platform.
    $authUser     = requireAuth();
    $app_role_id  = $authUser['app_role_id'] ?? null;
    if (!$app_role_id || !userHasPermission(getConn(), $app_role_id, 'platform.digest.run')) {
        jsonResponse(403, 'Platform permission required to trigger reconcile via HTTP');
    }
    // Role is a global catalog, so the permission alone does not mean cross-tenant access.
    // HTTP mode is always scoped to the caller's own company.
    if (empty($authUser['company_id'])) {
        jsonResponse(403, 'Reconcile via HTTP requires a company-scoped user');
    }
}
if (!$isCli && !$isDebugHttp) {
    jsonResponse(403, 'This endpoint requires ?debug=1 or CLI invocation');
}

$conn = getConn();

// CLI (cron) sweeps every active company. HTTP ignores any company_id from the query
// string and is forced to the caller's own company, so a tenant never sees another tenant's data.
$company_id_filter = $isDebugHttp ? $authUser['company_id'] : null;
$where = "app_id = '" . mysqli_real_escape_string($conn, APP_ID) . "' AND status = 'active'";
if ($company_id_filter) {
    $where .= " AND company_id = '" . mysqli_real_escape_string($conn, $company_id_filter) . "'";
}

$companies_result = mysqli_query($conn, "SELECT company_id, company_name FROM " . CORE_SCHEMA . ".app_company WHERE $where");
$companies         = $companies_result ? mysqli_fetch_all($companies_result, MYSQLI_ASSOC) : [];

$results = [];
foreach ($companies as $company) {
    $results[] = runReconcileForCompany($conn, $company);
}

if ($isCli) {
    echo json_encode(['status_code' => 200, 'status_message' => 'Stale pending payment sweep processed', 'results' => $results], JSON_PRETTY_PRINT) . PHP_EOL;
} else {
    jsonResponse(200, 'Stale pending payment sweep processed. Check per-company results.', ['results' => $results]);
}

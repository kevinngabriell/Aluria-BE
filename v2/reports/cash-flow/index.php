<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/report_dates.php';
require_once __DIR__ . '/../../helpers/cash_book.php';

// BE-GAP-01: laporan arus kas metode langsung. Sumbernya sama dengan buku kas (buildCashBookUnion),
// jadi saldo akhir kas di sini sama dengan saldo buku kas.
//
// Pengelompokan yang tersedia di data sekarang:
//  - penerimaan / pembayaran pelunasan AR dan AP (finance_payment, source_id NULL), dibedakan dari arah tanda
//  - voucher kas/bank lainnya (finance_transaction), dibedakan dari arah tanda
// Aliran belum dipisah menjadi operasi, investasi, dan pendanaan, karena account_code belum punya
// klasifikasi arus kas. Keputusan ini sengaja: klasifikasi perlu ditentukan pemilik bisnis dulu.
// Permission memakai reports.cash_book.view.

const CASH_FLOW_CATEGORIES = [
    'receipt_customer' => 'Penerimaan dari pelanggan (pelunasan AR)',
    'payment_supplier' => 'Pembayaran ke pemasok (pelunasan AP)',
    'other_receipt'    => 'Penerimaan kas lainnya (voucher)',
    'other_payment'    => 'Pengeluaran kas lainnya (voucher)',
];

function buildCashFlowData($conn, string $company_id, $params): array {
    $date_from = isset($params['date_from']) && trim($params['date_from']) !== '' ? trim($params['date_from']) : date('Y-m-01');
    $date_to   = isset($params['date_to']) && trim($params['date_to']) !== '' ? trim($params['date_to']) : date('Y-m-d');
    foreach (['date_from' => $date_from, 'date_to' => $date_to] as $field => $value) {
        if (!isValidYmdDate($value)) {
            throw new InvalidArgumentException("$field harus berformat YYYY-MM-DD");
        }
    }
    if ($date_from > $date_to) {
        throw new InvalidArgumentException('date_from harus sebelum atau sama dengan date_to');
    }

    $union = buildCashBookUnion($company_id);

    $opening = dbOne($conn, "SELECT COALESCE(SUM(cb.signed_amount), 0) AS total
        FROM ($union) cb WHERE cb.transaction_date < ?", [$date_from]);

    $lines = dbAll($conn, "SELECT CASE
            WHEN cb.source_id IS NULL AND cb.signed_amount > 0 THEN 'receipt_customer'
            WHEN cb.source_id IS NULL THEN 'payment_supplier'
            WHEN cb.signed_amount > 0 THEN 'other_receipt'
            ELSE 'other_payment' END AS category,
            COALESCE(SUM(cb.signed_amount), 0) AS total
        FROM ($union) cb
        WHERE cb.transaction_date BETWEEN ? AND ?
        GROUP BY category", [$date_from, $date_to]);

    $by_key = array_fill_keys(array_keys(CASH_FLOW_CATEGORIES), '0.00');
    foreach ($lines as $row) {
        $by_key[$row['category']] = bcadd((string)$row['total'], '0', 2);
    }

    $items = [];
    $net   = '0.00';
    foreach (CASH_FLOW_CATEGORIES as $key => $label) {
        $items[] = ['key' => $key, 'label' => $label, 'amount' => $by_key[$key]];
        $net = bcadd($net, $by_key[$key], 2);
    }

    $opening_cash = bcadd((string)($opening['total'] ?? '0'), '0', 2);
    return [
        'date_from'     => $date_from,
        'date_to'       => $date_to,
        'opening_cash'  => $opening_cash,
        'items'         => $items,
        'net_change'    => $net,
        'closing_cash'  => bcadd($opening_cash, $net, 2),
    ];
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}
if ($method !== 'GET') {
    methodNotAllowed(['GET']);
    exit;
}

try {
    $conn       = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);

    if (!userHasPermission($conn, $app_role_id, 'reports.cash_book.view')) {
        jsonResponse(403, 'You do not have permission to view this report');
        return;
    }

    jsonResponse(200, 'Cash flow report found', buildCashFlowData($conn, $company_id, $_GET));
} catch (InvalidArgumentException $e) {
    jsonResponse(400, $e->getMessage());
} catch (Exception $e) {
    handleModuleException($e);
}

<?php

require_once __DIR__ . '/../helpers/purchase_spend.php'; // belanja: faktur dikurangi void dan retur, menurut tanggalnya

// BE-RPT-04: semua nilai belanja dalam IDR (kurs faktur) dan sebelum PPN.
function buildPurchaseSummary($conn, $company_id, $ytd_from, $ytd_to, $default_from, $default_to) {
    $total_purchase_ytd = purchaseSpendTotal($conn, $company_id, $ytd_from, $ytd_to);

    // Cycle time — POs whose first receipt landed in the window, mean
    // days between po_date and that first purchase_receive.
    $cycle_result = mysqli_query($conn, "SELECT AVG(cycle_days) AS avg_days FROM (
            SELECT DATEDIFF(MIN(pr.receiving_date), po.po_date) AS cycle_days, MIN(pr.receiving_date) AS first_receipt
            FROM " . APP_SCHEMA . ".purchase_order po
            JOIN " . APP_SCHEMA . ".purchase_receive pr ON pr.purchase_order_id = po.id AND pr.deleted_at IS NULL
            WHERE po.company_id = '$company_id' AND po.deleted_at IS NULL
            GROUP BY po.id, po.po_date
            HAVING first_receipt BETWEEN '$default_from' AND '$default_to'
        ) t");
    $avg_days             = mysqli_fetch_assoc($cycle_result)['avg_days'];
    $avg_cycle_time_days   = $avg_days !== null ? round((float)$avg_days, 1) : 0;

    $import_result = mysqli_query($conn, "SELECT
            COALESCE(SUM(CASE WHEN LOWER(pty.type_name) LIKE '%import%' THEN x.amount ELSE 0 END), 0) AS import_total,
            COALESCE(SUM(x.amount), 0) AS grand_total
        FROM " . purchaseSpendLinesSql($company_id, $default_from, $default_to) . " x
        LEFT JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = x.purchase_order_id
        LEFT JOIN " . APP_SCHEMA . ".purchase_type pty ON pty.id = po.type_id");
    $import_row           = mysqli_fetch_assoc($import_result);
    $import_total          = bcadd($import_row['import_total'], '0', 2);
    $grand_total            = bcadd($import_row['grand_total'], '0', 2);
    $import_share_percent  = bccomp($grand_total, '0', 2) > 0 ? round((float)bcdiv($import_total, $grand_total, 8) * 100, 2) : 0;

    return [
        'total_purchase_ytd'   => $total_purchase_ytd,
        'avg_cycle_time_days'  => $avg_cycle_time_days,
        'import_share_percent' => $import_share_percent,
    ];
}

function buildPurchaseMonthly($conn, $company_id, $monthly_from, $monthly_to) {
    $months = [];
    foreach (buildAnalyticsMonthBuckets($monthly_from, $monthly_to) as $ym) {
        $months[$ym] = ['month' => $ym, 'total_import' => '0.00', 'total_local' => '0.00'];
    }

    $result = mysqli_query($conn, "SELECT DATE_FORMAT(x.date, '%Y-%m') AS ym,
            SUM(CASE WHEN LOWER(pty.type_name) LIKE '%import%' THEN x.amount ELSE 0 END) AS total_import,
            SUM(CASE WHEN LOWER(pty.type_name) LIKE '%local%' THEN x.amount ELSE 0 END) AS total_local
        FROM " . purchaseSpendLinesSql($company_id, $monthly_from, $monthly_to) . " x
        LEFT JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = x.purchase_order_id
        LEFT JOIN " . APP_SCHEMA . ".purchase_type pty ON pty.id = po.type_id
        GROUP BY ym LIMIT 100");
    while ($row = mysqli_fetch_assoc($result)) {
        if (isset($months[$row['ym']])) {
            $months[$row['ym']]['total_import'] = bcadd($row['total_import'], '0', 2);
            $months[$row['ym']]['total_local']  = bcadd($row['total_local'], '0', 2);
        }
    }

    return array_values($months);
}

function buildPurchaseSupplierOrigin($conn, $company_id, $default_from, $default_to) {
    $result = mysqli_query($conn, "SELECT o.origin_name AS country,
            SUM(x.amount) AS total
        FROM " . purchaseSpendLinesSql($company_id, $default_from, $default_to) . " x
        LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = x.supplier_id
        LEFT JOIN " . APP_SCHEMA . ".origin o ON o.id = s.supplier_origin_id
        GROUP BY o.id, o.origin_name ORDER BY total DESC LIMIT 100");

    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
    foreach ($rows as &$row) $row['total'] = bcadd($row['total'], '0', 2);

    return $rows;
}

function buildPurchaseTopProducts($conn, $company_id, $default_from, $default_to) {
    $result = mysqli_query($conn, "SELECT MAX(x.product_name) AS product_name,
            SUM(x.amount) AS total_purchase
        FROM " . purchaseSpendLinesSql($company_id, $default_from, $default_to) . " x
        GROUP BY COALESCE(x.product_id, x.product_name) ORDER BY total_purchase DESC LIMIT 10");

    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
    foreach ($rows as &$row) $row['total_purchase'] = bcadd($row['total_purchase'], '0', 2);

    return $rows;
}

function buildPurchaseTopSuppliers($conn, $company_id, $default_from, $default_to) {
    $result = mysqli_query($conn, "SELECT s.supplier_name,
            SUM(x.amount) AS total
        FROM " . purchaseSpendLinesSql($company_id, $default_from, $default_to) . " x
        LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = x.supplier_id
        GROUP BY s.id, s.supplier_name ORDER BY total DESC LIMIT 10");

    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
    foreach ($rows as &$row) $row['total'] = bcadd($row['total'], '0', 2);

    return $rows;
}

function getPurchaseAnalytics($conn, $company_id, $params) {
    [$ytd_from, $ytd_to]         = resolveAnalyticsYtdRange($params);
    [$monthly_from, $monthly_to] = resolveAnalyticsMonthlyRange($params);
    [$default_from, $default_to] = resolveAnalyticsDefaultRange($params);

    $ytd_from     = mysqli_real_escape_string($conn, $ytd_from);
    $ytd_to       = mysqli_real_escape_string($conn, $ytd_to);
    $monthly_from = mysqli_real_escape_string($conn, $monthly_from);
    $monthly_to   = mysqli_real_escape_string($conn, $monthly_to);
    $default_from = mysqli_real_escape_string($conn, $default_from);
    $default_to   = mysqli_real_escape_string($conn, $default_to);

    // BE-94: mengembalikan data (bukan jsonResponse) supaya analytics/index.php bisa menyimpannya di cache.
    return [
        'summary'         => buildPurchaseSummary($conn, $company_id, $ytd_from, $ytd_to, $default_from, $default_to),
        'monthly'         => buildPurchaseMonthly($conn, $company_id, $monthly_from, $monthly_to),
        'supplier_origin' => buildPurchaseSupplierOrigin($conn, $company_id, $default_from, $default_to),
        'top_products'    => buildPurchaseTopProducts($conn, $company_id, $default_from, $default_to),
        'top_suppliers'   => buildPurchaseTopSuppliers($conn, $company_id, $default_from, $default_to),
    ];
}

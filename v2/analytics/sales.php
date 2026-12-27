<?php

require_once __DIR__ . '/../helpers/sales_revenue.php'; // omset: satu sumber dengan laporan omset

function buildSalesSummary($conn, $company_id, $ytd_from, $ytd_to) {
    // Omset bersih, sama dengan laporan omset. Rata-rata per order memakai order yang fakturnya masih berlaku.
    $total_sales_ytd = salesRevenueTotal($conn, $company_id, $ytd_from, $ytd_to);
    $result = mysqli_query($conn, "SELECT COUNT(DISTINCT si.sales_order_id) AS order_count
        FROM " . APP_SCHEMA . ".sales_invoice si
        WHERE si.company_id = '$company_id' AND si.deleted_at IS NULL AND " . salesInvoiceApprovedSql('si') . "
          AND si.invoice_date BETWEEN '$ytd_from' AND '$ytd_to'");
    $order_count       = (int)mysqli_fetch_assoc($result)['order_count'];
    $avg_order_value   = $order_count > 0 ? bcdiv($total_sales_ytd, (string)$order_count, 2) : '0.00';

    $target_year   = (int)date('Y', strtotime($ytd_to));
    $target_result = mysqli_query($conn, "SELECT target_value FROM " . APP_SCHEMA . ".sales_target
        WHERE company_id = '$company_id' AND target_year = $target_year AND deleted_at IS NULL LIMIT 1");
    $target_row    = $target_result ? mysqli_fetch_assoc($target_result) : null;
    $target_sales  = $target_row ? bcadd($target_row['target_value'], '0', 2) : '0.00';

    return [
        'total_sales_ytd' => $total_sales_ytd,
        'target_sales'    => $target_sales,
        'avg_order_value' => $avg_order_value,
    ];
}

function buildSalesMonthly($conn, $company_id, $monthly_from, $monthly_to) {
    $months = [];
    foreach (buildAnalyticsMonthBuckets($monthly_from, $monthly_to) as $ym) {
        $months[$ym] = ['month' => $ym, 'total_sales' => '0.00'];
    }

    foreach (salesRevenueByMonth($conn, $company_id, $monthly_from, $monthly_to) as $ym => $revenue) {
        if (isset($months[$ym])) $months[$ym]['total_sales'] = $revenue;
    }

    return array_values($months);
}

function buildSalesTopProducts($conn, $company_id, $default_from, $default_to) {
    $result = mysqli_query($conn, "SELECT MAX(x.product_name) AS product_name, SUM(x.revenue) AS total_sales
        FROM " . salesRevenueLinesSql($company_id, $default_from, $default_to) . " x
        GROUP BY x.product_id ORDER BY total_sales DESC LIMIT 10");

    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
    foreach ($rows as &$row) $row['total_sales'] = bcadd($row['total_sales'], '0', 2);

    return $rows;
}

function buildSalesFunnel($conn, $company_id, $default_from, $default_to) {
    $result = mysqli_query($conn, "SELECT
            COUNT(DISTINCT so.id) AS total_so,
            COUNT(DISTINCT ssp.sales_order_id) AS with_sppb,
            COUNT(DISTINCT sd.sales_order_id) AS with_delivery,
            COUNT(DISTINCT si.sales_order_id) AS with_invoice
        FROM " . APP_SCHEMA . ".sales_order so
        LEFT JOIN " . APP_SCHEMA . ".sales_sppb ssp ON ssp.sales_order_id = so.id AND ssp.deleted_at IS NULL
        LEFT JOIN " . APP_SCHEMA . ".sales_delivery sd ON sd.sales_order_id = so.id AND sd.deleted_at IS NULL
        LEFT JOIN " . APP_SCHEMA . ".sales_invoice si ON si.sales_order_id = so.id AND si.deleted_at IS NULL AND " . salesInvoiceApprovedSql('si') . "
        WHERE so.company_id = '$company_id' AND so.deleted_at IS NULL
          AND so.so_date BETWEEN '$default_from' AND '$default_to'");

    $row      = mysqli_fetch_assoc($result);
    $total_so = (int)$row['total_so'];

    $rate = fn($count) => $total_so > 0 ? round((int)$count / $total_so * 100, 2) : 0;

    return [
        'so'       => 100,
        'sppb'     => $rate($row['with_sppb']),
        'delivery' => $rate($row['with_delivery']),
        'invoice'  => $rate($row['with_invoice']),
    ];
}

function getSalesAnalytics($conn, $company_id, $params) {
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
        'summary'      => buildSalesSummary($conn, $company_id, $ytd_from, $ytd_to),
        'monthly'      => buildSalesMonthly($conn, $company_id, $monthly_from, $monthly_to),
        'top_products' => buildSalesTopProducts($conn, $company_id, $default_from, $default_to),
        'funnel'       => buildSalesFunnel($conn, $company_id, $default_from, $default_to),
    ];
}

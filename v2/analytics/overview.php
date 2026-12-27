<?php

require_once __DIR__ . '/../helpers/cash_balance_snapshot.php'; // R2-BE-94: saldo kas dari snapshot per bulan
require_once __DIR__ . '/../helpers/gross_profit.php'; // laba kotor, sama dengan laporan HPP
require_once __DIR__ . '/../helpers/report_summary.php'; // BE-07, BE-11: sumber omzet dan pembelian bersama
require_once __DIR__ . '/../helpers/ar_ap_as_of.php'; // saldo piutang/hutang per tanggal
function buildOverviewSummary($conn, $company_id, $ytd_from, $ytd_to) {
    // Omset bersih, sama dengan laporan omset (helpers/sales_revenue.php).
    $revenue_ytd = salesRevenueTotal($conn, $company_id, $ytd_from, $ytd_to);

    $gross_margin_percent = grossProfitTotals(grossProfitByMonth($conn, (string)$company_id, $ytd_from, $ytd_to))['margin_percent'];

    // Point-in-time balances — cash position and AR/AP are "as of now", not
    // scoped to the requested window, same convention as the dashboard's
    // cash_position/ar_ap_summary widgets and the ar-ap-report endpoint.
    // Semuanya per hari ini: kas dari buku kas semua rekening, AR/AP dari sumber laporan Piutang & Hutang.
    $today         = date('Y-m-d');
    $cash_position = cashBalanceTotal($conn, $company_id, $today);
    $ar_ap         = arApAsOfTotals($conn, $company_id, $today);

    return [
        'revenue_ytd'          => $revenue_ytd,
        'gross_margin_percent' => $gross_margin_percent,
        'cash_position'        => $cash_position,
        'total_ar'             => $ar_ap['ar'],
        'total_ap'             => $ar_ap['ap'],
    ];
}

function buildOverviewMonthly($conn, $company_id, $monthly_from, $monthly_to) {
    $months = [];
    foreach (buildAnalyticsMonthBuckets($monthly_from, $monthly_to) as $ym) {
        $months[$ym] = ['month' => $ym, 'revenue' => '0.00', 'purchase_spend' => '0.00'];
    }

    foreach (salesRevenueByMonth($conn, $company_id, $monthly_from, $monthly_to) as $ym => $revenue) {
        if (isset($months[$ym])) $months[$ym]['revenue'] = $revenue;
    }

    foreach (purchaseSpendByMonth($conn, $company_id, $monthly_from, $monthly_to) as $ym => $spend) {
        if (isset($months[$ym])) $months[$ym]['purchase_spend'] = $spend;
    }

    return array_values($months);
}

function getOverviewAnalytics($conn, $company_id, $params) {
    [$ytd_from, $ytd_to]         = resolveAnalyticsYtdRange($params);
    [$monthly_from, $monthly_to] = resolveAnalyticsMonthlyRange($params);

    $ytd_from     = mysqli_real_escape_string($conn, $ytd_from);
    $ytd_to       = mysqli_real_escape_string($conn, $ytd_to);
    $monthly_from = mysqli_real_escape_string($conn, $monthly_from);
    $monthly_to   = mysqli_real_escape_string($conn, $monthly_to);

    // BE-94: mengembalikan data (bukan jsonResponse) supaya analytics/index.php bisa menyimpannya di cache.
    return [
        'summary' => buildOverviewSummary($conn, $company_id, $ytd_from, $ytd_to),
        'monthly' => buildOverviewMonthly($conn, $company_id, $monthly_from, $monthly_to),
    ];
}

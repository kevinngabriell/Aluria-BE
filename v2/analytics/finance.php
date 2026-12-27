<?php

require_once __DIR__ . '/../helpers/ar_ap_as_of.php'; // saldo piutang/hutang per tanggal
require_once __DIR__ . '/../helpers/gross_profit.php'; // laba kotor, sama dengan laporan HPP
// Pendapatan, HPP, dan laba kotor memakai sumber yang sama dengan laporan HPP dan dashboard (helpers/gross_profit.php).
// R2-BE-126: net_profit tetap ada dengan nilai gross_profit sebagai alias lama (FE masih membacanya),
// jangan dipakai sebagai laba bersih.
function buildFinanceSummary($conn, $company_id, $ytd_from, $ytd_to) {
    $totals = grossProfitTotals(grossProfitByMonth($conn, (string)$company_id, $ytd_from, $ytd_to));
    return [
        'revenue'              => $totals['revenue'],
        'cogs'                 => $totals['cogs'],
        'gross_profit'         => $totals['gross_profit'],
        'gross_margin_percent' => $totals['margin_percent'],
    ];
}

function buildFinanceMonthly($conn, $company_id, $monthly_from, $monthly_to) {
    $by_month = grossProfitByMonth($conn, (string)$company_id, $monthly_from, $monthly_to);
    $months   = [];
    foreach (buildAnalyticsMonthBuckets($monthly_from, $monthly_to) as $ym) {
        $m = $by_month[$ym] ?? ['revenue' => '0.00', 'cogs' => '0.00', 'gross_profit' => '0.00'];
        $months[] = ['month' => $ym, 'revenue' => $m['revenue'], 'cogs' => $m['cogs'],
            'gross_profit' => $m['gross_profit'], 'net_profit' => $m['gross_profit']]; // alias lama
    }
    return $months;
}

// Saldo per hari ini, dijumlahkan per pihak dari sumber yang sama dengan laporan Piutang & Hutang.
function buildFinanceTopPartners($conn, $company_id, string $type) {
    return array_map(
        fn($row) => ['partner_name' => $row['partner_name'], 'outstanding' => $row['outstanding']],
        arApAsOfTopPartners($conn, $company_id, date('Y-m-d'), $type)
    );
}

function getFinanceAnalytics($conn, $company_id, $params) {
    [$ytd_from, $ytd_to]         = resolveAnalyticsYtdRange($params);
    [$monthly_from, $monthly_to] = resolveAnalyticsMonthlyRange($params);

    $ytd_from     = mysqli_real_escape_string($conn, $ytd_from);
    $ytd_to       = mysqli_real_escape_string($conn, $ytd_to);
    $monthly_from = mysqli_real_escape_string($conn, $monthly_from);
    $monthly_to   = mysqli_real_escape_string($conn, $monthly_to);

    // BE-94: mengembalikan data (bukan jsonResponse) supaya analytics/index.php bisa menyimpannya di cache.
    return [
        'summary'       => buildFinanceSummary($conn, $company_id, $ytd_from, $ytd_to),
        'monthly'       => buildFinanceMonthly($conn, $company_id, $monthly_from, $monthly_to),
        'top_debtors'   => buildFinanceTopPartners($conn, $company_id, 'ar'),
        'top_creditors' => buildFinanceTopPartners($conn, $company_id, 'ap'),
    ];
}

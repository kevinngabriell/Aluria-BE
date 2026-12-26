<?php

require_once __DIR__ . '/../helpers/finance_payment.php';
require_once __DIR__ . '/../helpers/fx_rate.php';
require_once __DIR__ . '/../helpers/finance_invoice_match.php'; // BE-08: pencocokan pembayaran ke faktur per pihak
require_once __DIR__ . '/../helpers/sales_profit_report.php'; // BE-RPT-10: tanggal dokumen, hanya APPROVED, rumus margin sama dengan HPP
// Revenue/cogs/gross_profit here follow the same landed-cost method as the
// existing cogs-report and the dashboard's profit_summary widget — there is
// no COGS-specific account_type in account_code (only revenue/expense), so
// the account_code-based /profit-loss total can't be decomposed into "cost
// of goods" vs opex. The monthly series therefore reports gross_profit (revenue - COGS).
// R2-BE-126: net_profit tetap ada dengan nilai yang sama sebagai alias lama (FE masih membacanya),
// jangan dipakai sebagai laba bersih.
function buildFinanceRevenueCogs($conn, $company_id, $date_from, $date_to) {
    $result = mysqli_query($conn, "SELECT
            COALESCE(SUM(spi.price * spi.quantity), 0) AS revenue,
            COALESCE(SUM(spi.landed_cost * spi.quantity), 0) AS cogs
        FROM " . salesProfitApprovedFromSql() . "
        WHERE sp.company_id = '$company_id' AND sp.deleted_at IS NULL
          AND " . SALES_PROFIT_DOC_DATE_SQL . " BETWEEN '$date_from' AND '$date_to'");

    $row = mysqli_fetch_assoc($result);
    return ['revenue' => bcadd($row['revenue'], '0', 2), 'cogs' => bcadd($row['cogs'], '0', 2)];
}

function buildFinanceSummary($conn, $company_id, $ytd_from, $ytd_to) {
    $totals               = buildFinanceRevenueCogs($conn, $company_id, $ytd_from, $ytd_to);
    $gross_profit          = bcsub($totals['revenue'], $totals['cogs'], 2);
    $gross_margin_percent = bccomp($totals['revenue'], '0', 2) > 0 ? round((float)bcdiv($gross_profit, $totals['revenue'], 8) * 100, 2) : 0;

    return [
        'revenue'              => $totals['revenue'],
        'cogs'                 => $totals['cogs'],
        'gross_profit'         => $gross_profit,
        'gross_margin_percent' => $gross_margin_percent,
    ];
}

function buildFinanceMonthly($conn, $company_id, $monthly_from, $monthly_to) {
    $months = [];
    foreach (buildAnalyticsMonthBuckets($monthly_from, $monthly_to) as $ym) {
        $months[$ym] = ['month' => $ym, 'revenue' => '0.00', 'cogs' => '0.00', 'gross_profit' => '0.00', 'net_profit' => '0.00'];
    }

    $result = mysqli_query($conn, "SELECT DATE_FORMAT(" . SALES_PROFIT_DOC_DATE_SQL . ", '%Y-%m') AS ym,
            SUM(spi.price * spi.quantity) AS revenue,
            SUM(spi.landed_cost * spi.quantity) AS cogs
        FROM " . salesProfitApprovedFromSql() . "
        WHERE sp.company_id = '$company_id' AND sp.deleted_at IS NULL
          AND " . SALES_PROFIT_DOC_DATE_SQL . " BETWEEN '$monthly_from' AND '$monthly_to'
        GROUP BY ym LIMIT 100");
    while ($row = mysqli_fetch_assoc($result)) {
        if (isset($months[$row['ym']])) {
            $revenue = bcadd($row['revenue'], '0', 2);
            $cogs    = bcadd($row['cogs'], '0', 2);
            $months[$row['ym']]['revenue']    = $revenue;
            $months[$row['ym']]['cogs']       = $cogs;
            $gross = bcsub($revenue, $cogs, 2);
            $months[$row['ym']]['gross_profit'] = $gross;
            $months[$row['ym']]['net_profit']   = $gross; // alias lama, lihat komentar di atas
        }
    }

    return array_values($months);
}

// Point-in-time outstanding balances aggregated by partner — ar-ap-report
// returns per-invoice rows, not a per-partner ranking, so this re-aggregates
// the same finance_payment base data ar-ap-report already uses.
function buildFinanceTopDebtors($conn, $company_id) {
    $result = mysqli_query($conn, "SELECT partner_name, SUM(outstanding) AS outstanding FROM (
            SELECT c.id AS partner_id, c.customer_name AS partner_name,
                   " . fxSqlArOutstandingIdrJoined() . " AS outstanding
            FROM " . APP_SCHEMA . ".finance_payment fp
            LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = fp.customer_id
            " . financeSalesInvoiceJoinSql($conn, $company_id) . "
            WHERE fp.company_id = '$company_id' AND fp.customer_id IS NOT NULL AND fp.deleted_at IS NULL
            GROUP BY fp.customer_id, fp.invoice_number, fp.company_id, c.id, c.customer_name
            HAVING outstanding > 0
        ) t
        GROUP BY partner_name ORDER BY outstanding DESC LIMIT 10");

    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
    foreach ($rows as &$row) $row['outstanding'] = bcadd($row['outstanding'], '0', 2);

    return $rows;
}

function buildFinanceTopCreditors($conn, $company_id) {
    $result = mysqli_query($conn, "SELECT partner_name, SUM(outstanding) AS outstanding FROM (
            SELECT s.id AS partner_id, s.supplier_name AS partner_name,
                   " . fxSqlApOutstandingIdrJoined() . " AS outstanding
            FROM " . APP_SCHEMA . ".finance_payment fp
            LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = fp.supplier_id
            " . financePurchaseInvoiceJoinSql($conn, $company_id) . "
            WHERE fp.company_id = '$company_id' AND fp.supplier_id IS NOT NULL AND fp.deleted_at IS NULL
            GROUP BY fp.supplier_id, fp.invoice_number, s.id, s.supplier_name
            HAVING outstanding > 0
        ) t
        GROUP BY partner_name ORDER BY outstanding DESC LIMIT 10");

    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
    foreach ($rows as &$row) $row['outstanding'] = bcadd($row['outstanding'], '0', 2);

    return $rows;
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
        'top_debtors'   => buildFinanceTopDebtors($conn, $company_id),
        'top_creditors' => buildFinanceTopCreditors($conn, $company_id),
    ];
}

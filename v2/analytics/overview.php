<?php

require_once __DIR__ . '/../helpers/finance_payment.php';
require_once __DIR__ . '/../helpers/fx_rate.php'; // v77: omset dalam IDR
require_once __DIR__ . '/../helpers/cash_book.php'; // BE-DSH-02: saldo kas
require_once __DIR__ . '/../helpers/cash_balance_snapshot.php'; // R2-BE-94: saldo kas dari snapshot per bulan
require_once __DIR__ . '/../helpers/sales_profit_report.php'; // BE-RPT-10: profit/margin bersama
require_once __DIR__ . '/../helpers/report_summary.php'; // BE-07, BE-11: sumber omzet dan pembelian bersama
require_once __DIR__ . '/../helpers/finance_invoice_match.php'; // BE-08: pencocokan pembayaran ke faktur
function buildOverviewSummary($conn, $company_id, $ytd_from, $ytd_to) {
    // BE-11: hanya faktur Approved (helpers/report_summary.php).
    $revenue_result = mysqli_query($conn, "SELECT COALESCE(SUM(" . SQL_SALES_LINE_IDR . "), 0) AS revenue "
        . approvedSalesInvoiceLinesSql($company_id, "AND si.invoice_date BETWEEN '$ytd_from' AND '$ytd_to'"));
    $revenue_ytd = bcadd(mysqli_fetch_assoc($revenue_result)['revenue'], '0', 2);

    $margin_result = mysqli_query($conn, "SELECT
            COALESCE(SUM(spi.price * spi.quantity), 0) AS revenue,
            COALESCE(SUM(spi.landed_cost * spi.quantity), 0) AS cogs
        FROM " . salesProfitApprovedFromSql() . "
        WHERE sp.company_id = '$company_id' AND sp.deleted_at IS NULL
          AND " . SALES_PROFIT_DOC_DATE_SQL . " BETWEEN '$ytd_from' AND '$ytd_to'");
    $margin_row            = mysqli_fetch_assoc($margin_result);
    $profit_revenue         = bcadd($margin_row['revenue'], '0', 2);
    $profit_cogs            = bcadd($margin_row['cogs'], '0', 2);
    $gross_margin_percent   = bccomp($profit_revenue, '0', 2) > 0 ? round((float)bcdiv(bcsub($profit_revenue, $profit_cogs, 2), $profit_revenue, 8) * 100, 2) : 0;

    // Point-in-time balances — cash position and AR/AP are "as of now", not
    // scoped to the requested window, same convention as the dashboard's
    // cash_position/ar_ap_summary widgets and the ar-ap-report endpoint.
    // BE-DSH-02: saldo kas memakai sumber buku kas (tanda masuk/keluar dan pelunasan ikut dihitung).
    // R2-BE-94: perusahaan yang sudah punya snapshot membaca jumlah dari cash_book_balance_monthly.
    $cash_result = mysqli_query($conn, cashBalanceIsBuilt($conn, $company_id)
        ? "SELECT COALESCE(SUM(m.amount), 0) AS total FROM " . APP_SCHEMA . ".cash_book_balance_monthly m
           JOIN " . APP_SCHEMA . ".bank_account ba ON ba.id = m.bank_account_id AND ba.deleted_at IS NULL
           WHERE m.company_id = '$company_id'"
        : "SELECT COALESCE(SUM(u.signed_amount), 0) AS total
        FROM (" . buildCashBookUnion($company_id) . ") u
        JOIN " . APP_SCHEMA . ".bank_account ba ON ba.id = u.bank_account_id AND ba.deleted_at IS NULL
        WHERE ba.company_id = '$company_id'");
    $cash_position = bcadd(mysqli_fetch_assoc($cash_result)['total'], '0', 2);

    // BE-08: pembayaran dicocokkan ke faktur per pihak, bukan hanya nomor faktur.
    $ar_result = mysqli_query($conn, "SELECT COALESCE(SUM(outstanding), 0) AS total FROM (
            SELECT " . fxSqlArOutstandingIdrJoined() . " AS outstanding
            FROM " . APP_SCHEMA . ".finance_payment fp
            " . financeSalesInvoiceJoinSql($conn, $company_id) . "
            WHERE fp.company_id = '$company_id' AND fp.customer_id IS NOT NULL AND fp.deleted_at IS NULL
            GROUP BY fp.customer_id, fp.invoice_number, fp.company_id
            HAVING outstanding > 0
        ) t");
    $total_ar = bcadd(mysqli_fetch_assoc($ar_result)['total'], '0', 2);

    $ap_result = mysqli_query($conn, "SELECT COALESCE(SUM(outstanding), 0) AS total FROM (
            SELECT " . fxSqlApOutstandingIdrJoined() . " AS outstanding
            FROM " . APP_SCHEMA . ".finance_payment fp
            " . financePurchaseInvoiceJoinSql($conn, $company_id) . "
            WHERE fp.company_id = '$company_id' AND fp.supplier_id IS NOT NULL AND fp.deleted_at IS NULL
            GROUP BY fp.supplier_id, fp.invoice_number, fp.company_id
            HAVING outstanding > 0
        ) t");
    $total_ap = bcadd(mysqli_fetch_assoc($ap_result)['total'], '0', 2);

    return [
        'revenue_ytd'          => $revenue_ytd,
        'gross_margin_percent' => $gross_margin_percent,
        'cash_position'        => $cash_position,
        'total_ar'             => $total_ar,
        'total_ap'             => $total_ap,
    ];
}

function buildOverviewMonthly($conn, $company_id, $monthly_from, $monthly_to) {
    $months = [];
    foreach (buildAnalyticsMonthBuckets($monthly_from, $monthly_to) as $ym) {
        $months[$ym] = ['month' => $ym, 'revenue' => '0.00', 'purchase_spend' => '0.00'];
    }

    $revenue_result = mysqli_query($conn, "SELECT DATE_FORMAT(si.invoice_date, '%Y-%m') AS ym,
            SUM(" . SQL_SALES_LINE_IDR . ") AS total "
        . approvedSalesInvoiceLinesSql($company_id, "AND si.invoice_date BETWEEN '$monthly_from' AND '$monthly_to'")
        . " GROUP BY ym LIMIT 100");
    while ($row = mysqli_fetch_assoc($revenue_result)) {
        if (isset($months[$row['ym']])) $months[$row['ym']]['revenue'] = bcadd($row['total'], '0', 2);
    }

    $purchase_result = mysqli_query($conn, "SELECT DATE_FORMAT(pi.invoice_date, '%Y-%m') AS ym,
            SUM(" . SQL_PURCHASE_LINE_IDR . ") AS total "
        . approvedPurchaseInvoiceLinesSql($company_id, "AND pi.invoice_date BETWEEN '$monthly_from' AND '$monthly_to'")
        . " GROUP BY ym LIMIT 100");
    while ($row = mysqli_fetch_assoc($purchase_result)) {
        if (isset($months[$row['ym']])) $months[$row['ym']]['purchase_spend'] = bcadd($row['total'], '0', 2);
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

<?php

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/cache.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/finance_payment.php';
require_once __DIR__ . '/../helpers/fx_rate.php';
require_once __DIR__ . '/../helpers/report_dates.php';       // isValidYmdDate (BE-HLP-02)
require_once __DIR__ . '/../helpers/cash_book.php';          // sumber saldo kas bersama (BE-DSH-02)
require_once __DIR__ . '/../helpers/cash_balance_snapshot.php'; // R2-BE-94: saldo kas dari snapshot per bulan
require_once __DIR__ . '/../helpers/sales_profit_report.php'; // definisi profit/margin bersama (BE-RPT-10)
require_once __DIR__ . '/../helpers/invoice_due_date.php';   // jatuh tempo invoice untuk aging (BE-RPT-09)
require_once __DIR__ . '/../helpers/document_common.php';    // lookup status PO lewat status_code (BE-NIT-06)
require_once __DIR__ . '/../helpers/report_summary.php';     // sumber ringkasan bersama (BE-07, BE-10, BE-11)
require_once __DIR__ . '/../helpers/finance_invoice_match.php'; // pencocokan pembayaran ke faktur (BE-08)

// BE-NIT-06: status PO dicari lewat status_code, bukan UUID hard-coded. UUID berbeda tiap environment,
// jadi dulu widget diam-diam menampilkan nol di environment yang seed-nya lain. Id-nya di-cache per request
// oleh getDocumentStatusId(). Kalau baris status dengan kode itu belum ada, request gagal keras dengan
// pesan jelas, bukan menghitung dengan kondisi yang salah.
function poStatusNotSql($conn, string $column, string $label): string {
    $status_id = getPurchaseStatusIdByName($conn, $label);
    if ($status_id === null) {
        throw new RuntimeException("Status PO '$label' (status_code) belum ada di purchase_status. "
            . 'Jalankan v2/scripts/apply_document_status_code.php dan cek WARNING-nya.');
    }
    return $column . " != '" . mysqli_real_escape_string($conn, $status_id) . "'";
}

// BE-NIT-10: app_role_id lewat prepared statement, sama dengan userHasPermission (MED-6).
function getPermittedDashboardKeys($conn, $app_role_id) {
    $permitted = [];
    $rows = dbAll($conn, "SELECT p.permission_key
        FROM " . CORE_SCHEMA . ".app_role_permission rp
        JOIN " . CORE_SCHEMA . ".app_permission p ON p.permission_id = rp.permission_id
        WHERE rp.app_role_id = ? AND p.permission_key LIKE 'dashboard.%'", [(string)$app_role_id]);
    foreach ($rows as $row) {
        $permitted[$row['permission_key']] = true;
    }
    return $permitted;
}

// BE-DSH-01: widget yang memakai hasil query sama (pending approvals untuk tiga widget, cash position
// untuk dua, dan seterusnya) dihitung sekali per request. Memo ini hanya hidup selama satu request.
function dashboardOnce(string $key, callable $build) {
    static $memo = [];
    if (!array_key_exists($key, $memo)) {
        $memo[$key] = $build();
    }
    return $memo[$key];
}

function agingBucket($days) {
    if ($days <= 0)  return 'current';
    if ($days <= 30) return '30';
    if ($days <= 60) return '60';
    if ($days <= 90) return '90';
    return '90+';
}

// ── Business Owner ──────────────────────────────────────────────────────────

function buildRevenueTrend($conn, $company_id) {
    $months = [];
    // BE-20: dihitung dari tanggal 1, supaya 31 Desember tidak melompat ke Desember dan melewati November.
    $first_of_month = date('Y-m-01');
    for ($i = 5; $i >= 0; $i--) {
        $ym = date('Y-m', strtotime("$first_of_month -$i months"));
        $months[$ym] = ['month' => $ym, 'revenue' => '0.00'];
    }

    $result = mysqli_query($conn, "SELECT DATE_FORMAT(si.invoice_date, '%Y-%m') AS ym,
            SUM(" . SQL_SALES_LINE_IDR . ") AS revenue "
        . approvedSalesInvoiceLinesSql($company_id, "AND si.invoice_date >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)")
        . " GROUP BY ym LIMIT 100");
    while ($row = mysqli_fetch_assoc($result)) {
        if (isset($months[$row['ym']])) {
            $months[$row['ym']]['revenue'] = bcadd($row['revenue'], '0', 2);
        }
    }

    return array_values($months);
}

function buildProfitSummary($conn, $company_id) {
    $result = mysqli_query($conn, "SELECT
            DATE_FORMAT(" . SALES_PROFIT_DOC_DATE_SQL . ", '%Y-%m') AS ym,
            SUM((spi.price - spi.landed_cost) * spi.quantity) AS profit,
            SUM(spi.price * spi.quantity) AS revenue
        FROM " . salesProfitApprovedFromSql() . "
        WHERE sp.company_id = '$company_id' AND sp.deleted_at IS NULL
          AND " . SALES_PROFIT_DOC_DATE_SQL . " >= DATE_SUB(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 1 MONTH)
        GROUP BY ym");

    $this_month = date('Y-m');
    // BE-20: "bulan lalu" dihitung dari tanggal 1. strtotime('-1 month') dari 31 Desember menghasilkan 1 Desember.
    $last_month = date('Y-m', strtotime('first day of -1 month'));
    $summary = [
        $this_month => ['profit' => '0.00', 'revenue' => '0.00'],
        $last_month => ['profit' => '0.00', 'revenue' => '0.00'],
    ];
    while ($row = mysqli_fetch_assoc($result)) {
        if (isset($summary[$row['ym']])) {
            $summary[$row['ym']] = ['profit' => bcadd($row['profit'], '0', 2), 'revenue' => bcadd($row['revenue'], '0', 2)];
        }
    }

    $margin = fn($s) => bccomp($s['revenue'], '0', 2) > 0 ? round((float)bcdiv($s['profit'], $s['revenue'], 8) * 100, 2) : 0;

    return [
        'this_month' => array_merge($summary[$this_month], ['margin_percent' => $margin($summary[$this_month])]),
        'last_month' => array_merge($summary[$last_month], ['margin_percent' => $margin($summary[$last_month])]),
    ];
}

function buildCashPosition($conn, $company_id) {
    return dashboardOnce("cash_position:$company_id", fn() => computeCashPosition($conn, $company_id));
}

function computeCashPosition($conn, $company_id) {
    // BE-DSH-02: saldo = jumlah signed_amount buku kas (masuk positif, keluar negatif, termasuk pelunasan).
    // FE-64: mata uang rekening ikut dikirim agar widget menampilkan saldo dalam mata uangnya.
    // R2-BE-94: perusahaan yang sudah punya snapshot membaca saldo dari cash_book_balance_monthly. Yang lain tetap union.
    $result = cashBalanceIsBuilt($conn, $company_id)
        ? mysqli_query($conn, cashBalanceAccountTotalsSql($company_id))
        : mysqli_query($conn, "SELECT ba.id, ba.bank_name, ba.bank_number, cur.currency_code,
            COALESCE(SUM(u.signed_amount), 0) AS balance
        FROM " . APP_SCHEMA . ".bank_account ba
        LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = ba.currency_id
        LEFT JOIN (" . buildCashBookUnion($company_id) . ") u ON u.bank_account_id = ba.id
        WHERE ba.company_id = '$company_id' AND ba.deleted_at IS NULL
        GROUP BY ba.id, ba.bank_name, ba.bank_number, cur.currency_code
        LIMIT 100");

    $accounts    = [];
    $total_cash  = '0.00';
    while ($row = mysqli_fetch_assoc($result)) {
        $balance      = bcadd($row['balance'], '0', 2);
        $total_cash  = bcadd($total_cash, $balance, 2);
        $accounts[]   = [
            'bank_account_id' => $row['id'],
            'bank_name'       => $row['bank_name'],
            'bank_number'     => $row['bank_number'],
            'currency_code'   => $row['currency_code'],
            'balance'         => $balance,
        ];
    }

    return ['total_cash' => $total_cash, 'accounts' => $accounts];
}

function buildArApSummary($conn, $company_id, $date_to = null) {
    $as_of_date_expr = $date_to ? "'" . mysqli_real_escape_string($conn, $date_to) . "'" : 'CURDATE()';
    $buckets = ['current' => '0.00', '30' => '0.00', '60' => '0.00', '90' => '0.00', '90+' => '0.00'];
    $ar = $buckets;
    $ap = $buckets;

    $result = mysqli_query($conn, "SELECT
            " . fxSqlArOutstandingIdrJoined() . " AS outstanding,
            DATEDIFF($as_of_date_expr, " . sqlArDueDate() . ") AS days_overdue
        FROM " . APP_SCHEMA . ".finance_payment fp
        LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = fp.customer_id
        " . financeSalesInvoiceJoinSql($conn, $company_id) . "
        WHERE fp.company_id = '$company_id' AND fp.customer_id IS NOT NULL AND fp.deleted_at IS NULL
        GROUP BY fp.customer_id, fp.invoice_number, fp.company_id, si.invoice_date, c.customer_top_days, si.due_date
        HAVING outstanding > 0");
    while ($row = mysqli_fetch_assoc($result)) {
        $ar[agingBucket((int)$row['days_overdue'])] = bcadd($ar[agingBucket((int)$row['days_overdue'])], $row['outstanding'], 2);
    }

    $result = mysqli_query($conn, "SELECT
            " . fxSqlApOutstandingIdrJoined() . " AS outstanding,
            DATEDIFF($as_of_date_expr, " . sqlApDueDate() . ") AS days_overdue
        FROM " . APP_SCHEMA . ".finance_payment fp
        LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = fp.supplier_id
        LEFT JOIN " . APP_SCHEMA . ".payment_term pt ON pt.id = s.supplier_term_id
        " . financePurchaseInvoiceJoinSql($conn, $company_id) . "
        WHERE fp.company_id = '$company_id' AND fp.supplier_id IS NOT NULL AND fp.deleted_at IS NULL
        GROUP BY fp.supplier_id, fp.invoice_number, pi.invoice_date, pt.days, pi.due_date
        HAVING outstanding > 0");
    while ($row = mysqli_fetch_assoc($result)) {
        $ap[agingBucket((int)$row['days_overdue'])] = bcadd($ap[agingBucket((int)$row['days_overdue'])], $row['outstanding'], 2);
    }

    return ['receivables' => $ar, 'payables' => $ap];
}

function buildPendingApprovals($conn, $company_id) {
    return dashboardOnce("pending_approvals:$company_id", fn() => computePendingApprovals($conn, $company_id));
}

function computePendingApprovals($conn, $company_id) {
    // BE-DSH-02: dokumen yang ditolak atau di-void tidak pernah terisi approved_by, jadi harus dikecualikan
    // dari "menunggu approval". Kalau tidak, SO yang ditolak terhitung pending selamanya.
    $po_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".purchase_order po
        LEFT JOIN " . APP_SCHEMA . ".purchase_status ps ON ps.id = po.status_id
        WHERE po.company_id = '$company_id' AND po.deleted_at IS NULL AND po.approved_by IS NULL
          AND COALESCE(ps.status_code, '') NOT IN ('REJECTED', 'VOIDED')");
    $so_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".sales_order so
        LEFT JOIN " . APP_SCHEMA . ".sales_status ss ON ss.id = so.status_id
        WHERE so.company_id = '$company_id' AND so.deleted_at IS NULL AND so.approved_by IS NULL
          AND COALESCE(ss.status_code, '') NOT IN ('REJECTED', 'VOIDED')");

    return [
        'purchase_orders' => (int)mysqli_fetch_assoc($po_result)['total'],
        'sales_orders'    => (int)mysqli_fetch_assoc($so_result)['total'],
    ];
}

function buildTopPartners($conn, $company_id) {
    return dashboardOnce("top_partners:$company_id", fn() => computeTopPartners($conn, $company_id));
}

function computeTopPartners($conn, $company_id) {
    // BE-11: hanya faktur Approved (draft, rejected, dan void tidak masuk omzet).
    $customers = mysqli_fetch_all(mysqli_query($conn, "SELECT c.id AS customer_id, c.customer_name,
            SUM(" . SQL_SALES_LINE_IDR . ") AS total
        FROM " . APP_SCHEMA . ".sales_invoice si
        JOIN " . APP_SCHEMA . ".sales_invoice_item sii ON sii.sales_invoice_id = si.id AND sii.deleted_at IS NULL
        JOIN " . APP_SCHEMA . ".customer c ON c.id = si.customer_id
        WHERE si.company_id = '$company_id' AND si.deleted_at IS NULL AND " . salesInvoiceApprovedSql('si') . "
          AND " . currentMonthRangeSql('si.invoice_date') . "
        GROUP BY c.id, c.customer_name ORDER BY total DESC LIMIT 5"), MYSQLI_ASSOC);

    $suppliers = mysqli_fetch_all(mysqli_query($conn, "SELECT s.id AS supplier_id, s.supplier_name,
            SUM(" . SQL_PURCHASE_LINE_IDR . ") AS total
        FROM " . APP_SCHEMA . ".purchase_invoice pi
        JOIN " . APP_SCHEMA . ".purchase_invoice_item pii ON pii.purchase_invoice_id = pi.id AND pii.deleted_at IS NULL
        JOIN " . APP_SCHEMA . ".supplier s ON s.id = pi.supplier_id
        WHERE pi.company_id = '$company_id' AND pi.deleted_at IS NULL AND " . purchaseInvoiceApprovedSql('pi') . "
          AND " . currentMonthRangeSql('pi.invoice_date') . "
        GROUP BY s.id, s.supplier_name ORDER BY total DESC LIMIT 5"), MYSQLI_ASSOC);

    foreach ($customers as &$row) $row['total'] = bcadd($row['total'], '0', 2);
    foreach ($suppliers as &$row) $row['total'] = bcadd($row['total'], '0', 2);

    return ['top_customers' => $customers, 'top_suppliers' => $suppliers];
}

// R2-BE-118: dibaca dari database, bukan dari token.
function buildSubscriptionStatus($conn, $company_id) {
    return ['days_remaining' => subscriptionDaysRemaining($conn, $company_id)];
}

function buildPendingUsers($conn, $company_id) {
    $result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . CORE_SCHEMA . ".app_user
        WHERE company_id = '$company_id' AND app_id = '" . APP_ID . "' AND account_status = 'pending'");
    return ['total_pending' => (int)mysqli_fetch_assoc($result)['total']];
}

// ── Manager ──────────────────────────────────────────────────────────────────

function buildExceptions($conn, $company_id) {
    $overdue_pos = mysqli_fetch_all(mysqli_query($conn, "SELECT po.id, po.po_display_number, po.eta_date
        FROM " . APP_SCHEMA . ".purchase_order po
        LEFT JOIN " . APP_SCHEMA . ".purchase_receive pr ON pr.purchase_order_id = po.id AND pr.deleted_at IS NULL
        WHERE po.company_id = '$company_id' AND po.deleted_at IS NULL AND po.approved_by IS NOT NULL
          AND po.eta_date IS NOT NULL AND po.eta_date < CURDATE() AND pr.id IS NULL
        LIMIT 100"), MYSQLI_ASSOC);

    $delayed_deliveries = mysqli_fetch_all(mysqli_query($conn, "SELECT sd.id, sd.do_display_number, sd.eta_date
        FROM " . APP_SCHEMA . ".sales_delivery sd
        WHERE sd.company_id = '$company_id' AND sd.deleted_at IS NULL
          AND sd.eta_date IS NOT NULL AND sd.eta_date < CURDATE()
        LIMIT 100"), MYSQLI_ASSOC);

    return [
        'overdue_purchase_orders'  => $overdue_pos,
        'delayed_sales_deliveries' => $delayed_deliveries,
    ];
}

function buildApprovalQueue($conn, $company_id) {
    return buildPendingApprovals($conn, $company_id);
}

function buildActivityLog($conn, $company_id) {
    $rows = mysqli_fetch_all(mysqli_query($conn, "SELECT module, reference_id, action, action_by, action_at
        FROM " . APP_SCHEMA . ".audit_log
        WHERE company_id = '$company_id'
        ORDER BY action_at DESC LIMIT 20"), MYSQLI_ASSOC);

    // action_by bisa berisi username atau user_id (usr_...). Diterjemahkan ke nama lengkap
    // lewat satu query terpisah, supaya baris audit tidak terduplikasi bila ada username yang sama.
    $keys = array_values(array_unique(array_filter(array_column($rows, 'action_by'))));
    $names = [];
    if ($keys) {
        $in = implode(',', array_map(fn($k) => "'" . mysqli_real_escape_string($conn, $k) . "'", $keys));
        $company_sql = mysqli_real_escape_string($conn, $company_id);
        $res = mysqli_query($conn, "SELECT user_id, username, first_name, last_name
            FROM " . CORE_SCHEMA . ".app_user
            WHERE company_id = '$company_sql' AND (user_id IN ($in) OR username IN ($in))");
        while ($u = mysqli_fetch_assoc($res)) {
            $full = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''));
            $label = $full !== '' ? $full : $u['username'];
            $names[$u['user_id']] = $label;
            $names[$u['username']] = $label;
        }
    }
    foreach ($rows as &$row) {
        $row['action_by_name'] = $names[$row['action_by']] ?? $row['action_by'];
    }
    unset($row);
    return $rows;
}

// ── Finance ──────────────────────────────────────────────────────────────────

function buildBukuKasSnapshot($conn, $company_id) {
    // BE-DSH-01: hari ini selalu berada di bulan berjalan, jadi satu scan bulan ini cukup untuk keduanya.
    // BE-10: arah kas (masuk positif, keluar negatif), kurs, dan pelunasan dari buku kas (helpers/cash_book.php).
    // Voucher draft tidak ikut karena buildCashBookUnion hanya membaca voucher posted.
    $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT
            COALESCE(SUM(CASE WHEN u.transaction_date = CURDATE() THEN u.signed_amount ELSE 0 END), 0) AS today_total,
            COALESCE(SUM(u.signed_amount), 0) AS mtd_total
        FROM (" . buildCashBookUnion($company_id, date('Y-m-01'), date('Y-m-t')) . ") u
        WHERE " . currentMonthRangeSql('u.transaction_date')));

    return [
        'today_net' => bcadd($row['today_total'], '0', 2),
        'mtd_net'   => bcadd($row['mtd_total'], '0', 2),
    ];
}

function buildBankBalances($conn, $company_id) {
    return buildCashPosition($conn, $company_id)['accounts'];
}

function buildFinanceEntriesToday($conn, $company_id) {
    $result = mysqli_query($conn, "SELECT id, voucher_number, bank_account_id, amount, payee, created_by, created_at
        FROM " . APP_SCHEMA . ".finance_transaction
        WHERE company_id = '$company_id' AND deleted_at IS NULL AND transaction_date = CURDATE()
        ORDER BY created_at DESC LIMIT 100");
    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
    foreach ($rows as &$row) $row['amount'] = bcadd($row['amount'], '0', 2);

    return ['total_entries' => count($rows), 'data' => $rows];
}

// ── Accounting ───────────────────────────────────────────────────────────────

// BE-DSH-01: P&L dan neraca dulu dua scan finance_transaction_detail yang sama. Sekarang satu agregasi
// per tipe akun dengan dua kolom: total bulan berjalan (P&L) dan total sepanjang waktu (neraca).
function buildAccountTypeTotals($conn, $company_id) {
    return dashboardOnce("account_types:$company_id", function () use ($conn, $company_id) {
        // BE-07: satu sumber dengan laporan (postedLedgerSubquery). Voucher sudah berjurnal sendiri (v77),
        // jadi tidak dijumlahkan lagi dari finance_transaction.
        $result = mysqli_query($conn, ledgerAccountTypeTotalsSql($company_id));

        $totals = [];
        while ($row = mysqli_fetch_assoc($result)) {
            $totals[$row['account_type']] = ['all' => $row['total_all'], 'month' => $row['total_month'], 'ytd' => $row['total_ytd']];
        }
        return $totals;
    });
}

function buildPnlSnapshot($conn, $company_id) {
    $raw    = buildAccountTypeTotals($conn, $company_id);
    $totals = ['revenue' => '0.00', 'expense' => '0.00'];
    foreach (['revenue', 'expense'] as $type) {
        if (isset($raw[$type])) $totals[$type] = bcadd($raw[$type]['month'], '0', 2);
    }

    return [
        'revenue' => $totals['revenue'],
        'expense' => $totals['expense'],
        'profit'  => bcsub($totals['revenue'], $totals['expense'], 2),
    ];
}

// D8: ekuitas di neraca dipisah menjadi "Laba Ditahan" (laba sebelum 1 Januari tahun berjalan) dan
// "Laba Tahun Berjalan" (laba sejak 1 Januari). equity = ekuitas akun + kedua laba itu, sehingga
// aset = liabilitas + ekuitas tetap berlaku.
// Rumus laba mengikuti BE-C1 (balance sheet): pendapatan - beban, dengan pendapatan dan beban
// dari jurnal posted yang sama.
function buildNeracaSnapshot($conn, $company_id) {
    $raw = buildAccountTypeTotals($conn, $company_id);
    $amt = function (string $type, string $key) use ($raw): string {
        return isset($raw[$type]) ? bcadd((string)$raw[$type][$key], '0', 2) : '0.00';
    };

    $asset       = $amt('asset', 'all');
    $liability   = $amt('liability', 'all');
    $equity_acc  = $amt('equity', 'all');
    $earnings_all = bcsub($amt('revenue', 'all'), $amt('expense', 'all'), 2);
    $earnings_ytd = bcsub($amt('revenue', 'ytd'), $amt('expense', 'ytd'), 2);
    $retained     = bcsub($earnings_all, $earnings_ytd, 2);

    return [
        'asset'                  => $asset,
        'liability'              => $liability,
        'equity'                 => bcadd(bcadd($equity_acc, $retained, 2), $earnings_ytd, 2),
        'equity_accounts'        => $equity_acc,
        'retained_earnings'      => $retained,
        'current_year_earnings'  => $earnings_ytd,
    ];
}

function buildBukuBesarSummary($conn, $company_id) {
    // BE-07: saldo dari postedLedgerSubquery, sama dengan buku besar dan ringkasan akun.
    $result = mysqli_query($conn, "SELECT ac.id AS account_code_id, ac.account_code, ac.account_code_name,
            COALESCE(SUM(l.amount), 0) AS total
        FROM " . APP_SCHEMA . ".account_code ac
        LEFT JOIN (" . postedLedgerSubquery($company_id) . ") l ON l.account_code_id = ac.id
        WHERE ac.company_id = '$company_id' AND ac.deleted_at IS NULL
        GROUP BY ac.id, ac.account_code, ac.account_code_name
        ORDER BY ac.account_code ASC
        LIMIT 100");

    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
    foreach ($rows as &$row) $row['total'] = bcadd($row['total'], '0', 2);

    return $rows;
}

function buildArAging($conn, $company_id, $date_to = null) {
    $as_of_date_expr = $date_to ? "'" . mysqli_real_escape_string($conn, $date_to) . "'" : 'CURDATE()';
    $result = mysqli_query($conn, "SELECT
            fp.invoice_number, c.customer_name, c.id AS customer_id, si.invoice_date,
            " . fxSqlArOutstandingIdrJoined() . " AS outstanding,
            DATEDIFF($as_of_date_expr, " . sqlArDueDate() . ") AS days_overdue
        FROM " . APP_SCHEMA . ".finance_payment fp
        LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = fp.customer_id
        " . financeSalesInvoiceJoinSql($conn, $company_id) . "
        WHERE fp.company_id = '$company_id' AND fp.customer_id IS NOT NULL AND fp.deleted_at IS NULL
        GROUP BY fp.customer_id, fp.invoice_number, fp.company_id, c.customer_name, c.id, si.invoice_date, c.customer_top_days, si.due_date
        HAVING outstanding > 0
        ORDER BY days_overdue DESC");

    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
    foreach ($rows as &$row) {
        $row['outstanding']  = bcadd($row['outstanding'], '0', 2);
        $row['days_overdue'] = (int)$row['days_overdue'];
        $row['bucket']       = agingBucket($row['days_overdue']);
    }

    return $rows;
}

function buildApAging($conn, $company_id, $date_to = null) {
    $as_of_date_expr = $date_to ? "'" . mysqli_real_escape_string($conn, $date_to) . "'" : 'CURDATE()';
    $result = mysqli_query($conn, "SELECT
            fp.invoice_number, s.supplier_name, s.id AS supplier_id, pi.invoice_date,
            " . fxSqlApOutstandingIdrJoined() . " AS outstanding,
            DATEDIFF($as_of_date_expr, " . sqlApDueDate() . ") AS days_overdue
        FROM " . APP_SCHEMA . ".finance_payment fp
        LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = fp.supplier_id
        LEFT JOIN " . APP_SCHEMA . ".payment_term pt ON pt.id = s.supplier_term_id
        " . financePurchaseInvoiceJoinSql($conn, $company_id) . "
        WHERE fp.company_id = '$company_id' AND fp.supplier_id IS NOT NULL AND fp.deleted_at IS NULL
        GROUP BY fp.supplier_id, fp.invoice_number, s.supplier_name, s.id, pi.invoice_date, pt.days, pi.due_date
        HAVING outstanding > 0
        ORDER BY days_overdue DESC");

    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
    foreach ($rows as &$row) {
        $row['outstanding']  = bcadd($row['outstanding'], '0', 2);
        $row['days_overdue'] = (int)$row['days_overdue'];
        $row['bucket']       = agingBucket($row['days_overdue']);
    }

    return $rows;
}

function buildTaxDue($conn, $company_id) {
    $sales_pending = mysqli_fetch_all(mysqli_query($conn, "SELECT si.id, si.invoice_display_number, si.invoice_date, si.customer_id
        FROM " . APP_SCHEMA . ".sales_invoice si
        WHERE si.company_id = '$company_id' AND si.deleted_at IS NULL AND si.tax_invoice_number IS NULL AND " . salesInvoiceApprovedSql('si') . "
        ORDER BY invoice_date ASC LIMIT 100"), MYSQLI_ASSOC);

    $purchase_pending = mysqli_fetch_all(mysqli_query($conn, "SELECT pi.id, pi.invoice_display_number, pi.invoice_date, pi.supplier_id
        FROM " . APP_SCHEMA . ".purchase_invoice pi
        WHERE pi.company_id = '$company_id' AND pi.deleted_at IS NULL AND pi.tax_invoice_number IS NULL AND " . purchaseInvoiceApprovedSql('pi') . "
        ORDER BY invoice_date ASC LIMIT 100"), MYSQLI_ASSOC);

    return [
        'sales_invoices_pending_faktur'    => $sales_pending,
        'purchase_invoices_pending_faktur' => $purchase_pending,
    ];
}

// ── Admin Purchase ───────────────────────────────────────────────────────────

function buildOpenPos($conn, $company_id) {
    // BE-RPT-04: PO tidak punya kurs (hanya currency_id), jadi total ditampilkan dalam mata uangnya
    // sendiri dan tidak dijumlahkan lintas PO.
    // R2-BE-126: kode ISO diambil dari currency_code bila berbentuk tiga huruf (mis. USD), selain itu
    // dari currency_name (mis. IDR, yang di data lama disimpan sebagai id internal '604' di currency_code).
    $result = mysqli_query($conn, "SELECT po.id, po.po_display_number, po.po_date, s.supplier_name,
            CASE WHEN cur.currency_code REGEXP '^[A-Za-z]{3}$' THEN cur.currency_code ELSE cur.currency_name END AS currency_code,
            SUM(poi.quantity * poi.unit_price) AS total
        FROM " . APP_SCHEMA . ".purchase_order po
        LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = po.supplier_id
        LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = po.currency_id
        JOIN " . APP_SCHEMA . ".purchase_order_item poi ON poi.purchase_order_id = po.id AND poi.deleted_at IS NULL
        WHERE po.company_id = '$company_id' AND po.deleted_at IS NULL
          AND po.approved_by IS NOT NULL AND " . poStatusNotSql($conn, 'po.status_id', 'Invoiced') . "
        GROUP BY po.id, po.po_display_number, po.po_date, s.supplier_name, cur.currency_code, cur.currency_name
        ORDER BY total DESC LIMIT 5");

    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
    foreach ($rows as &$row) $row['total'] = bcadd($row['total'], '0', 2);

    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".purchase_order
        WHERE company_id = '$company_id' AND deleted_at IS NULL
          AND approved_by IS NOT NULL AND " . poStatusNotSql($conn, 'status_id', 'Invoiced') . "");

    return ['total_open' => (int)mysqli_fetch_assoc($count_result)['total'], 'top_by_value' => $rows];
}

function buildPoPendingApproval($conn, $company_id) {
    return ['total_pending' => buildPendingApprovals($conn, $company_id)['purchase_orders']];
}

function buildIncomingEta($conn, $company_id) {
    $result = mysqli_query($conn, "SELECT id, po_display_number, eta_date, vessel_name, container_number, bl_number
        FROM " . APP_SCHEMA . ".purchase_order
        WHERE company_id = '$company_id' AND deleted_at IS NULL AND approved_by IS NOT NULL
          AND eta_date IS NOT NULL AND eta_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
        ORDER BY eta_date ASC LIMIT 100");

    return mysqli_fetch_all($result, MYSQLI_ASSOC);
}

function buildInvoiceMatching($conn, $company_id) {
    // BE-DSH-02: EXISTS, bukan JOIN. PO dengan beberapa penerimaan (partial) tidak terhitung berkali-kali.
    $result = mysqli_query($conn, "SELECT COUNT(*) AS total
        FROM " . APP_SCHEMA . ".purchase_order po
        WHERE po.company_id = '$company_id' AND po.deleted_at IS NULL
          AND EXISTS (SELECT 1 FROM " . APP_SCHEMA . ".purchase_receive pr WHERE pr.purchase_order_id = po.id AND pr.deleted_at IS NULL)
          AND NOT EXISTS (SELECT 1 FROM " . APP_SCHEMA . ".purchase_invoice pi WHERE pi.purchase_order_id = po.id AND pi.deleted_at IS NULL)");

    return ['received_not_invoiced' => (int)mysqli_fetch_assoc($result)['total']];
}

// ── Admin Sales ──────────────────────────────────────────────────────────────

function buildOpenSos($conn, $company_id) {
    // BE-DSH-02: "open" = sudah approved dan belum ditagihkan. SO yang sudah punya invoice dianggap selesai,
    // sama dengan urutan dokumen penjualan (SO → DO → invoice). Tidak lagi menghitung semua SO approved.
    $result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".sales_order so
        WHERE so.company_id = '$company_id' AND so.deleted_at IS NULL AND so.approved_by IS NOT NULL
          AND NOT EXISTS (SELECT 1 FROM " . APP_SCHEMA . ".sales_invoice si WHERE si.sales_order_id = so.id AND si.deleted_at IS NULL)");

    return ['total_open' => (int)mysqli_fetch_assoc($result)['total']];
}

function buildSoPendingApproval($conn, $company_id) {
    return ['total_pending' => buildPendingApprovals($conn, $company_id)['sales_orders']];
}

function buildDeliveryStatus($conn, $company_id) {
    // BE-DSH-02: satu SO dihitung sekali. Dengan EXISTS, SO yang punya banyak DO tidak terhitung ganda.
    $result = mysqli_query($conn, "SELECT
            SUM(CASE WHEN EXISTS (SELECT 1 FROM " . APP_SCHEMA . ".sales_delivery sd WHERE sd.sales_order_id = so.id AND sd.deleted_at IS NULL) THEN 0 ELSE 1 END) AS not_yet_delivered,
            SUM(CASE WHEN EXISTS (SELECT 1 FROM " . APP_SCHEMA . ".sales_delivery sd WHERE sd.sales_order_id = so.id AND sd.deleted_at IS NULL) THEN 1 ELSE 0 END) AS delivered
        FROM " . APP_SCHEMA . ".sales_order so
        WHERE so.company_id = '$company_id' AND so.deleted_at IS NULL AND so.approved_by IS NOT NULL");

    $row = mysqli_fetch_assoc($result);
    return ['not_yet_delivered' => (int)$row['not_yet_delivered'], 'delivered' => (int)$row['delivered']];
}

function buildSppbPending($conn, $company_id) {
    $result = mysqli_query($conn, "SELECT COUNT(*) AS total
        FROM " . APP_SCHEMA . ".sales_order so
        LEFT JOIN " . APP_SCHEMA . ".sales_sppb sp ON sp.sales_order_id = so.id AND sp.deleted_at IS NULL
        WHERE so.company_id = '$company_id' AND so.deleted_at IS NULL AND so.approved_by IS NOT NULL AND sp.id IS NULL");

    return ['total_pending' => (int)mysqli_fetch_assoc($result)['total']];
}

function buildOrderBacklog($conn, $company_id) {
    // BE-RPT-04: nilai order valas dikonversi ke IDR dengan kurs item (sama dengan subtotal sales-order).
    $result = mysqli_query($conn, "SELECT COALESCE(SUM(soi.quantity * soi.unit_price * " . SQL_KURS_SALES_ORDER_ITEM . "), 0) AS total
        FROM " . APP_SCHEMA . ".sales_order so
        JOIN " . APP_SCHEMA . ".sales_order_item soi ON soi.sales_order_id = so.id AND soi.deleted_at IS NULL
        LEFT JOIN " . APP_SCHEMA . ".sales_delivery sd ON sd.sales_order_id = so.id AND sd.deleted_at IS NULL
        WHERE so.company_id = '$company_id' AND so.deleted_at IS NULL AND so.approved_by IS NOT NULL AND sd.id IS NULL");

    return ['backlog_value' => bcadd(mysqli_fetch_assoc($result)['total'], '0', 2)];
}

function buildTopCustomersMtd($conn, $company_id) {
    return buildTopPartners($conn, $company_id)['top_customers'];
}

// ── Logistics / Import Coordinator ───────────────────────────────────────────

function buildShipmentsInTransit($conn, $company_id) {
    $purchase = mysqli_fetch_all(mysqli_query($conn, "SELECT id, po_display_number, vessel_name, container_number, bl_number, etd_date, eta_date
        FROM " . APP_SCHEMA . ".purchase_order
        WHERE company_id = '$company_id' AND deleted_at IS NULL AND approved_by IS NOT NULL
          AND " . poStatusNotSql($conn, 'status_id', 'Received') . " AND " . poStatusNotSql($conn, 'status_id', 'Invoiced') . "
          AND (vessel_name IS NOT NULL OR container_number IS NOT NULL)
        ORDER BY eta_date ASC LIMIT 100"), MYSQLI_ASSOC);

    $sales = mysqli_fetch_all(mysqli_query($conn, "SELECT id, do_display_number, vessel_name, container_number, bl_number, etd_date, eta_date
        FROM " . APP_SCHEMA . ".sales_delivery
        WHERE company_id = '$company_id' AND deleted_at IS NULL
          AND (vessel_name IS NOT NULL OR container_number IS NOT NULL)
        ORDER BY eta_date ASC LIMIT 100"), MYSQLI_ASSOC);

    return ['inbound' => $purchase, 'outbound' => $sales];
}

function buildSppbTracker($conn, $company_id) {
    $result = mysqli_query($conn, "SELECT sp.id, sp.sppb_display_number, sp.sppb_date, c.customer_name
        FROM " . APP_SCHEMA . ".sales_sppb sp
        LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = sp.customer_id
        WHERE sp.company_id = '$company_id' AND sp.deleted_at IS NULL
        ORDER BY sp.created_at DESC LIMIT 10");

    return mysqli_fetch_all($result, MYSQLI_ASSOC);
}

function buildContainerLookup($conn, $company_id) {
    $purchase = mysqli_fetch_all(mysqli_query($conn, "SELECT id, po_display_number, container_number, bl_number, vessel_name
        FROM " . APP_SCHEMA . ".purchase_order
        WHERE company_id = '$company_id' AND deleted_at IS NULL AND container_number IS NOT NULL
        LIMIT 100"), MYSQLI_ASSOC);

    $sales = mysqli_fetch_all(mysqli_query($conn, "SELECT id, do_display_number, container_number, bl_number, vessel_name
        FROM " . APP_SCHEMA . ".sales_delivery
        WHERE company_id = '$company_id' AND deleted_at IS NULL AND container_number IS NOT NULL
        LIMIT 100"), MYSQLI_ASSOC);

    return ['inbound' => $purchase, 'outbound' => $sales];
}

function buildAtRiskShipments($conn, $company_id) {
    $result = mysqli_query($conn, "SELECT po.id, po.po_display_number, po.eta_date, po.vessel_name, po.container_number
        FROM " . APP_SCHEMA . ".purchase_order po
        WHERE po.company_id = '$company_id' AND po.deleted_at IS NULL AND po.approved_by IS NOT NULL
          AND po.eta_date IS NOT NULL
          AND po.eta_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 3 DAY)
          AND " . poStatusNotSql($conn, 'po.status_id', 'Received') . " AND " . poStatusNotSql($conn, 'po.status_id', 'Invoiced') . "
        LIMIT 100");

    return mysqli_fetch_all($result, MYSQLI_ASSOC);
}

// ── Gudang ───────────────────────────────────────────────────────────────────

function buildStockMovementsToday($conn, $company_id) {
    $result = mysqli_query($conn, "SELECT wt.transaction_type, COUNT(*) AS total
        FROM " . APP_SCHEMA . ".warehouse_transaction wt
        WHERE wt.company_id = '$company_id' AND wt.deleted_at IS NULL AND wt.transaction_date = CURDATE()
        GROUP BY wt.transaction_type");

    $counts = ['stock_in' => 0, 'stock_out' => 0, 'adjustment' => 0, 'transfer' => 0];
    while ($row = mysqli_fetch_assoc($result)) {
        $counts[$row['transaction_type']] = (int)$row['total'];
    }

    return $counts;
}

function buildPendingReceive($conn, $company_id) {
    $result = mysqli_query($conn, "SELECT po.id, po.po_display_number, po.eta_date, s.supplier_name
        FROM " . APP_SCHEMA . ".purchase_order po
        LEFT JOIN " . APP_SCHEMA . ".purchase_receive pr ON pr.purchase_order_id = po.id AND pr.deleted_at IS NULL
        LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = po.supplier_id
        WHERE po.company_id = '$company_id' AND po.deleted_at IS NULL AND po.approved_by IS NOT NULL AND pr.id IS NULL
        ORDER BY po.eta_date ASC LIMIT 100");

    return mysqli_fetch_all($result, MYSQLI_ASSOC);
}

function buildPendingOutbound($conn, $company_id) {
    $result = mysqli_query($conn, "SELECT so.id, so.so_display_number, so.so_date, c.customer_name
        FROM " . APP_SCHEMA . ".sales_order so
        LEFT JOIN " . APP_SCHEMA . ".sales_delivery sd ON sd.sales_order_id = so.id AND sd.deleted_at IS NULL
        LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = so.customer_id
        WHERE so.company_id = '$company_id' AND so.deleted_at IS NULL AND so.approved_by IS NOT NULL AND sd.id IS NULL
        ORDER BY so.so_date ASC LIMIT 100");

    return mysqli_fetch_all($result, MYSQLI_ASSOC);
}

// ── Kepala Gudang ────────────────────────────────────────────────────────────

function buildStockByLocation($conn, $company_id) {
    $result = mysqli_query($conn, "SELECT wl.id AS location_id, wl.location_name,
            COALESCE(SUM(lot.end_balance), 0) AS total_stock
        FROM " . APP_SCHEMA . ".warehouse_location wl
        LEFT JOIN " . APP_SCHEMA . ".warehouse_lot lot
               ON lot.location_id = wl.id AND lot.deleted_at IS NULL
        WHERE wl.company_id = '$company_id' AND wl.deleted_at IS NULL
        GROUP BY wl.id, wl.location_name
        LIMIT 100");

    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
    foreach ($rows as &$row) $row['total_stock'] = (float)$row['total_stock'];

    return $rows;
}

function buildLowStock($conn, $company_id) {
    $result = mysqli_query($conn, "SELECT rp.id AS reorder_point_id, p.id AS product_id, p.product_name,
            wl.id AS location_id, wl.location_name, rp.min_stock,
            COALESCE(SUM(lot.end_balance), 0) AS current_stock
        FROM " . APP_SCHEMA . ".reorder_point rp
        JOIN " . APP_SCHEMA . ".product p ON p.id = rp.product_id
        JOIN " . APP_SCHEMA . ".warehouse_location wl ON wl.id = rp.location_id
        LEFT JOIN " . APP_SCHEMA . ".warehouse_lot lot
               ON lot.product_id = rp.product_id AND lot.location_id = rp.location_id AND lot.deleted_at IS NULL
        WHERE rp.company_id = '$company_id' AND rp.deleted_at IS NULL
        GROUP BY rp.id, p.id, p.product_name, wl.id, wl.location_name, rp.min_stock
        HAVING current_stock < rp.min_stock
        ORDER BY p.product_name ASC LIMIT 100");

    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
    foreach ($rows as &$row) {
        $row['min_stock']     = (float)$row['min_stock'];
        $row['current_stock'] = (float)$row['current_stock'];
    }

    return $rows;
}

function buildWarehouseMonthlySummary($conn, $company_id) {
    $result = mysqli_query($conn, "SELECT wl.location_name, wt.transaction_type, COUNT(*) AS total
        FROM " . APP_SCHEMA . ".warehouse_transaction wt
        JOIN " . APP_SCHEMA . ".warehouse_transaction_item wti ON wti.warehouse_transaction_id = wt.id
        JOIN " . APP_SCHEMA . ".warehouse_lot lot ON lot.id = wti.warehouse_lot_id
        JOIN " . APP_SCHEMA . ".warehouse_location wl ON wl.id = lot.location_id
        WHERE wt.company_id = '$company_id' AND wt.deleted_at IS NULL
          AND " . currentMonthRangeSql('wt.transaction_date') . "
        GROUP BY wl.location_name, wt.transaction_type");

    $summary = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $summary[$row['location_name']][$row['transaction_type']] = (int)$row['total'];
    }

    return $summary;
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$app_role_id = $authUser['app_role_id'] ?? null;
// BE-DSH-02: date_from tidak dipakai widget mana pun (saldo, aging, dan snapshot berlaku "sampai sekarang"
// atau sampai date_to). Parameternya dihapus, bukan divalidasi tanpa efek.
$date_to     = $_GET['date_to'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}
if (!$app_role_id) {
    jsonResponse(400, 'No role assigned to this account yet.');
    exit;
}
if ($method !== 'GET') {
    methodNotAllowed(['GET']);
    exit;
}

foreach (['date_to' => $date_to] as $field => $value) {
    if ($value !== null && !isValidYmdDate($value)) {
        jsonResponse(400, "$field must be YYYY-MM-DD format");
        exit;
    }
}

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);

    // Widgets not listed here (dept_comparison, payment_verification,
    // supplier_scorecard, clearance_mode, adjustment_approvals,
    // discrepancy_flags) have no backing schema yet — see docs/api/dashboard.md
    // "Unavailable widgets". Holding the permission_key just means the widget
    // key never appears in the response, not an error.
    $widgetBuilders = [
        'dashboard.revenue_trend.view'              => fn() => buildRevenueTrend($conn, $company_id),
        'dashboard.profit_summary.view'              => fn() => buildProfitSummary($conn, $company_id),
        'dashboard.cash_position.view'                => fn() => buildCashPosition($conn, $company_id),
        'dashboard.ar_ap_summary.view'                => fn() => buildArApSummary($conn, $company_id, $date_to),
        'dashboard.pending_approvals.view'            => fn() => buildPendingApprovals($conn, $company_id),
        'dashboard.top_partners.view'                 => fn() => buildTopPartners($conn, $company_id),
        'dashboard.subscription_status.view'          => fn() => buildSubscriptionStatus($conn, $company_id),
        'dashboard.pending_users.view'                 => fn() => buildPendingUsers($conn, $company_id),

        'dashboard.exceptions.view'                    => fn() => buildExceptions($conn, $company_id),
        'dashboard.approval_queue.view'               => fn() => buildApprovalQueue($conn, $company_id),
        'dashboard.activity_log.view'                  => fn() => buildActivityLog($conn, $company_id),

        'dashboard.buku_kas_snapshot.view'            => fn() => buildBukuKasSnapshot($conn, $company_id),
        'dashboard.bank_balances.view'                 => fn() => buildBankBalances($conn, $company_id),
        'dashboard.finance_entries_today.view'        => fn() => buildFinanceEntriesToday($conn, $company_id),

        'dashboard.pnl_snapshot.view'                  => fn() => buildPnlSnapshot($conn, $company_id),
        'dashboard.neraca_snapshot.view'               => fn() => buildNeracaSnapshot($conn, $company_id),
        'dashboard.buku_besar_summary.view'           => fn() => buildBukuBesarSummary($conn, $company_id),
        'dashboard.ar_aging.view'                      => fn() => buildArAging($conn, $company_id, $date_to),
        'dashboard.ap_aging.view'                      => fn() => buildApAging($conn, $company_id, $date_to),
        'dashboard.tax_due.view'                       => fn() => buildTaxDue($conn, $company_id),

        'dashboard.open_pos.view'                      => fn() => buildOpenPos($conn, $company_id),
        'dashboard.po_pending_approval.view'           => fn() => buildPoPendingApproval($conn, $company_id),
        'dashboard.incoming_eta.view'                  => fn() => buildIncomingEta($conn, $company_id),
        'dashboard.invoice_matching.view'              => fn() => buildInvoiceMatching($conn, $company_id),

        'dashboard.open_sos.view'                      => fn() => buildOpenSos($conn, $company_id),
        'dashboard.so_pending_approval.view'           => fn() => buildSoPendingApproval($conn, $company_id),
        'dashboard.delivery_status.view'                => fn() => buildDeliveryStatus($conn, $company_id),
        'dashboard.sppb_pending.view'                   => fn() => buildSppbPending($conn, $company_id),
        'dashboard.order_backlog.view'                  => fn() => buildOrderBacklog($conn, $company_id),
        'dashboard.top_customers_mtd.view'               => fn() => buildTopCustomersMtd($conn, $company_id),

        'dashboard.shipments_in_transit.view'          => fn() => buildShipmentsInTransit($conn, $company_id),
        'dashboard.sppb_tracker.view'                   => fn() => buildSppbTracker($conn, $company_id),
        'dashboard.container_lookup.view'               => fn() => buildContainerLookup($conn, $company_id),
        'dashboard.at_risk_shipments.view'               => fn() => buildAtRiskShipments($conn, $company_id),

        'dashboard.stock_movements_today.view'          => fn() => buildStockMovementsToday($conn, $company_id),
        'dashboard.pending_receive.view'                => fn() => buildPendingReceive($conn, $company_id),
        'dashboard.pending_outbound.view'               => fn() => buildPendingOutbound($conn, $company_id),

        'dashboard.stock_by_location.view'              => fn() => buildStockByLocation($conn, $company_id),
        'dashboard.warehouse_monthly_summary.view'      => fn() => buildWarehouseMonthlySummary($conn, $company_id),
        'dashboard.low_stock.view'                       => fn() => buildLowStock($conn, $company_id),
    ];

    $permitted = getPermittedDashboardKeys($conn, $app_role_id);

    // BE-DSH-01 / BE-94: hasil widget dicache per company + role + rentang tanggal (60 detik, lihat
    // helpers/cache.php). Subscription tidak dicache karena bergantung pada token pengguna.
    $cache_key = "dashboard:$company_id:$app_role_id:" . ($date_to ?? '');
    $widgets   = cacheGet($cache_key);
    if (!is_array($widgets)) {
        $widgets = [];
        foreach ($widgetBuilders as $permission_key => $builder) {
            if (!isset($permitted[$permission_key])) continue;
            if ($permission_key === 'dashboard.subscription_status.view') continue;
            $widget_key = str_replace(['dashboard.', '.view'], '', $permission_key);
            $widgets[$widget_key] = $builder();
        }
        cacheSet($cache_key, $widgets, 60);
    }
    if (isset($permitted['dashboard.subscription_status.view'])) {
        $widgets['subscription_status'] = buildSubscriptionStatus($conn, $company_id);
    }

    jsonResponse(200, 'Dashboard found', ['widgets' => $widgets]);

} catch (Exception $e) {
    handleModuleException($e);
}

<?php

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/report_dates.php'; // isValidYmdDate
require_once __DIR__ . '/finance_payment.php';
require_once __DIR__ . '/finance_invoice_match.php';
require_once __DIR__ . '/invoice_due_date.php';

// ── Saldo piutang dan hutang per tanggal ──────────────────────────────────────
// Satu sumber untuk laporan Piutang & Hutang, dashboard, analitik, dan revaluasi kurs. Totalnya sama dengan
// saldo akun piutang/hutang usaha di buku besar pada tanggal yang sama. Karena itu setiap kejadian dibaca
// menurut tanggal jurnalnya, bukan menurut keadaan dokumen sekarang:
//   - Faktur ikut kalau invoice_date <= as_of dan belum di-void pada as_of. Void menghapus lunak baris tagihan
//     (removeBaselinePayment), jadi tagihan yang terhapus tetap dibaca selama jurnal void-nya bertanggal sesudah as_of.
//   - Pembayaran ikut kalau payment_date <= as_of dan belum di-void pada as_of (jurnal finance_payment_void).
//   - Retur nota kredit mengurangi due_amount tanpa mencatat tanggal (reduceInvoiceDue), jadi retur yang bertanggal
//     sesudah as_of ditambahkan kembali. Retur tunai tidak mengubah tagihan.
//   - Koreksi PPN 11/12 (scripts/correct_sales_ppn_11_12.php) juga mengurangi due_amount tanpa tanggal, jadi bagian
//     piutang dari jurnal koreksi yang bertanggal sesudah as_of ditambahkan kembali.
// Nilai IDR = sisa dalam mata uang faktur x kurs faktur, dibulatkan per faktur seperti jurnal pengakuannya.
// Selisih kurs dari jurnal revaluasi (fx_revaluation_subledger) tidak termasuk di sini; lihat arApFxRevaluation().

const AR_AP_AS_OF_SIDES = [
    'ar' => ['alias' => 'si', 'party' => 'customer_id', 'module' => 'sales_invoice',
             'return_table' => 'sales_return', 'return_fk' => 'sales_invoice_id', 'status_table' => 'sales_status'],
    'ap' => ['alias' => 'pi', 'party' => 'supplier_id', 'module' => 'purchase_invoice',
             'return_table' => 'purchase_return', 'return_fk' => 'purchase_invoice_id', 'status_table' => 'purchase_status'],
];

/**
 * SQL satu sisi ('ar' atau 'ap'), satu baris per faktur yang masih punya sisa tagihan pada $as_of.
 * $company_id_sql sudah di-escape dan $as_of sudah divalidasi. $invoice_join = join faktur ke fp (alias si / pi).
 */
function arApAsOfSideSql(string $side, string $company_id_sql, string $as_of, string $invoice_join): string {
    $app = APP_SCHEMA;
    $cfg = AR_AP_AS_OF_SIDES[$side];
    $inv = $cfg['alias'];

    $invoice_void_date = "COALESCE(ivj.transaction_date, DATE($inv.voided_at))";
    $payment_void_date = "COALESCE(pvj.transaction_date, DATE(fp.voided_at))";
    $posted = "(fp.transaction_status = 'posted' OR (fp.transaction_status = 'voided' AND $payment_void_date > '$as_of'))";
    $settled = "SUM(CASE WHEN $posted THEN COALESCE(fp.paid_amount, 0) + COALESCE(fp.discount_amount, 0)
                    + COALESCE(fp.withholding_tax_amount, 0) ELSE 0 END)";
    $later_cuts = "COALESCE(MAX(later_return.amount), 0)";
    $correction_join = '';
    if ($side === 'ar') {
        $later_cuts .= " + COALESCE(MAX(later_correction.amount), 0)";
        $correction_join = "LEFT JOIN (
            SELECT cj.source_document_id AS invoice_id, -SUM(cjd.amount) AS amount
            FROM $app.general_journal cj
            JOIN $app.general_journal_detail cjd ON cjd.general_journal_id = cj.id AND cjd.deleted_at IS NULL
            JOIN $app.account_code cac ON cac.id = cjd.account_code_id AND cac.account_type = 'asset'
            WHERE cj.company_id = '$company_id_sql' AND cj.source_module = 'sales_invoice_tax_correction'
              AND cj.transaction_status = 'posted' AND cj.deleted_at IS NULL AND cj.transaction_date > '$as_of'
            GROUP BY cj.source_document_id
        ) later_correction ON later_correction.invoice_id = si.id";
    }
    $outstanding = "(" . FINANCE_INVOICE_DUE_SQL . " + $later_cuts - $settled)";
    $kurs = "COALESCE(NULLIF(MAX($inv.kurs), 0), 1)";

    if ($side === 'ar') {
        $name = 'c.customer_name';
        $due_date = sqlArDueDate();
        $partner_join = "LEFT JOIN $app.customer c ON c.id = fp.customer_id";
        $currency_join = "LEFT JOIN $app.currency cur ON cur.id = si.currency_id";
        $terms = 'c.customer_top_days';
    } else {
        $name = 's.supplier_name';
        $due_date = sqlApDueDate();
        $partner_join = "LEFT JOIN $app.supplier s ON s.id = fp.supplier_id
        LEFT JOIN $app.payment_term pt ON pt.id = s.supplier_term_id";
        // Faktur pembelian tidak menyimpan mata uang sendiri: ikut PO-nya.
        $currency_join = "LEFT JOIN $app.purchase_order po ON po.id = pi.purchase_order_id
        LEFT JOIN $app.currency cur ON cur.id = po.currency_id";
        $terms = 'pt.days';
    }

    return "SELECT '$side' AS type, fp.{$cfg['party']} AS partner_id, $name AS partner_name,
            $inv.id AS document_id, fp.invoice_number, $inv.invoice_date, $due_date AS due_date,
            cur.id AS currency_id, COALESCE(cur.currency_name, 'IDR') AS currency_code, $kurs AS kurs,
            $outstanding AS outstanding_valas, ROUND($outstanding * $kurs, 2) AS outstanding,
            COALESCE(DATEDIFF('$as_of', $due_date), 0) AS days_overdue
        FROM $app.finance_payment fp
        $invoice_join
        " . voidJournalJoinSql('ivj', $cfg['module'], $inv) . "
        " . voidJournalJoinSql('pvj', 'finance_payment', 'fp') . "
        LEFT JOIN (
            SELECT r.{$cfg['return_fk']} AS invoice_id, SUM(r.total_amount) AS amount
            FROM $app.{$cfg['return_table']} r
            JOIN $app.{$cfg['status_table']} rst ON rst.id = r.status_id AND rst.status_code = 'APPROVED'
            WHERE r.company_id = '$company_id_sql' AND r.deleted_at IS NULL
              AND r.refund_method = 'credit_note' AND r.return_date > '$as_of'
            GROUP BY r.{$cfg['return_fk']}
        ) later_return ON later_return.invoice_id = $inv.id
        $correction_join
        $partner_join
        $currency_join
        WHERE fp.company_id = '$company_id_sql' AND fp.{$cfg['party']} IS NOT NULL
          AND (fp.payment_date IS NULL OR fp.payment_date <= '$as_of')
          AND ($inv.invoice_date IS NULL OR $inv.invoice_date <= '$as_of')
          AND ($invoice_void_date IS NULL OR $invoice_void_date > '$as_of')
          AND (fp.deleted_at IS NULL OR (fp.payment_date IS NULL AND $invoice_void_date > '$as_of'))
        GROUP BY fp.{$cfg['party']}, fp.invoice_number, $name, $inv.id, $inv.invoice_date, $inv.due_date, $terms,
                 cur.id, cur.currency_name
        HAVING outstanding > 0";
}

/**
 * SQL saldo per faktur untuk dipakai sebagai derived table: FROM (arApAsOfSql(...)) f. Tanpa filter dan tanpa LIMIT.
 * $type: 'ar', 'ap', atau 'all'. Tanpa parameter bind; company_id dan tanggal diamankan di sini.
 * Kolom: type, partner_id, partner_name, document_id, invoice_number, invoice_date, due_date, currency_id,
 * currency_code (ISO, 'IDR' bila kosong), kurs, outstanding_valas (mata uang faktur), outstanding (IDR), days_overdue.
 */
function arApAsOfSql($conn, string $company_id, string $as_of, string $type = 'all'): string {
    if (!isValidYmdDate($as_of)) {
        throw new InvalidArgumentException('as_of harus berformat YYYY-MM-DD');
    }
    if ($type !== 'all' && !isset(AR_AP_AS_OF_SIDES[$type])) {
        throw new InvalidArgumentException("Tipe saldo tidak dikenal: $type");
    }
    $cid   = mysqli_real_escape_string($conn, $company_id);
    $parts = [];
    if ($type !== 'ap') $parts[] = '(' . arApAsOfSideSql('ar', $cid, $as_of, financeSalesInvoiceJoinSql($conn, $cid)) . ')';
    if ($type !== 'ar') $parts[] = '(' . arApAsOfSideSql('ap', $cid, $as_of, financePurchaseInvoiceJoinSql($conn, $cid)) . ')';
    return implode(' UNION ALL ', $parts);
}

/** Semua faktur yang masih punya sisa pada $as_of. Nilai uang dan kurs berupa string desimal. Kolom: lihat arApAsOfSql(). */
function arApAsOfRows($conn, string $company_id, string $as_of, string $type = 'all'): array {
    return dbAll($conn, "SELECT f.* FROM (" . arApAsOfSql($conn, $company_id, $as_of, $type) . ") f
        ORDER BY f.type, f.invoice_date, f.invoice_number");
}

/** Total IDR per sisi pada $as_of: ['ar' => '0.00', 'ap' => '0.00']. */
function arApAsOfTotals($conn, string $company_id, string $as_of): array {
    $totals = ['ar' => '0.00', 'ap' => '0.00'];
    $rows = dbAll($conn, "SELECT f.type, SUM(f.outstanding) AS total
        FROM (" . arApAsOfSql($conn, $company_id, $as_of) . ") f GROUP BY f.type");
    foreach ($rows as $row) $totals[$row['type']] = bcadd((string)$row['total'], '0', 2);
    return $totals;
}

/** 10 pihak (atau $limit) dengan sisa tagihan terbesar. $type: 'ar' atau 'ap'. Kolom: partner_id, partner_name, outstanding. */
function arApAsOfTopPartners($conn, string $company_id, string $as_of, string $type, int $limit = 10): array {
    $rows = dbAll($conn, "SELECT f.partner_id, MAX(f.partner_name) AS partner_name, SUM(f.outstanding) AS outstanding
        FROM (" . arApAsOfSql($conn, $company_id, $as_of, $type) . ") f
        GROUP BY f.partner_id ORDER BY outstanding DESC LIMIT " . max(1, $limit));
    foreach ($rows as &$row) $row['outstanding'] = bcadd((string)$row['outstanding'], '0', 2);
    return $rows;
}

/**
 * Selisih kurs yang masih berlaku pada $as_of: ['ar' => '0.00', 'ap' => '0.00'], + = menambah saldo akun.
 * Jurnal revaluasi dibuat di akhir bulan dan dibalik di hari berikutnya, jadi nilainya hanya ada di antara dua tanggal itu.
 * Total arApAsOfTotals() + nilai ini = saldo akun piutang/hutang usaha di buku besar.
 */
function arApFxRevaluation($conn, string $company_id, string $as_of): array {
    $fx = ['ar' => '0.00', 'ap' => '0.00'];
    $rows = dbAll($conn, "SELECT side, SUM(adjustment_idr) AS total FROM " . APP_SCHEMA . ".fx_revaluation_subledger
        WHERE company_id = ? AND general_journal_id IS NOT NULL AND period_end <= ? AND (reversal_date IS NULL OR reversal_date > ?)
        GROUP BY side", [$company_id, $as_of, $as_of]);
    foreach ($rows as $row) $fx[$row['side']] = bcadd((string)$row['total'], '0', 2);
    return $fx;
}

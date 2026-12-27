<?php

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/fx_rate.php';               // SQL_KURS_PURCHASE_INVOICE
require_once __DIR__ . '/finance_invoice_match.php'; // purchaseInvoiceApprovedSql, voidJournalJoinSql

// ── Baris belanja pembelian (satu sumber) ─────────────────────────────────────
// Pasangan salesRevenueLinesSql() untuk sisi pembelian, dipakai dashboard dan analitik. Setiap kejadian dicatat
// di tanggalnya sendiri, sama dengan jurnalnya:
//   invoice : faktur pembelian terbit, + di invoice_date. Faktur yang kemudian di-void tetap terhitung di sini.
//   void    : pembatalan faktur, - di tanggal jurnal void.
//   return  : retur Approved, - di return_date.
// Nilainya sebelum PPN, dalam IDR memakai kurs faktur.

/**
 * Baris belanja per item sebagai derived table dalam tanda kurung, tanpa alias: FROM purchaseSpendLinesSql(...) x.
 * $company_id sudah di-escape. Tanggal YYYY-MM-DD yang sudah divalidasi, inklusif.
 *
 * Kolom: kind ('invoice' | 'void' | 'return'), date, purchase_invoice_id, purchase_order_id, supplier_id,
 * product_id, product_name, quantity (bertanda), amount (IDR sebelum PPN, bertanda).
 */
function purchaseSpendLinesSql(string $company_id, string $date_from, string $date_to): string {
    $app    = APP_SCHEMA;
    $amount = "pii.quantity * pii.unit_price * " . SQL_KURS_PURCHASE_INVOICE;
    $voided = "EXISTS (SELECT 1 FROM $app.purchase_status pvs WHERE pvs.id = pi.status_id AND pvs.status_code = 'VOIDED')";
    return "(
        SELECT 'invoice' AS kind, pi.invoice_date AS `date`, pi.id AS purchase_invoice_id, pi.purchase_order_id,
               pi.supplier_id, pii.product_id, pii.product_name, pii.quantity AS quantity, $amount AS amount
        FROM $app.purchase_invoice pi
        JOIN $app.purchase_invoice_item pii ON pii.purchase_invoice_id = pi.id AND pii.deleted_at IS NULL
        " . voidJournalJoinSql('ivj', 'purchase_invoice', 'pi') . "
        WHERE pi.company_id = '$company_id' AND pi.deleted_at IS NULL
          AND (" . purchaseInvoiceApprovedSql('pi') . " OR (ivj.id IS NOT NULL AND $voided))
          AND pi.invoice_date BETWEEN '$date_from' AND '$date_to'
        UNION ALL
        SELECT 'void', ivj.transaction_date, pi.id, pi.purchase_order_id,
               pi.supplier_id, pii.product_id, pii.product_name, -pii.quantity, -($amount)
        FROM $app.purchase_invoice pi
        JOIN $app.purchase_invoice_item pii ON pii.purchase_invoice_id = pi.id AND pii.deleted_at IS NULL
        " . voidJournalJoinSql('ivj', 'purchase_invoice', 'pi', 'JOIN') . "
        WHERE pi.company_id = '$company_id' AND pi.deleted_at IS NULL AND $voided
          AND ivj.transaction_date BETWEEN '$date_from' AND '$date_to'
        UNION ALL
        SELECT 'return', pr.return_date, pi.id, pi.purchase_order_id,
               pi.supplier_id, ri.product_id, ri.product_name, -ri.quantity,
               -(ri.quantity * ri.unit_price * " . SQL_KURS_PURCHASE_INVOICE . ")
        FROM $app.purchase_return pr
        JOIN $app.purchase_return_item ri ON ri.purchase_return_id = pr.id AND ri.deleted_at IS NULL
        JOIN $app.purchase_invoice pi ON pi.id = pr.purchase_invoice_id AND pi.deleted_at IS NULL
        JOIN $app.purchase_status prs ON prs.id = pr.status_id AND prs.status_code = 'APPROVED'
        WHERE pr.company_id = '$company_id' AND pr.deleted_at IS NULL
          AND pr.return_date BETWEEN '$date_from' AND '$date_to'
    )";
}

/** Belanja bersih satu periode dalam IDR (faktur dikurangi void dan retur). */
function purchaseSpendTotal($conn, string $company_id, string $date_from, string $date_to): string {
    $row = dbOne($conn, "SELECT COALESCE(SUM(x.amount), 0) AS total FROM " . purchaseSpendLinesSql($company_id, $date_from, $date_to) . " x");
    return bcadd((string)$row['total'], '0', 2);
}

/** Belanja bersih per bulan: ['YYYY-MM' => '0.00'], urut naik. Bulan tanpa transaksi tidak muncul. */
function purchaseSpendByMonth($conn, string $company_id, string $date_from, string $date_to): array {
    $rows = dbAll($conn, "SELECT DATE_FORMAT(x.date, '%Y-%m') AS ym, SUM(x.amount) AS total
        FROM " . purchaseSpendLinesSql($company_id, $date_from, $date_to) . " x
        GROUP BY ym ORDER BY ym");
    $months = [];
    foreach ($rows as $row) $months[$row['ym']] = bcadd((string)$row['total'], '0', 2);
    return $months;
}

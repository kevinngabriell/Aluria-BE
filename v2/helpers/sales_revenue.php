<?php

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/fx_rate.php';               // SQL_KURS_SALES_INVOICE
require_once __DIR__ . '/finance_invoice_match.php'; // salesInvoiceApprovedSql, voidJournalJoinSql

// ── Baris omset penjualan (satu sumber) ───────────────────────────────────────
// Dipakai laporan omset, dashboard, analitik, target penjualan, dan laporan HPP. Setiap kejadian dicatat di
// tanggalnya sendiri, sama dengan akun pendapatan penjualan di Laba Rugi:
//   invoice : faktur terbit, + di invoice_date. Faktur yang kemudian di-void tetap terhitung di sini.
//   void    : pembatalan faktur, - di tanggal jurnal void.
//   return  : retur Approved, - di return_date.
// Dengan aturan ini omset bulan yang sudah lewat tidak berubah waktu fakturnya dibatalkan belakangan.
// Omset adalah nilai faktur sebelum PPN. Diskon pelunasan tidak mengurangi omset, sedangkan penjualan bersih di
// Laba Rugi dikurangi diskon itu (akun Potongan Penjualan). Beda keduanya selalu sebesar diskon pelunasan.

/** Status retur penjualan Approved (sales_return.status_id -> sales_status.status_code). */
function salesReturnApprovedSql(string $alias_return, string $app_schema = APP_SCHEMA): string {
    return "EXISTS (SELECT 1 FROM $app_schema.sales_status srs
        WHERE srs.id = $alias_return.status_id AND srs.status_code = 'APPROVED')";
}

/**
 * Baris omset per item sebagai derived table dalam tanda kurung, tanpa alias: FROM salesRevenueLinesSql(...) x.
 * $company_id sudah di-escape. Tanggal YYYY-MM-DD yang sudah divalidasi, inklusif.
 *
 * Kolom: kind ('invoice' | 'void' | 'return'), date, sales_invoice_id, sales_invoice_item_id, document_id
 * (id retur untuk 'return', selain itu id faktur), product_id, product_name, customer_id,
 * quantity (bertanda), revenue (IDR sebelum PPN, bertanda).
 */
function salesRevenueLinesSql(string $company_id, string $date_from, string $date_to): string {
    $app    = APP_SCHEMA;
    $amount = "sii.quantity * sii.unit_price * " . SQL_KURS_SALES_INVOICE;
    $voided = "EXISTS (SELECT 1 FROM $app.sales_status svs WHERE svs.id = si.status_id AND svs.status_code = 'VOIDED')";
    return "(
        SELECT 'invoice' AS kind, si.invoice_date AS `date`, si.id AS sales_invoice_id, sii.id AS sales_invoice_item_id,
               si.id AS document_id, sii.product_id, sii.product_name, si.customer_id,
               sii.quantity AS quantity, $amount AS revenue
        FROM $app.sales_invoice si
        JOIN $app.sales_invoice_item sii ON sii.sales_invoice_id = si.id AND sii.deleted_at IS NULL
        " . voidJournalJoinSql('ivj', 'sales_invoice', 'si') . "
        WHERE si.company_id = '$company_id' AND si.deleted_at IS NULL
          AND (" . salesInvoiceApprovedSql('si') . " OR (ivj.id IS NOT NULL AND $voided))
          AND si.invoice_date BETWEEN '$date_from' AND '$date_to'
        UNION ALL
        SELECT 'void', ivj.transaction_date, si.id, sii.id, si.id, sii.product_id, sii.product_name, si.customer_id,
               -sii.quantity, -($amount)
        FROM $app.sales_invoice si
        JOIN $app.sales_invoice_item sii ON sii.sales_invoice_id = si.id AND sii.deleted_at IS NULL
        " . voidJournalJoinSql('ivj', 'sales_invoice', 'si', 'JOIN') . "
        WHERE si.company_id = '$company_id' AND si.deleted_at IS NULL AND $voided
          AND ivj.transaction_date BETWEEN '$date_from' AND '$date_to'
        UNION ALL
        SELECT 'return', sr.return_date, si.id, ri.invoice_item_id, sr.id, ri.product_id, ri.product_name, si.customer_id,
               -ri.quantity, -(ri.quantity * ri.unit_price * " . SQL_KURS_SALES_INVOICE . ")
        FROM $app.sales_return sr
        JOIN $app.sales_return_item ri ON ri.sales_return_id = sr.id AND ri.deleted_at IS NULL
        JOIN $app.sales_invoice si ON si.id = sr.sales_invoice_id AND si.deleted_at IS NULL
        WHERE sr.company_id = '$company_id' AND sr.deleted_at IS NULL AND " . salesReturnApprovedSql('sr') . "
          AND sr.return_date BETWEEN '$date_from' AND '$date_to'
    )";
}

/** Omset bersih satu periode dalam IDR (faktur dikurangi void dan retur). */
function salesRevenueTotal($conn, string $company_id, string $date_from, string $date_to): string {
    $row = dbOne($conn, "SELECT COALESCE(SUM(x.revenue), 0) AS total FROM " . salesRevenueLinesSql($company_id, $date_from, $date_to) . " x");
    return bcadd((string)$row['total'], '0', 2);
}

/** Omset bersih per bulan: ['YYYY-MM' => '0.00'], urut naik. Bulan tanpa transaksi tidak muncul. */
function salesRevenueByMonth($conn, string $company_id, string $date_from, string $date_to): array {
    $rows = dbAll($conn, "SELECT DATE_FORMAT(x.date, '%Y-%m') AS ym, SUM(x.revenue) AS revenue
        FROM " . salesRevenueLinesSql($company_id, $date_from, $date_to) . " x
        GROUP BY ym ORDER BY ym");
    $months = [];
    foreach ($rows as $row) $months[$row['ym']] = bcadd((string)$row['revenue'], '0', 2);
    return $months;
}

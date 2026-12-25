<?php

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/posted_ledger.php';
require_once __DIR__ . '/finance_invoice_match.php';
require_once __DIR__ . '/fx_rate.php';
require_once __DIR__ . '/cash_book.php';

// ── Sumber ringkasan bersama (BE-07, BE-10, BE-11, BE-08 untuk analitik) ───────
// Dashboard, analitik, dan laporan memakai fungsi di file ini, supaya angka omzet, pembelian, kas,
// dan laba tidak ditulis ulang di tiap halaman. Aturan yang sama di semua tempat:
//   - Faktur penjualan dan pembelian hanya dihitung kalau status APPROVED. Draft, rejected, dan voided tidak.
//   - Angka IDR memakai kurs faktur (SQL_KURS_*), sama dengan jurnal.
//   - Angka akun (laba, neraca) memakai postedLedgerSubquery(): hanya jurnal posted, satu sumber.

// Potongan FROM ... WHERE untuk baris faktur penjualan Approved (alias si, sii). $extra_where harus berupa
// klausa lengkap yang diawali AND, atau kosong. Pemanggil menambah SELECT dan GROUP BY sendiri.
function approvedSalesInvoiceLinesSql(string $company_id, string $extra_where = ''): string {
    return "FROM " . APP_SCHEMA . ".sales_invoice si
        JOIN " . APP_SCHEMA . ".sales_invoice_item sii ON sii.sales_invoice_id = si.id AND sii.deleted_at IS NULL
        WHERE si.company_id = '$company_id' AND si.deleted_at IS NULL AND " . salesInvoiceApprovedSql('si') . " $extra_where";
}

// Sama seperti approvedSalesInvoiceLinesSql, untuk faktur pembelian (alias pi, pii).
function approvedPurchaseInvoiceLinesSql(string $company_id, string $extra_where = ''): string {
    return "FROM " . APP_SCHEMA . ".purchase_invoice pi
        JOIN " . APP_SCHEMA . ".purchase_invoice_item pii ON pii.purchase_invoice_id = pi.id AND pii.deleted_at IS NULL
        WHERE pi.company_id = '$company_id' AND pi.deleted_at IS NULL AND " . purchaseInvoiceApprovedSql('pi') . " $extra_where";
}

// Ekspresi omzet IDR per baris faktur penjualan (alias sii dan si).
const SQL_SALES_LINE_IDR = "sii.quantity * sii.unit_price * " . SQL_KURS_SALES_INVOICE;
// Ekspresi pembelian IDR per baris faktur pembelian (alias pii dan pi).
const SQL_PURCHASE_LINE_IDR = "pii.quantity * pii.unit_price * " . SQL_KURS_PURCHASE_INVOICE;

// Total per tipe akun dari jurnal posted. Kolom:
//   total_all   = saldo sepanjang waktu (natural balance, + = saldo normal akun).
//   total_month = mutasi bulan berjalan.
//   total_ytd   = mutasi sejak 1 Januari tahun berjalan.
// Laba ditahan = (pendapatan - beban) sebelum 1 Januari = total_all - total_ytd untuk akun pendapatan/beban.
// Dipakai dashboard (neraca dan laba rugi ringkas). Akun yang sudah dihapus tetap dihitung.
function ledgerAccountTypeTotalsSql(string $company_id): string {
    return "SELECT ac.account_type,
            COALESCE(SUM(l.amount), 0) AS total_all,
            COALESCE(SUM(CASE WHEN " . currentMonthRangeSql('l.transaction_date') . " THEN l.amount ELSE 0 END), 0) AS total_month,
            COALESCE(SUM(CASE WHEN l.transaction_date >= DATE_FORMAT(CURDATE(), '%Y-01-01') THEN l.amount ELSE 0 END), 0) AS total_ytd
        FROM " . APP_SCHEMA . ".account_code ac
        JOIN (" . postedLedgerSubquery($company_id) . ") l ON l.account_code_id = ac.id
        WHERE ac.company_id = '$company_id' AND ac.account_type IN ('revenue', 'expense', 'asset', 'liability', 'equity')
        GROUP BY ac.account_type";
}

// Rentang bulan berjalan sebagai predikat kolom. Sama dengan currentMonthRangeSql() di dashboard.
// Didefinisikan di sini supaya helper ini bisa dipakai tanpa memuat dashboard.
function currentMonthRangeSql(string $col): string {
    return "$col >= DATE_FORMAT(CURDATE(), '%Y-%m-01') AND $col < DATE_FORMAT(CURDATE() + INTERVAL 1 MONTH, '%Y-%m-01')";
}

// Status retur penjualan Approved (sales_return.status_id -> sales_status.status_code = APPROVED).
function salesReturnApprovedSql(string $alias_return, string $app_schema = APP_SCHEMA): string {
    return "EXISTS (SELECT 1 FROM $app_schema.sales_status srs
        WHERE srs.id = $alias_return.status_id AND srs.status_code = 'APPROVED')";
}

// BE-93: omzet bersih penjualan per baris dalam IDR: faktur Approved (positif) dikurangi retur penjualan
// Approved (negatif). Satu sumber untuk total, tren, produk, dan pelanggan di laporan penjualan.
// Kolom: doc_date, product_id, product_name, customer_id, quantity, revenue.
// Retur memakai kurs faktur induknya (sama dengan faktur asal). Tanggal retur memakai return_date.
function salesNetLinesSql(string $company_id, string $date_from, string $date_to): string {
    $app = APP_SCHEMA;
    return "(
        SELECT si.invoice_date AS doc_date, sii.product_id, sii.product_name, si.customer_id,
               sii.quantity AS quantity, " . SQL_SALES_LINE_IDR . " AS revenue
        FROM $app.sales_invoice si
        JOIN $app.sales_invoice_item sii ON sii.sales_invoice_id = si.id AND sii.deleted_at IS NULL
        WHERE si.company_id = '$company_id' AND si.deleted_at IS NULL AND " . salesInvoiceApprovedSql('si') . "
          AND si.invoice_date BETWEEN '$date_from' AND '$date_to'
        UNION ALL
        SELECT sr.return_date, ri.product_id, ri.product_name, si.customer_id,
               -ri.quantity, -(ri.quantity * ri.unit_price * " . SQL_KURS_SALES_INVOICE . ")
        FROM $app.sales_return_item ri
        JOIN $app.sales_return sr ON sr.id = ri.sales_return_id AND sr.deleted_at IS NULL
             AND sr.company_id = '$company_id' AND " . salesReturnApprovedSql('sr') . "
        JOIN $app.sales_invoice si ON si.id = sr.sales_invoice_id AND si.deleted_at IS NULL
        WHERE ri.deleted_at IS NULL AND sr.return_date BETWEEN '$date_from' AND '$date_to'
    ) x";
}

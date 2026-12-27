<?php

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/posted_ledger.php';
require_once __DIR__ . '/finance_invoice_match.php';
require_once __DIR__ . '/fx_rate.php';
require_once __DIR__ . '/cash_book.php';
require_once __DIR__ . '/sales_revenue.php'; // salesRevenueLinesSql: satu sumber omset
require_once __DIR__ . '/purchase_spend.php'; // purchaseSpendLinesSql: satu sumber belanja

// ── Sumber ringkasan bersama (BE-07, BE-10, BE-11, BE-08 untuk analitik) ───────
// Dashboard, analitik, dan laporan memakai fungsi di file ini, supaya angka omzet, pembelian, kas,
// dan laba tidak ditulis ulang di tiap halaman. Aturan yang sama di semua tempat:
//   - Omset penjualan: salesRevenueLinesSql() di helpers/sales_revenue.php (faktur, dikurangi void dan retur).
//   - Belanja pembelian: purchaseSpendLinesSql() di helpers/purchase_spend.php, aturan yang sama.
//   - Angka IDR memakai kurs faktur (SQL_KURS_*), sama dengan jurnal.
//   - Angka akun (laba, neraca) memakai postedLedgerSubquery(): hanya jurnal posted, satu sumber.

// Total per tipe akun dari jurnal posted. Kolom:
//   total_all   = saldo sampai hari ini (natural balance, + = saldo normal akun).
//   total_month = mutasi bulan berjalan sampai hari ini.
//   total_ytd   = mutasi sejak 1 Januari tahun berjalan sampai hari ini.
// Jurnal bertanggal sesudah hari ini tidak ikut, sama dengan Neraca dan Laba Rugi per hari ini.
// Laba ditahan = (pendapatan - beban) sebelum 1 Januari = total_all - total_ytd untuk akun pendapatan/beban.
// Dipakai dashboard (neraca dan laba rugi ringkas). Akun yang sudah dihapus tetap dihitung.
function ledgerAccountTypeTotalsSql(string $company_id): string {
    return "SELECT ac.account_type,
            COALESCE(SUM(l.amount), 0) AS total_all,
            COALESCE(SUM(CASE WHEN " . currentMonthRangeSql('l.transaction_date') . " THEN l.amount ELSE 0 END), 0) AS total_month,
            COALESCE(SUM(CASE WHEN l.transaction_date >= DATE_FORMAT(CURDATE(), '%Y-01-01') THEN l.amount ELSE 0 END), 0) AS total_ytd
        FROM " . APP_SCHEMA . ".account_code ac
        JOIN (" . postedLedgerSubquery($company_id, null, date('Y-m-d')) . ") l ON l.account_code_id = ac.id
        WHERE ac.company_id = '$company_id' AND ac.account_type IN ('revenue', 'expense', 'asset', 'liability', 'equity')
        GROUP BY ac.account_type";
}

// Rentang bulan berjalan sebagai predikat kolom. Sama dengan currentMonthRangeSql() di dashboard.
// Didefinisikan di sini supaya helper ini bisa dipakai tanpa memuat dashboard.
function currentMonthRangeSql(string $col): string {
    return "$col >= DATE_FORMAT(CURDATE(), '%Y-%m-01') AND $col < DATE_FORMAT(CURDATE() + INTERVAL 1 MONTH, '%Y-%m-01')";
}

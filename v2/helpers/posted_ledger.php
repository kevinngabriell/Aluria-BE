<?php

// BE-RPT-01: satu definisi "baris ledger yang diakui" untuk laporan.
//
// Sumber saldo tunggal adalah general_journal (status 'posted'). Voucher kas/bank (finance_transaction)
// membentuk jurnal sendiri saat di-approve (helpers/finance_transaction_journal.php), dengan sisi bank
// dan sisi lawannya sekaligus, dalam IDR. Draft, submitted, partially_approved, dan rejected tidak
// membentuk jurnal, jadi tidak masuk Laba Rugi, Buku Besar, atau saldo akun.
//
// Catatan migrasi (v77): voucher yang sudah posted sebelum v77 harus diposting ulang lewat
// scripts/backfill_voucher_journals.php. Sebelum itu, saldo voucher lama tidak terhitung di laporan.
//
// Dipakai oleh laporan yang butuh kolom (account_code_id, amount, transaction_date).
// Pemanggil wajib memberi company_id yang sudah di-escape, sama seperti query report lainnya.
//
// Pemakaian (di dalam string SQL berkutip ganda):
//   "LEFT JOIN " . postedLedgerSubquery($company_id) . " combined ON combined.account_code_id = ac.id"
//
// $date_from / $date_to (BE-RPT-06): batas tanggal didorong ke dalam subquery, jadi MySQL hanya
// memproses baris periode yang diminta, bukan seluruh ledger. Sudah di-escape oleh pemanggil.
//
// $source_modules (BE-VAT-01, BE-32): batasi ke jurnal dengan source_module tertentu, mis. faktur dan retur
// beserta pembalikannya ('<modul>_void'). Null berarti semua jurnal posted.
// $exclude_source_modules: kebalikannya, jurnal dengan source_module itu dibuang (mis. setoran PPN).
function postedLedgerSubquery(string $company_id_sql, ?string $date_from = null, ?string $date_to = null, ?array $source_modules = null, ?array $exclude_source_modules = null): string {
    $app = APP_SCHEMA;
    $date_sql = ($date_from !== null ? " AND gj.transaction_date >= '$date_from'" : '')
              . ($date_to !== null ? " AND gj.transaction_date <= '$date_to'" : '');
    $module_sql = '';
    if ($source_modules !== null) {
        $escaped = array_map(fn($m) => "'" . addslashes((string)$m) . "'", $source_modules);
        $module_sql = $escaped ? " AND gj.source_module IN (" . implode(',', $escaped) . ")" : " AND 1 = 0";
    }
    if ($exclude_source_modules !== null && $exclude_source_modules) {
        $escaped = array_map(fn($m) => "'" . addslashes((string)$m) . "'", $exclude_source_modules);
        $module_sql .= " AND (gj.source_module IS NULL OR gj.source_module NOT IN (" . implode(',', $escaped) . "))";
    }
    return "(
            SELECT gjd.account_code_id, gjd.amount, gj.transaction_date
            FROM $app.general_journal_detail gjd
            JOIN $app.general_journal gj ON gj.id = gjd.general_journal_id AND gj.deleted_at IS NULL AND gj.transaction_status = 'posted'
            WHERE gjd.deleted_at IS NULL AND gj.company_id = '$company_id_sql'$date_sql$module_sql
        )";
}

// BE-06: rincian buku besar memakai sumber yang sama dengan ringkasan (postedLedgerSubquery): hanya jurnal
// posted. Voucher kas/bank sudah membentuk jurnalnya sendiri (v77), jadi finance_transaction TIDAK ditambahkan
// lagi di sini. Kolom tambahan hanya untuk tampilan rincian dan export.
// $date_to (opsional) membatasi baris sampai tanggal itu.
function postedLedgerDetailSubquery(string $company_id_sql, ?string $date_to = null): string {
    $app = APP_SCHEMA;
    $date_sql = $date_to !== null ? " AND gj.transaction_date <= '$date_to'" : '';
    return "(
            SELECT gjd.id, gjd.account_code_id, gjd.amount, gj.transaction_date, gj.created_at,
                   gj.journal_number AS reference_number,
                   COALESCE(si.invoice_display_number, pi.invoice_display_number) AS document_number,
                   gj.memo, gj.source_module, gj.source_document_id,
                   CASE WHEN gj.source_module = 'finance_transaction' THEN 'Transaksi Kas/Bank' ELSE 'Jurnal Umum' END AS source
            FROM $app.general_journal_detail gjd
            JOIN $app.general_journal gj ON gj.id = gjd.general_journal_id AND gj.deleted_at IS NULL AND gj.transaction_status = 'posted'
            LEFT JOIN $app.sales_invoice si ON gj.source_module IN ('sales_invoice', 'sales_invoice_void') AND si.id = gj.source_document_id
            LEFT JOIN $app.purchase_invoice pi ON gj.source_module IN ('purchase_invoice', 'purchase_invoice_void') AND pi.id = gj.source_document_id
            WHERE gjd.deleted_at IS NULL AND gj.company_id = '$company_id_sql'$date_sql
        )";
}

// Konvensi amount di general_journal_detail: nilai menambah saldo normal akun (asset/expense normal debit,
// selain itu normal kredit). Mengubah net normal akun menjadi saldo debit-equivalent (+ = debit).
// Dipakai neraca saldo (BE-GAP-01).
function trialBalanceDebitEquivalent(string $account_type, string $net): string {
    return in_array($account_type, ['asset', 'expense'], true) ? $net : bcmul($net, '-1', 2);
}

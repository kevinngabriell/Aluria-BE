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
function postedLedgerSubquery(string $company_id_sql, ?string $date_from = null, ?string $date_to = null): string {
    $app = APP_SCHEMA;
    $date_sql = ($date_from !== null ? " AND gj.transaction_date >= '$date_from'" : '')
              . ($date_to !== null ? " AND gj.transaction_date <= '$date_to'" : '');
    return "(
            SELECT gjd.account_code_id, gjd.amount, gj.transaction_date
            FROM $app.general_journal_detail gjd
            JOIN $app.general_journal gj ON gj.id = gjd.general_journal_id AND gj.deleted_at IS NULL AND gj.transaction_status = 'posted'
            WHERE gjd.deleted_at IS NULL AND gj.company_id = '$company_id_sql'$date_sql
        )";
}

// Konvensi amount di general_journal_detail: nilai menambah saldo normal akun (asset/expense normal debit,
// selain itu normal kredit). Mengubah net normal akun menjadi saldo debit-equivalent (+ = debit).
// Dipakai neraca saldo (BE-GAP-01).
function trialBalanceDebitEquivalent(string $account_type, string $net): string {
    return in_array($account_type, ['asset', 'expense'], true) ? $net : bcmul($net, '-1', 2);
}

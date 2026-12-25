<?php

// ── Sumber buku kas (BE-DSH-02) ───────────────────────────────────────────────
// Satu sumber untuk buku kas, saldo kas di dashboard, dan analytics overview.
// Sebelumnya dashboard menjumlahkan ft.amount tanpa tanda, sehingga pengeluaran terhitung masuk dan
// pembayaran pelunasan (finance_payment) tidak ikut. Sekarang saldo = jumlah signed_amount dari sumber ini.

// Kurs voucher untuk buku kas. Sama dengan helpers/finance_transaction_journal.php: rekening IDR selalu 1,
// rekening valas memakai exchange_rate voucher (NULL/0 memakai 1 sampai di-backfill).
const VOUCHER_RATE_SQL = "IF(COALESCE(UPPER(vcur.currency_name), 'IDR') = 'IDR', 1, COALESCE(NULLIF(ft.exchange_rate, 0), 1))";

// BE-RPT-04: pembayaran valas dikali exchange_rate, sama dengan nilai IDR di jurnal pelunasan.
// v77 (D/E): voucher kas/bank juga dalam IDR. Nilai voucher dikali exchange_rate voucher, dibulatkan
// ke sen seperti baris bank di jurnal (helpers/finance_transaction_journal.php). Rekening IDR: kurs 1.
// Voucher lama tanpa kurs memakai 1 sampai di-backfill (scripts/backfill_voucher_journals.php).
// BE-RPT-07: keterangan (nama akun lawan per voucher) tidak lagi di dalam UNION sebagai subquery
// korelasi per baris. UNION hanya membawa source_id, dan keterangan dihitung sekali dengan agregat
// ini, di-JOIN hanya di query data halaman detail (dan export detailnya).
function buildCashBookDescriptionSql($company_id) {
    return "SELECT ftd2.finance_transaction_id, GROUP_CONCAT(ac2.account_code_name SEPARATOR ', ') AS description
        FROM " . APP_SCHEMA . ".finance_transaction_detail ftd2
        JOIN " . APP_SCHEMA . ".finance_transaction ft2 ON ft2.id = ftd2.finance_transaction_id
            AND ft2.company_id = '$company_id' AND ft2.deleted_at IS NULL
        JOIN " . APP_SCHEMA . ".account_code ac2 ON ac2.id = ftd2.account_code_id
        WHERE ftd2.deleted_at IS NULL
        GROUP BY ftd2.finance_transaction_id";
}

// Setiap baris: bank_account_id, transaction_date, signed_amount (+ masuk, - keluar), dan kolom pendukung.
function buildCashBookUnion($company_id) {
    return "
        SELECT ft.bank_account_id, ft.transaction_date, ft.created_at, ft.voucher_number AS reference_number,
               ft.cheque_number, ft.payee AS party_name, ft.memo,
               ft.id AS source_id, ft.id AS row_id,
               CASE WHEN fc.category_type = 'debit' THEN ROUND(ft.amount * " . VOUCHER_RATE_SQL . ", 2)
                    ELSE -ROUND(ft.amount * " . VOUCHER_RATE_SQL . ", 2) END AS signed_amount
        FROM " . APP_SCHEMA . ".finance_transaction ft
        LEFT JOIN " . APP_SCHEMA . ".bank_account vba ON vba.id = ft.bank_account_id
        LEFT JOIN " . APP_SCHEMA . ".currency vcur ON vcur.id = vba.currency_id
        LEFT JOIN " . APP_SCHEMA . ".finance_category fc ON fc.id = ft.finance_category_id
        WHERE ft.company_id = '$company_id' AND ft.deleted_at IS NULL AND ft.transaction_status = 'posted'

        UNION ALL

        SELECT fp.bank_account_id, fp.payment_date AS transaction_date, fp.created_at, fp.invoice_number AS reference_number,
               fp.cheque_number, COALESCE(s.supplier_name, c.customer_name) AS party_name, fp.memo, NULL AS source_id, fp.id AS row_id,
               CASE WHEN fp.customer_id IS NOT NULL THEN ROUND(fp.paid_amount * " . SQL_KURS_FINANCE_PAYMENT . ", 2) ELSE -ROUND(fp.paid_amount * " . SQL_KURS_FINANCE_PAYMENT . ", 2) END AS signed_amount
        FROM " . APP_SCHEMA . ".finance_payment fp
        LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = fp.supplier_id
        LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = fp.customer_id
        WHERE fp.company_id = '$company_id' AND fp.deleted_at IS NULL AND fp.bank_account_id IS NOT NULL
          AND fp.transaction_status = 'posted'
    ";
}

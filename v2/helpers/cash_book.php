<?php

require_once __DIR__ . '/fx_rate.php'; // SQL_KURS_FINANCE_PAYMENT (dipakai buildCashBookUnion)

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

// Batas tanggal opsional (YYYY-MM-DD, inklusif) dipasang di kedua cabang UNION sebelum agregasi.
// Dengan batas, baris di luar periode tidak dibaca. Tanpa batas, seluruh riwayat dibaca (dipakai untuk
// saldo "sampai sekarang", yang memang butuh semua baris).
function cashBookDateFilterSql(string $col, ?string $date_from, ?string $date_to): string {
    $sql = '';
    if ($date_from !== null) {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_from)) throw new InvalidArgumentException('date_from buku kas harus YYYY-MM-DD');
        $sql .= " AND $col >= '$date_from'";
    }
    if ($date_to !== null) {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_to)) throw new InvalidArgumentException('date_to buku kas harus YYYY-MM-DD');
        $sql .= " AND $col <= '$date_to'";
    }
    return $sql;
}

// Filter satu baris sumber (id voucher atau pembayaran). Dipakai helpers/cash_balance_snapshot.php.
// Id divalidasi sebagai UUID karena nilainya langsung masuk SQL.
function cashBookRowFilterSql(string $col, ?string $row_id): string {
    if ($row_id === null) return '';
    if (!preg_match('/^[0-9a-fA-F-]{36}$/', $row_id)) throw new InvalidArgumentException('row_id buku kas harus UUID');
    return " AND $col = '$row_id'";
}

// Voucher transfer menghasilkan dua baris: kaki keluar (row_id = id voucher) dan kaki masuk di rekening
// tujuan (row_id = id voucher + suffix ini, supaya tetap unik di cash_book_row_ledger). source_id keduanya id voucher.
const CASH_BOOK_TRANSFER_IN_SUFFIX = ':in';
// Voucher / pelunasan yang di-void tetap tercatat di tanggalnya, ditambah baris pembalik di tanggal jurnal void
// (row_id + suffix ini), sama seperti buku besar.
const CASH_BOOK_VOID_SUFFIX = ':v';

// Baris kas yang tidak punya voucher / pelunasan sendiri, dibaca langsung dari jurnalnya: pengembalian kas retur,
// jurnal manual, revaluasi kurs rekening, dan pembalikan otomatis. Rekeningnya ditentukan dari dokumen sumber
// (jurnal manual: rekening tertua yang memakai akun itu), jadi jurnal lain yang kebetulan menyentuh akun yang
// sama tidak ikut. row_id = id baris jurnal, source_id = id jurnal.
// Revaluasi kurs: source_document_id = id baris fx_revaluation (jurnal lama: langsung id rekening). COLLATE wajib,
// karena kolom tabel fx_revaluation memakai collation yang berbeda dari general_journal.
function cashBookJournalBankSql(string $j): string {
    $app = APP_SCHEMA;
    return "CASE $j.source_module
            WHEN 'finance_transaction' THEN (SELECT x.id FROM $app.finance_transaction t
                JOIN $app.bank_account x ON x.id IN (t.bank_account_id, t.transfer_to_bank_account_id) AND x.account_code_id = gjd.account_code_id
                WHERE t.id = $j.source_document_id ORDER BY x.id = t.bank_account_id DESC LIMIT 1)
            WHEN 'finance_payment' THEN (SELECT t.bank_account_id FROM $app.finance_payment t WHERE t.id = $j.source_document_id)
            WHEN 'sales_return' THEN (SELECT t.bank_account_id FROM $app.sales_return t WHERE t.id = $j.source_document_id AND t.refund_method = 'cash_refund')
            WHEN 'purchase_return' THEN (SELECT t.bank_account_id FROM $app.purchase_return t WHERE t.id = $j.source_document_id AND t.refund_method = 'cash_refund')
            WHEN 'fx_revaluation' THEN COALESCE((SELECT r.bank_account_id COLLATE utf8mb4_general_ci FROM $app.fx_revaluation r
                WHERE r.id COLLATE utf8mb4_general_ci = $j.source_document_id LIMIT 1), $j.source_document_id)
            WHEN 'manual_journal' THEN (SELECT x.id FROM $app.bank_account x WHERE x.company_id = $j.company_id AND x.account_code_id = gjd.account_code_id
                ORDER BY x.deleted_at IS NOT NULL, x.created_at, x.id LIMIT 1)
        END";
}

function cashBookJournalSql($company_id, ?string $date_from = null, ?string $date_to = null, ?string $row_id = null): string {
    $app = APP_SCHEMA;
    // Untuk pembalikan otomatis, jenis arus dan rekening mengikuti jurnal asalnya (o), dengan tanda terbalik.
    $module = "COALESCE(o.source_module, gj.source_module)";
    $amount = "IF(o.id IS NULL, gjd.amount, -gjd.amount)";
    return "
        SELECT ba.id AS bank_account_id, gj.transaction_date, gj.created_at, gj.journal_number AS reference_number,
               NULL AS cheque_number, NULL AS party_name, gj.memo,
               gj.id AS source_id, gjd.id AS row_id, gjd.amount AS signed_amount,
               CASE
                   WHEN $module = 'sales_return' THEN 'receipt_customer'
                   WHEN $module = 'purchase_return' THEN 'payment_supplier'
                   WHEN $module = 'finance_payment' THEN IF($amount > 0, 'receipt_customer', 'payment_supplier')
                   WHEN $module = 'fx_revaluation' THEN 'fx_revaluation'
                   WHEN $module = 'finance_transaction' AND EXISTS (SELECT 1 FROM $app.finance_transaction t
                        WHERE t.id = o.source_document_id AND t.transfer_to_bank_account_id IS NOT NULL) THEN 'transfer'
                   ELSE IF($amount > 0, 'other_receipt', 'other_payment')
               END AS flow
        FROM $app.general_journal gj
        JOIN $app.general_journal_detail gjd ON gjd.general_journal_id = gj.id AND gjd.deleted_at IS NULL
        LEFT JOIN $app.general_journal o ON gj.source_module = 'auto_reversal' AND o.id = gj.source_document_id
        JOIN $app.bank_account ba ON ba.company_id = gj.company_id AND ba.account_code_id = gjd.account_code_id
        WHERE gj.company_id = '$company_id' AND gj.deleted_at IS NULL AND gj.transaction_status = 'posted'
          AND gj.source_module IN ('sales_return', 'purchase_return', 'manual_journal', 'fx_revaluation', 'auto_reversal')
          AND ba.id = IF(gj.source_module = 'auto_reversal', " . cashBookJournalBankSql('o') . ", " . cashBookJournalBankSql('gj') . ")"
        . cashBookDateFilterSql('gj.transaction_date', $date_from, $date_to)
        . cashBookRowFilterSql('gj.id', $row_id);
}

// Jurnal pembalik void untuk satu dokumen.
function cashBookVoidJournalSql(string $module, string $doc): string {
    return "v.company_id = $doc.company_id AND v.source_module = '$module' AND v.source_document_id = $doc.id
            AND v.transaction_status = 'posted' AND v.deleted_at IS NULL";
}

// Voucher dan pelunasan. $void = false: baris asli dokumen posted (dan voided yang punya jurnal void).
// $void = true: baris pembalik, bertanggal jurnal void.
function cashBookDocumentSql($company_id, ?string $date_from, ?string $date_to, ?string $row_id, bool $void): string {
    $app    = APP_SCHEMA;
    $sign   = $void ? '-1' : '1';
    $suffix = $void ? CASH_BOOK_VOID_SUFFIX : '';
    $status = fn(string $module, string $doc): string => $void
        ? "$doc.transaction_status = 'voided'"
        : "($doc.transaction_status = 'posted' OR ($doc.transaction_status = 'voided'
              AND EXISTS (SELECT 1 FROM $app.general_journal v WHERE " . cashBookVoidJournalSql($module, $doc) . ")))";
    $join = fn(string $module, string $doc): string => $void
        ? "JOIN $app.general_journal v ON " . cashBookVoidJournalSql($module, $doc)
        : '';
    $date    = fn(string $col): string => $void ? 'v.transaction_date' : $col;
    $created = fn(string $col): string => $void ? 'v.created_at' : $col;

    $voucher = function (string $bank_col, string $row_suffix, string $amount_sql, string $flow_sql, string $extra_where)
            use ($app, $company_id, $date_from, $date_to, $row_id, $sign, $suffix, $status, $join, $date, $created): string {
        return "
        SELECT $bank_col AS bank_account_id, " . $date('ft.transaction_date') . " AS transaction_date, " . $created('ft.created_at') . " AS created_at,
               ft.voucher_number AS reference_number, ft.cheque_number, ft.payee AS party_name, ft.memo,
               ft.id AS source_id, CONCAT(ft.id, '$row_suffix$suffix') AS row_id,
               $sign * ($amount_sql) AS signed_amount, $flow_sql AS flow
        FROM $app.finance_transaction ft
        " . $join('finance_transaction_void', 'ft') . "
        LEFT JOIN $app.bank_account vba ON vba.id = ft.bank_account_id
        LEFT JOIN $app.currency vcur ON vcur.id = vba.currency_id
        LEFT JOIN $app.finance_category fc ON fc.id = ft.finance_category_id
        WHERE ft.company_id = '$company_id' AND ft.deleted_at IS NULL AND " . $status('finance_transaction_void', 'ft') . $extra_where
            . cashBookDateFilterSql($date('ft.transaction_date'), $date_from, $date_to)
            . cashBookRowFilterSql('ft.id', $row_id);
    };

    $nominal = "ROUND(ft.amount * " . VOUCHER_RATE_SQL . ", 2)";
    $out = $voucher('ft.bank_account_id', '',
        "CASE WHEN fc.category_type = 'debit' THEN $nominal ELSE -$nominal END",
        "CASE WHEN ft.transfer_to_bank_account_id IS NOT NULL THEN 'transfer'
              WHEN fc.category_type = 'debit' THEN 'other_receipt' ELSE 'other_payment' END", '');
    $in = $voucher('ft.transfer_to_bank_account_id', CASH_BOOK_TRANSFER_IN_SUFFIX, $nominal, "'transfer'",
        ' AND ft.transfer_to_bank_account_id IS NOT NULL');

    // Biaya bank mengurangi penerimaan dan menambah pengeluaran, dibulatkan terpisah seperti jurnal pelunasan.
    $paid = "ROUND(fp.paid_amount * " . SQL_KURS_FINANCE_PAYMENT . ", 2)";
    $fee  = "ROUND(COALESCE(fp.bank_fee_amount, 0) * " . SQL_KURS_FINANCE_PAYMENT . ", 2)";
    $payment = "
        SELECT fp.bank_account_id, " . $date('fp.payment_date') . " AS transaction_date, " . $created('fp.created_at') . " AS created_at,
               fp.invoice_number AS reference_number, fp.cheque_number, COALESCE(s.supplier_name, c.customer_name) AS party_name, fp.memo,
               NULL AS source_id, CONCAT(fp.id, '$suffix') AS row_id,
               $sign * (CASE WHEN fp.customer_id IS NOT NULL THEN $paid - $fee ELSE -($paid + $fee) END) AS signed_amount,
               IF(fp.customer_id IS NOT NULL, 'receipt_customer', 'payment_supplier') AS flow
        FROM $app.finance_payment fp
        " . $join('finance_payment_void', 'fp') . "
        LEFT JOIN $app.supplier s ON s.id = fp.supplier_id
        LEFT JOIN $app.customer c ON c.id = fp.customer_id
        WHERE fp.company_id = '$company_id' AND fp.deleted_at IS NULL AND fp.bank_account_id IS NOT NULL
          AND " . $status('finance_payment_void', 'fp')
        . cashBookDateFilterSql($date('fp.payment_date'), $date_from, $date_to)
        . cashBookRowFilterSql('fp.id', $row_id);

    return "$out
        UNION ALL
        $in
        UNION ALL
        $payment";
}

// Setiap baris: bank_account_id, transaction_date, signed_amount (+ masuk, - keluar), flow (kelompok arus kas,
// 'transfer' untuk perpindahan antar rekening sendiri), dan kolom pendukung.
// BE-94: pemanggil yang hanya butuh satu periode (buku kas, arus kas, snapshot bulan berjalan) mengirim
// $date_from / $date_to supaya riwayat di luar periode tidak ikut dibaca. $row_id membatasi ke satu voucher,
// pelunasan, atau jurnal.
function buildCashBookUnion($company_id, ?string $date_from = null, ?string $date_to = null, ?string $row_id = null) {
    return cashBookDocumentSql($company_id, $date_from, $date_to, $row_id, false) . "
        UNION ALL
        " . cashBookDocumentSql($company_id, $date_from, $date_to, $row_id, true) . "
        UNION ALL
        " . cashBookJournalSql($company_id, $date_from, $date_to, $row_id) . "
    ";
}

<?php

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/sql_numeric.php';
require_once __DIR__ . '/cash_book.php'; // cashBookJournalSql

// ── Rekonsiliasi rekening koran sederhana (BE-96) ───────────────────────────────
// Mencocokkan baris rekening koran (yang diunggah user) dengan mutasi pembukuan yang sudah posted:
// voucher kas/bank (finance_transaction, termasuk kaki transfer), pelunasan (finance_payment), pengembalian kas
// retur, dan jurnal manual di akun rekening. Dokumen voided, pembalikan otomatis, dan revaluasi kurs tidak ikut
// karena tidak ada mutasi di bank.
// Pencocokan sederhana: tanggal sama persis dan jumlah bertanda sama persis. Setiap mutasi buku hanya
// bisa dicocokkan satu kali. Tidak ada tulisan ke database: hasilnya untuk ditinjau user.
// Versi ini belum menangani selisih tanggal (mis. transfer bank H+1) atau pecahan (satu baris rekening
// koran untuk banyak pelunasan). Itu sisa pekerjaan.

// $statement_lines: [['date' => 'YYYY-MM-DD', 'amount' => '123.45' (bertanda: + masuk, - keluar), 'description' => ...]]
// $book_rows      : [['id' => ..., 'date' => 'YYYY-MM-DD', 'amount' => '...' (bertanda), 'source' => ..., 'reference' => ...]]
// Mengembalikan ['matched' => [...], 'unmatched_statement' => [...], 'unmatched_book' => [...], 'totals' => [...]].
function matchBankStatement(array $statement_lines, array $book_rows): array {
    $book_by_key = [];
    foreach (array_values($book_rows) as $i => $row) {
        $key = $row['date'] . '|' . bcadd((string)$row['amount'], '0', 2);
        $book_by_key[$key][] = $i;
    }

    $matched = [];
    $unmatched_statement = [];
    $used_book = [];
    foreach (array_values($statement_lines) as $line) {
        $amount = bcadd((string)$line['amount'], '0', 2);
        $key    = $line['date'] . '|' . $amount;
        $found  = null;
        foreach ($book_by_key[$key] ?? [] as $idx => $book_index) {
            if (!isset($used_book[$book_index])) {
                $found = $book_index;
                unset($book_by_key[$key][$idx]);
                break;
            }
        }
        if ($found === null) {
            $unmatched_statement[] = $line + ['amount' => $amount];
            continue;
        }
        $used_book[$found] = true;
        $matched[] = ['statement' => $line + ['amount' => $amount], 'book' => $book_rows[$found]];
    }

    $unmatched_book = [];
    foreach (array_values($book_rows) as $i => $row) {
        if (!isset($used_book[$i])) {
            $unmatched_book[] = $row + ['amount' => bcadd((string)$row['amount'], '0', 2)];
        }
    }

    $statement_total = '0.00';
    foreach ($statement_lines as $line) {
        $statement_total = bcadd($statement_total, (string)$line['amount'], 2);
    }
    $book_total = '0.00';
    foreach ($book_rows as $row) {
        $book_total = bcadd($book_total, (string)$row['amount'], 2);
    }

    return [
        'matched'             => $matched,
        'unmatched_statement' => $unmatched_statement,
        'unmatched_book'      => $unmatched_book,
        'totals'              => [
            'statement_total' => $statement_total,
            'book_total'      => $book_total,
            'difference'      => bcsub($statement_total, $book_total, 2),
        ],
    ];
}

// Mutasi pembukuan posted satu rekening dalam rentang tanggal, dengan jumlah bertanda (sisi rekening).
// Kaki transfer masuk ikut sebagai penambahan; kaki transfer keluar lewat category_type 'credit' seperti voucher biasa.
function fetchBankBookRows($conn, string $company_id, string $bank_account_id, string $date_from, string $date_to): array {
    $rows = dbAll($conn, "SELECT 'voucher' AS source, ft.id, ft.transaction_date AS date,
            CASE WHEN fc.category_type = 'debit' THEN ft.amount ELSE -ft.amount END AS amount,
            ft.voucher_number AS reference
        FROM " . APP_SCHEMA . ".finance_transaction ft
        LEFT JOIN " . APP_SCHEMA . ".finance_category fc ON fc.id = ft.finance_category_id
        WHERE ft.bank_account_id = ? AND ft.company_id = ? AND ft.deleted_at IS NULL
          AND ft.transaction_status = 'posted' AND ft.transaction_date BETWEEN ? AND ?
        UNION ALL
        SELECT 'transfer_in' AS source, ft.id, ft.transaction_date AS date, ft.amount AS amount, ft.voucher_number AS reference
        FROM " . APP_SCHEMA . ".finance_transaction ft
        WHERE ft.transfer_to_bank_account_id = ? AND ft.company_id = ? AND ft.deleted_at IS NULL
          AND ft.transaction_status = 'posted' AND ft.transaction_date BETWEEN ? AND ?
        UNION ALL
        SELECT 'payment' AS source, fp.id, fp.payment_date AS date,
            CASE WHEN fp.customer_id IS NOT NULL THEN fp.paid_amount - fp.bank_fee_amount ELSE -(fp.paid_amount + fp.bank_fee_amount) END AS amount,
            fp.invoice_number AS reference
        FROM " . APP_SCHEMA . ".finance_payment fp
        WHERE fp.bank_account_id = ? AND fp.company_id = ? AND fp.deleted_at IS NULL
          AND fp.transaction_status = 'posted' AND fp.paid_amount IS NOT NULL
          AND fp.payment_date BETWEEN ? AND ?
        ORDER BY date ASC", [
            $bank_account_id, $company_id, $date_from, $date_to,
            $bank_account_id, $company_id, $date_from, $date_to,
            $bank_account_id, $company_id, $date_from, $date_to,
        ]);

    $rows = array_merge($rows, fetchBankJournalRows($conn, $company_id, $bank_account_id, $date_from, $date_to));
    usort($rows, fn($a, $b) => strcmp((string)$a['date'], (string)$b['date']));

    foreach ($rows as &$row) {
        $row['amount'] = bcadd((string)$row['amount'], '0', 2);
    }
    unset($row);
    return $rows;
}

// Mutasi buku yang hanya ada sebagai jurnal (source = source_module, id = id jurnal), dalam mata uang rekening:
// rekening IDR memakai nilai jurnal; rekening valas memakai nilai retur, atau jumlah valas jurnal manual.
// $journal_id membatasi ke satu jurnal.
function fetchBankJournalRows($conn, string $company_id, string $bank_account_id, ?string $date_from, ?string $date_to, ?string $journal_id = null): array {
    $app = APP_SCHEMA;
    return dbAll($conn, "SELECT g.source_module AS source, g.id, g.transaction_date AS date,
            SUM(CASE WHEN COALESCE(UPPER(cur.currency_name), 'IDR') = 'IDR' THEN j.signed_amount
                     ELSE COALESCE(gjd.foreign_amount, SIGN(j.signed_amount) * COALESCE(sr.total_amount, pr.total_amount), j.signed_amount) END) AS amount,
            g.journal_number AS reference
        FROM (" . cashBookJournalSql($company_id, $date_from, $date_to, $journal_id) . ") j
        JOIN $app.general_journal g ON g.id = j.source_id
        JOIN $app.general_journal_detail gjd ON gjd.id = j.row_id
        JOIN $app.bank_account ba ON ba.id = j.bank_account_id
        LEFT JOIN $app.currency cur ON cur.id = ba.currency_id
        LEFT JOIN $app.sales_return sr ON g.source_module = 'sales_return' AND sr.id = g.source_document_id
        LEFT JOIN $app.purchase_return pr ON g.source_module = 'purchase_return' AND pr.id = g.source_document_id
        WHERE j.bank_account_id = ? AND g.source_module IN ('sales_return', 'purchase_return', 'manual_journal')
        GROUP BY g.source_module, g.id, g.transaction_date, g.journal_number", [$bank_account_id]);
}

// ── Aturan pencocokan rekening koran (R2-BE-96) ───────────────────────────────
// Satu baris rekening koran boleh dicocokkan ke banyak dokumen buku (pecahan). Syarat:
//  - jumlah semua dokumen harus sama persis dengan jumlah baris (bertanda);
//  - tanggal tiap dokumen tidak boleh berbeda lebih dari $tolerance_days hari dari tanggal baris;
//  - dokumen tidak boleh duplikat dalam satu permintaan.
// Keterikatan satu dokumen ke satu baris saja dijaga di database (uq_bsm_document).
const BANK_MATCH_MAX_TOLERANCE_DAYS = 7;
const BANK_MATCH_MAX_DOCUMENTS      = 50;

// $docs: [['document_type' => ..., 'document_id' => ..., 'date' => 'Y-m-d', 'amount' => '1234.00'], ...]
// Mengembalikan null kalau boleh dicocokkan, atau ['code' => HTTP, 'message' => ...] untuk galat pertama.
function bankMatchProblem(string $line_date, string $line_amount, int $tolerance_days, array $docs): ?array {
    if ($tolerance_days < 0 || $tolerance_days > BANK_MATCH_MAX_TOLERANCE_DAYS) {
        return ['code' => 400, 'message' => 'tolerance_days harus 0 sampai ' . BANK_MATCH_MAX_TOLERANCE_DAYS];
    }
    if (count($docs) === 0) {
        return ['code' => 400, 'message' => 'Pilih minimal satu dokumen buku'];
    }
    if (count($docs) > BANK_MATCH_MAX_DOCUMENTS) {
        return ['code' => 400, 'message' => 'Maksimal ' . BANK_MATCH_MAX_DOCUMENTS . ' dokumen dalam satu pencocokan'];
    }
    $seen  = [];
    $total = '0';
    $line  = new DateTimeImmutable(substr($line_date, 0, 10));
    foreach ($docs as $doc) {
        $key = $doc['document_type'] . '|' . $doc['document_id'];
        if (isset($seen[$key])) {
            return ['code' => 400, 'message' => 'Dokumen yang sama dipilih lebih dari sekali'];
        }
        $seen[$key] = true;
        $days = abs((int)$line->diff(new DateTimeImmutable(substr($doc['date'], 0, 10)))->format('%a'));
        if ($days > $tolerance_days) {
            return ['code' => 422, 'message' => 'Tanggal mutasi buku berbeda lebih dari ' . $tolerance_days . ' hari dari baris rekening koran'];
        }
        $total = bcadd($total, bcadd((string)$doc['amount'], '0', 2), 2);
    }
    if (bccomp($total, bcadd($line_amount, '0', 2), 2) !== 0) {
        return ['code' => 422, 'message' => 'Jumlah dokumen (' . $total . ') tidak sama dengan jumlah baris rekening koran (' . bcadd($line_amount, '0', 2) . ')'];
    }
    return null;
}

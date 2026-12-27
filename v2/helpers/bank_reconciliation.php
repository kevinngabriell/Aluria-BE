<?php

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/sql_numeric.php';
require_once __DIR__ . '/cash_book.php'; // buildCashBookUnion

// ── Rekonsiliasi rekening koran sederhana (BE-96) ───────────────────────────────
// Mencocokkan baris rekening koran (yang diunggah user) dengan mutasi Buku Kas rekening itu. Sumbernya sama
// (buildCashBookUnion), jadi jumlah mutasi buku di sini sama dengan Buku Kas untuk rekening dan periode yang sama:
// voucher, kaki transfer, pelunasan, pengembalian kas retur, jurnal manual, dan pembalikan otomatis. Dokumen yang
// di-void tampil sebagai dua baris: baris asli di tanggalnya, dan baris pembalik di tanggal jurnal void.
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

// SQL baris Buku Kas dengan identitas dokumennya, untuk satu rekening (parameter bind: bank_account_id).
// $company_id sudah di-escape. $row_id (opsional) membatasi ke satu voucher, pelunasan, atau jurnal.
//
// Dokumen yang dicocokkan (document_type, id):
//   voucher / transfer_in           finance_transaction, id voucher
//   payment                         finance_payment, id pelunasan
//   *_void                          general_journal, id jurnal void. Baris asli dan pembaliknya dicocokkan terpisah.
//   retur, jurnal manual, pembalikan otomatis   general_journal, id jurnal
//
// Jumlah: rekening IDR memakai nilai rupiah Buku Kas (pelunasan faktur valas sudah dikali kurs). Rekening valas memakai
// mata uang rekening, sama dengan rekening korannya. Revaluasi kurs di rekening valas tidak ikut, karena
// hanya mengubah nilai rupiahnya dan tidak ada valas yang bergerak.
function bankBookRowsSql(string $company_id, ?string $date_from, ?string $date_to, ?string $row_id = null): string {
    $app     = APP_SCHEMA;
    $void    = "u.row_id LIKE '%" . CASH_BOOK_VOID_SUFFIX . "'";
    $doc_id  = "SUBSTRING_INDEX(u.row_id, ':', 1)";
    $module  = "COALESCE(o.source_module, g.source_module)";
    $foreign = "COALESCE(UPPER(cur.currency_name), 'IDR') <> 'IDR'";
    $payment = fn(string $p): string => "ABS(COALESCE($p.paid_amount, 0) + IF($p.customer_id IS NOT NULL, -1, 1) * COALESCE($p.bank_fee_amount, 0))";
    return "SELECT CASE WHEN ft.id IS NOT NULL
                     THEN CONCAT(IF(u.row_id LIKE '%" . CASH_BOOK_TRANSFER_IN_SUFFIX . "%', 'transfer_in', 'voucher'), IF($void, '_void', ''))
                 WHEN fp.id IS NOT NULL THEN IF($void, 'payment_void', 'payment')
                 ELSE g.source_module END AS source,
            CASE WHEN $void THEN v.id ELSE COALESCE(ft.id, fp.id, g.id) END AS id,
            CASE WHEN $void OR g.id IS NOT NULL THEN 'general_journal'
                 WHEN ft.id IS NOT NULL THEN 'finance_transaction' ELSE 'finance_payment' END AS document_type,
            u.transaction_date AS date, u.reference_number AS reference,
            CASE WHEN NOT ($foreign) THEN u.signed_amount
                 WHEN ft.id IS NOT NULL THEN SIGN(u.signed_amount) * ft.amount
                 WHEN fp.id IS NOT NULL THEN SIGN(u.signed_amount) * {$payment('fp')}
                 ELSE COALESCE(gjd.foreign_amount,
                     -(SELECT SUM(od.foreign_amount) FROM $app.general_journal_detail od
                         WHERE od.general_journal_id = o.id AND od.account_code_id = gjd.account_code_id AND od.deleted_at IS NULL),
                     SIGN(u.signed_amount) * COALESCE(sr.total_amount, pr.total_amount, oft.amount, IF(ofp.id IS NULL, NULL, {$payment('ofp')})),
                     u.signed_amount) END AS amount
        FROM (" . buildCashBookUnion($company_id, $date_from, $date_to, $row_id) . ") u
        JOIN $app.bank_account ba ON ba.id = u.bank_account_id
        LEFT JOIN $app.currency cur ON cur.id = ba.currency_id
        LEFT JOIN $app.finance_transaction ft ON ft.id = u.source_id
        LEFT JOIN $app.finance_payment fp ON u.source_id IS NULL AND fp.id = $doc_id
        LEFT JOIN $app.general_journal v ON $void AND v.company_id = ba.company_id AND v.source_document_id = $doc_id
             AND v.source_module = IF(u.source_id IS NULL, 'finance_payment_void', 'finance_transaction_void')
             AND v.transaction_status = 'posted' AND v.deleted_at IS NULL
        LEFT JOIN $app.general_journal g ON g.id = u.source_id
        LEFT JOIN $app.general_journal_detail gjd ON g.id IS NOT NULL AND gjd.id = u.row_id
        LEFT JOIN $app.general_journal o ON g.source_module = 'auto_reversal' AND o.id = g.source_document_id
        LEFT JOIN $app.sales_return sr ON $module = 'sales_return' AND sr.id = COALESCE(o.source_document_id, g.source_document_id)
        LEFT JOIN $app.purchase_return pr ON $module = 'purchase_return' AND pr.id = COALESCE(o.source_document_id, g.source_document_id)
        LEFT JOIN $app.finance_transaction oft ON o.source_module = 'finance_transaction' AND oft.id = o.source_document_id
        LEFT JOIN $app.finance_payment ofp ON o.source_module = 'finance_payment' AND ofp.id = o.source_document_id
        WHERE u.bank_account_id = ? AND u.signed_amount <> 0
          AND NOT ($foreign AND COALESCE($module, '') = 'fx_revaluation')";
}

// Menggabungkan baris dari dokumen yang sama (jurnal manual bisa menyentuh satu rekening di beberapa baris),
// karena rekening koran dicocokkan per dokumen. Diurutkan menurut tanggal.
function groupBankBookRows(array $rows): array {
    $grouped = [];
    foreach ($rows as $row) {
        $key = $row['document_type'] . '|' . $row['id'];
        if (isset($grouped[$key])) {
            $grouped[$key]['amount'] = bcadd($grouped[$key]['amount'], (string)$row['amount'], 2);
            continue;
        }
        $row['date']   = substr((string)$row['date'], 0, 10);
        $row['amount'] = bcadd((string)$row['amount'], '0', 2);
        $grouped[$key] = $row;
    }
    $grouped = array_values(array_filter($grouped, fn($row) => bccomp($row['amount'], '0', 2) !== 0));
    usort($grouped, fn($a, $b) => strcmp($a['date'], $b['date']));
    return $grouped;
}

// Mutasi buku satu rekening dalam rentang tanggal. Kolom: source, id, document_type, date, reference, amount (bertanda).
function fetchBankBookRows($conn, string $company_id, string $bank_account_id, string $date_from, string $date_to): array {
    return groupBankBookRows(dbAll($conn, bankBookRowsSql($company_id, $date_from, $date_to), [$bank_account_id]));
}

// Mutasi buku satu dokumen di rekening itu, atau null bila dokumennya tidak punya mutasi di sana.
// Jurnal void dicari lewat dokumen yang dibatalkannya.
function fetchBankBookDocument($conn, string $company_id, string $bank_account_id, string $document_type, string $document_id): ?array {
    $row_id = $document_id;
    if ($document_type === 'general_journal') {
        $journal = dbOne($conn, "SELECT source_module, source_document_id FROM " . APP_SCHEMA . ".general_journal
            WHERE id = ? AND company_id = ? AND transaction_status = 'posted' AND deleted_at IS NULL LIMIT 1", [$document_id, $company_id]);
        if (!$journal) return null;
        if (in_array($journal['source_module'], ['finance_transaction_void', 'finance_payment_void'], true)) {
            $row_id = (string)$journal['source_document_id'];
        }
    }
    $rows = groupBankBookRows(dbAll($conn, bankBookRowsSql($company_id, null, null, $row_id), [$bank_account_id]));
    foreach ($rows as $row) {
        if ($row['document_type'] === $document_type && $row['id'] === $document_id) return $row;
    }
    return null;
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

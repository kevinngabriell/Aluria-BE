<?php

require_once __DIR__ . '/general_journal.php';
require_once __DIR__ . '/sql_numeric.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/business_rule.php';

// ── Jurnal voucher kas/bank (D, C) ───────────────────────────────────────────
// Nilai voucher (finance_transaction.amount dan finance_transaction_detail.amount) dinyatakan dalam
// mata uang rekening bank. Buku besar dan laporan selalu IDR, jadi setiap baris dikonversi dengan
// finance_transaction.exchange_rate (1 untuk rekening IDR) saat voucher di-approve dan diposting.
//
// Tanda mengikuti general_journal: amount positif = menambah saldo normal akun.
//   - Sisi bank (asset): kas masuk (category_type 'debit') = +, kas keluar ('credit') = -.
//   - Sisi lawan: tanda per baris = (kas keluar) === (saldo normal akun debit), lihat buildVoucherJournalLines().
//     Contoh: kas keluar untuk beban = +, kas keluar untuk hutang PPh 21 = -.
// Pembulatan per baris ke sen. Selisih pembulatan dimasukkan ke sisi lawan terbesar, jadi tidak
// perlu akun selisih kurs untuk voucher.

class VoucherJournalException extends RuntimeException {}

// Kurs voucher yang akan disimpan. Rekening IDR selalu 1. Rekening valas wajib kurs > 0.
// $currency_name = currency.currency_name (label ISO: IDR, USD, ...). currency_code berisi id internal
// (IDR = '604' di data sekarang), jadi tidak bisa dipakai untuk mengenali rupiah.
// Mengembalikan string desimal, atau null kalau input tidak valid.
function financeTransactionRateSql(?string $currency_name, $input_rate): ?string {
    if (strtoupper((string)$currency_name) === '' || strtoupper((string)$currency_name) === 'IDR') {
        return '1';
    }
    if ($input_rate === null || $input_rate === '' || !isSqlDecimal($input_rate, false)) {
        return null;
    }
    $rate = (string)$input_rate;
    return bccomp($rate, '0', 6) > 0 ? $rate : null;
}

// $details: [['account_code_id' => ..., 'amount' => ..., 'account_type' => ...], ...]
// Mengembalikan baris siap pakai untuk postGeneralJournalEntry().
function buildVoucherJournalLines(string $bank_account_code_id, string $voucher_amount, string $exchange_rate, string $category_type, array $details): array {
    if (!in_array($category_type, ['debit', 'credit'], true)) {
        throw new VoucherJournalException("category_type tidak dikenal: $category_type");
    }
    if (bccomp($exchange_rate, '0', 6) <= 0) {
        throw new VoucherJournalException('exchange_rate voucher harus lebih besar dari 0');
    }
    if (!$details) {
        throw new VoucherJournalException('Voucher tidak punya detail akun');
    }

    $bank_idr  = roundMoneyHalfUp(bcmul($voucher_amount, $exchange_rate, 6), 2);
    $bank_line = $category_type === 'debit' ? $bank_idr : bcmul($bank_idr, '-1', 2);

    // Tanda per baris (D10): positif bila baris ini menambah saldo normal akunnya. Tanda ditentukan
    // oleh arah kas (credit = kas keluar) dibandingkan dengan saldo normal akun baris itu, jadi beban
    // pada kas keluar = +, sedangkan hutang/ekuitas/pendapatan pada kas keluar = -.
    $counters = [];
    foreach ($details as $detail) {
        $debit_normal = in_array($detail['account_type'], ['asset', 'expense'], true);
        $sign         = (($category_type === 'credit') === $debit_normal) ? '1' : '-1';
        $magnitude    = roundMoneyHalfUp(bcmul((string)$detail['amount'], $exchange_rate, 6), 2);
        $counters[] = [
            'account_code_id' => (string)$detail['account_code_id'],
            'amount'          => bcmul($magnitude, $sign, 2),
            'debit_normal'    => $debit_normal,
        ];
    }

    // Jumlah dalam bentuk debit-equivalent harus nol. Selisihnya (sen) dibebankan ke baris lawan
    // dengan nilai absolut terbesar. Penyesuaian dilakukan pada nilai bertanda, sehingga arah
    // debit/kredit baris itu tetap benar.
    $debit_sum = $bank_line;
    foreach ($counters as $counter) {
        $debit_sum = bcadd($debit_sum, $counter['debit_normal'] ? $counter['amount'] : bcmul($counter['amount'], '-1', 2), 2);
    }
    if (bccomp($debit_sum, '0', 2) !== 0) {
        $largest = 0;
        foreach ($counters as $i => $counter) {
            if (bccomp(ltrim($counter['amount'], '-'), ltrim($counters[$largest]['amount'], '-'), 2) > 0) $largest = $i;
        }
        $counter = &$counters[$largest];
        $counter['amount'] = $counter['debit_normal']
            ? bcsub($counter['amount'], $debit_sum, 2)
            : bcadd($counter['amount'], $debit_sum, 2);
        unset($counter);
    }

    $lines = [['account_code_id' => $bank_account_code_id, 'amount' => $bank_line]];
    foreach ($counters as $counter) {
        $lines[] = ['account_code_id' => $counter['account_code_id'], 'amount' => $counter['amount']];
    }
    return $lines;
}

// ── Jenis kategori voucher (BE-96) ───────────────────────────────────────────
// voucher_kind dari finance_category. 'standard' = perilaku lama (akun detail bebas).
//   advance   : uang muka, detail harus akun asset (piutang uang muka / panjar).
//   bank_fee  : biaya bank, detail harus akun expense.
//   tax_remit : setor PPh (atau pajak lain), detail harus akun liability (hutang pajak).
//   transfer  : transfer antar rekening. Tidak punya detail; kakinya rekening asal dan rekening tujuan.
const FINANCE_VOUCHER_KINDS = ['standard', 'advance', 'bank_fee', 'tax_remit', 'transfer', 'customer_advance'];

const FINANCE_VOUCHER_KIND_DETAIL_TYPE = [
    'advance'   => 'asset',
    'bank_fee'  => 'expense',
    'tax_remit' => 'liability',
    'customer_advance' => 'liability', // R2-BE-96: uang muka pelanggan (akun default is_default_customer_advance)
];

// Jenis voucher dari kategori. Kategori tidak ada atau nilainya tidak dikenal = 'standard'.
function financeVoucherKindOf($conn, ?string $finance_category_id): string {
    if ($finance_category_id === null || trim($finance_category_id) === '') {
        return 'standard';
    }
    $row = dbOne($conn, "SELECT voucher_kind FROM " . APP_SCHEMA . ".finance_category WHERE id = ? AND deleted_at IS NULL LIMIT 1", [$finance_category_id]);
    $kind = (string)($row['voucher_kind'] ?? 'standard');
    return in_array($kind, FINANCE_VOUCHER_KINDS, true) ? $kind : 'standard';
}

// Memastikan jenis akun detail sesuai jenis voucher. $detail_types: daftar account_type tiap detail, berurutan.
// Melempar BusinessRuleException (400) dengan pesan yang bisa ditampilkan ke user.
function assertVoucherKindDetailTypes(string $kind, array $detail_types): void {
    if (!isset(FINANCE_VOUCHER_KIND_DETAIL_TYPE[$kind])) {
        return;
    }
    $expected = FINANCE_VOUCHER_KIND_DETAIL_TYPE[$kind];
    foreach ($detail_types as $i => $type) {
        if ($type !== $expected) {
            $n = $i + 1;
            throw new BusinessRuleException("Voucher jenis $kind hanya boleh memakai akun bertipe $expected (detail $n bertipe $type)", 400);
        }
    }
}

// Jurnal transfer antar rekening: kredit rekening asal, debit rekening tujuan, nilai sama. Seimbang by construction.
// Hanya untuk dua rekening dengan mata uang yang sama, jadi kurs yang dipakai sama untuk kedua kaki.
// Mengembalikan baris siap pakai untuk postGeneralJournalEntry().
function buildTransferJournalLines(string $from_account_code_id, string $to_account_code_id, string $voucher_amount, string $exchange_rate): array {
    if (bccomp($exchange_rate, '0', 6) <= 0) {
        throw new VoucherJournalException('exchange_rate voucher harus lebih besar dari 0');
    }
    $idr = roundMoneyHalfUp(bcmul($voucher_amount, $exchange_rate, 6), 2);
    return [
        ['account_code_id' => $from_account_code_id, 'amount' => bcmul($idr, '-1', 2), 'memo' => 'Transfer keluar'],
        ['account_code_id' => $to_account_code_id,   'amount' => $idr,                 'memo' => 'Transfer masuk'],
    ];
}

// Memposting jurnal untuk satu voucher yang sudah posted. Idempoten: kalau sudah ada jurnal aktif
// untuk voucher ini, tidak diposting ulang. Wajib dipanggil di dalam transaksi pemanggil.
// Mengembalikan id jurnal, atau null kalau sudah pernah diposting.
function postFinanceTransactionJournal($conn, string $company_id, string $finance_transaction_id, string $username): ?string {
    $existing = dbOne($conn, "SELECT id FROM " . APP_SCHEMA . ".general_journal
        WHERE company_id = ? AND source_module = 'finance_transaction' AND source_document_id = ? AND deleted_at IS NULL LIMIT 1",
        [$company_id, $finance_transaction_id]);
    if ($existing) return null;

    $voucher = dbOne($conn, "SELECT ft.voucher_number, ft.transaction_date, ft.amount, ft.exchange_rate, ft.memo,
            ft.transfer_to_bank_account_id, fc.voucher_kind,
            ba.account_code_id AS bank_account_code_id, fc.category_type, cur.currency_name
        FROM " . APP_SCHEMA . ".finance_transaction ft
        JOIN " . APP_SCHEMA . ".bank_account ba ON ba.id = ft.bank_account_id
        LEFT JOIN " . APP_SCHEMA . ".finance_category fc ON fc.id = ft.finance_category_id
        LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = ba.currency_id
        WHERE ft.id = ? AND ft.company_id = ? AND ft.deleted_at IS NULL LIMIT 1", [$finance_transaction_id, $company_id]);
    if (!$voucher) {
        throw new VoucherJournalException('Voucher tidak ditemukan saat posting jurnal');
    }
    if (!$voucher['bank_account_code_id']) {
        throw new VoucherJournalException('Rekening bank belum dipetakan ke akun GL (account_code_id), sehingga voucher tidak bisa diposting.');
    }

    $currency = strtoupper((string)($voucher['currency_name'] ?? 'IDR'));
    if ($currency === '' || $currency === 'IDR') {
        $rate = '1'; // rekening IDR: kurs yang tersimpan diabaikan
    } else {
        $rate = $voucher['exchange_rate'];
        if ($rate === null || bccomp((string)$rate, '0', 6) <= 0) {
            throw new VoucherJournalException("exchange_rate wajib diisi untuk voucher rekening $currency.");
        }
        $rate = (string)$rate;
    }

    $label = $voucher['voucher_number'] ?: $finance_transaction_id;

    // BE-96: transfer antar rekening. Satu dokumen, dua kaki (rekening asal dan tujuan), jurnal seimbang.
    if (!empty($voucher['transfer_to_bank_account_id'])) {
        $to = dbOne($conn, "SELECT ba.account_code_id, cur.currency_name
            FROM " . APP_SCHEMA . ".bank_account ba
            LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = ba.currency_id
            WHERE ba.id = ? AND ba.company_id = ? AND ba.deleted_at IS NULL LIMIT 1", [$voucher['transfer_to_bank_account_id'], $company_id]);
        if (!$to || !$to['account_code_id']) {
            throw new VoucherJournalException('Rekening tujuan transfer belum dipetakan ke akun GL');
        }
        $to_currency = strtoupper((string)($to['currency_name'] ?? 'IDR')) ?: 'IDR';
        if ($to_currency !== $currency) {
            throw new VoucherJournalException("Transfer hanya boleh antar rekening dengan mata uang sama ($currency vs $to_currency)");
        }
        $lines = buildTransferJournalLines((string)$voucher['bank_account_code_id'], (string)$to['account_code_id'],
            (string)$voucher['amount'], (string)$rate);
        $memo = "Transfer antar rekening $label" . ($currency !== 'IDR' ? " (valas $currency @ kurs $rate)" : '');
        return postGeneralJournalEntry($conn, $company_id, substr((string)$voucher['transaction_date'], 0, 10), $memo,
            'finance_transaction', $finance_transaction_id, $lines, $username);
    }

    $details = dbAll($conn, "SELECT ftd.account_code_id, ftd.amount, ac.account_type
        FROM " . APP_SCHEMA . ".finance_transaction_detail ftd
        JOIN " . APP_SCHEMA . ".account_code ac ON ac.id = ftd.account_code_id
        WHERE ftd.finance_transaction_id = ? AND ftd.deleted_at IS NULL", [$finance_transaction_id]);

    $lines = buildVoucherJournalLines((string)$voucher['bank_account_code_id'], (string)$voucher['amount'], (string)$rate,
        (string)$voucher['category_type'], $details);

    $memo  = "Voucher kas/bank $label" . ($currency !== 'IDR' ? " (valas $currency @ kurs $rate)" : '');
    return postGeneralJournalEntry($conn, $company_id, substr((string)$voucher['transaction_date'], 0, 10), $memo,
        'finance_transaction', $finance_transaction_id, $lines, $username);
}

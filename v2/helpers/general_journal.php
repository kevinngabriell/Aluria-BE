<?php

// Non-cash accrual posting, decoupled from the bank-account-centric
// finance_transaction/finance_transaction_detail cash book (that table requires
// a real bank_account_id — see v33 migration doc for why a separate mechanism
// was needed). Sign convention matches finance_transaction_detail exactly:
// positive amount increases the account's own natural balance (debit-normal
// for asset/expense, credit-normal for liability/equity/revenue).

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/accounting_period.php'; // BE-TRX-21: periode tertutup tidak boleh diposting
require_once __DIR__ . '/document_common.php';
require_once __DIR__ . '/document_number.php';

/**
 * Nomor jurnal JU-{KODE}-{YYYYMM}-{seq}. Dipanggil di dalam txBegin() posting, sehingga counter
 * ikut rollback bila posting gagal (tidak ada nomor bolong).
 */
function allocateJournalNumber($conn, string $company_id, string $transaction_date, string $username): string {
    $code = getCompanyCode($conn, $company_id);
    if ($code === null || $code === '') {
        throw new RuntimeException("Kode perusahaan belum diatur (app_company.company_code); nomor jurnal tidak bisa dibuat");
    }
    $period   = str_replace('-', '', substr($transaction_date, 0, 7));
    $template = "JU-$code-$period-{seq}";
    return allocateDocumentNumber($conn, $company_id, 'general_journal', DOCUMENT_NUMBER_NO_TYPE, $template, 5, $username);
}

// Kolom flag di account_code yang boleh dipakai sebagai nama kolom dinamis (BE-CORE-25).
// Nama kolom tidak bisa di-bind, jadi hanya dari daftar ini.
const DEFAULT_ACCOUNT_FLAG_COLUMNS = [
    'is_default_receivable',
    'is_default_payable',
    'is_default_sales_revenue',
    'is_default_purchase_expense',
    'is_default_exchange_difference',
    'is_default_payment_discount', // v71 (BE-TRX-08): diskon pelunasan, tipe expense
    'is_default_withholding_receivable', // R2-BE-96: PPh 23/4(2) dibayar dimuka (pelanggan memotong), tipe asset
    'is_default_withholding_payable',    // R2-BE-96: hutang PPh yang kita potong dari supplier, tipe liability
    'is_default_bank_fee',               // R2-BE-96: biaya admin bank pelunasan, tipe expense
    'is_default_customer_advance',        // R2-BE-96: uang muka pelanggan (liabilitas), dipakai penerimaan dan pelunasan dari uang muka
];

function getDefaultAccountCode($conn, $company_id, string $flag_column): ?array {
    if (!in_array($flag_column, DEFAULT_ACCOUNT_FLAG_COLUMNS, true)) {
        throw new InvalidArgumentException("Unknown default account flag: $flag_column");
    }
    return dbOne($conn, "SELECT id, account_code, account_code_name, account_type
            FROM " . APP_SCHEMA . ".account_code
            WHERE company_id = ? AND $flag_column = 1 AND is_active = 1 AND deleted_at IS NULL
            LIMIT 1", [$company_id]);
}

// BE-TRX-13: daftar flag default yang belum diatur perusahaan. Dipakai untuk menolak approval
// di muka (422) daripada meng-approve dokumen yang jurnalnya diam-diam tidak terbentuk.
function findMissingDefaultAccounts($conn, $company_id, array $flag_columns): array {
    $missing = [];
    foreach ($flag_columns as $flag_column) {
        if (!getDefaultAccountCode($conn, $company_id, $flag_column)) {
            $missing[] = $flag_column;
        }
    }
    return $missing;
}

function postGeneralJournalEntry($conn, $company_id, $transaction_date, $memo, $source_module, $source_document_id, array $lines, $username): string {
    if (count($lines) < 2) {
        throw new Exception('A general journal entry requires at least 2 lines');
    }

    // BE-TRX-21: posting ke periode yang sudah ditutup ditolak (409).
    assertAccountingPeriodOpen($conn, (string)$company_id, (string)$transaction_date);

    $account_code_ids = array_values(array_map(fn($line) => (string)$line['account_code_id'], $lines));
    $placeholders     = implode(',', array_fill(0, count($account_code_ids), '?'));
    $type_rows = dbAll($conn, "SELECT id, account_type FROM " . APP_SCHEMA . ".account_code
            WHERE id IN ($placeholders) AND company_id = ? AND deleted_at IS NULL",
            [...$account_code_ids, $company_id]);
    $account_types = [];
    foreach ($type_rows as $row) {
        $account_types[$row['id']] = $row['account_type'];
    }

    // BE-TRX-12: seluruh validasi dan penyimpanan nominal memakai bcmath (string, skala MONEY_SCALE).
    // Float tidak dipakai karena (string) atas float kehilangan sen pada nilai besar dan bisa
    // menghasilkan notasi ilmiah yang membuat bcmath melempar ValueError.
    $debit_equivalent_sum = bcadd('0', '0', MONEY_SCALE);
    $normalized_amounts   = [];
    foreach ($lines as $idx => $line) {
        if (!isset($account_types[$line['account_code_id']])) {
            throw new Exception("Account code not found: {$line['account_code_id']}");
        }
        $amount = roundMoneyHalfUp(trim((string)$line['amount']), MONEY_SCALE);
        $normalized_amounts[$idx] = $amount;
        $is_debit_normal          = in_array($account_types[$line['account_code_id']], ['asset', 'expense'], true);
        $debit_equivalent_sum     = bcadd($debit_equivalent_sum, $is_debit_normal ? $amount : bcmul($amount, '-1', MONEY_SCALE), MONEY_SCALE);
    }

    if (bccomp($debit_equivalent_sum, '0', MONEY_SCALE) !== 0) {
        throw new Exception("Unbalanced general journal entry: debit-equivalent sum is $debit_equivalent_sum, expected 0");
    }

    $general_journal_id = generateUUID();
    $now                = date('Y-m-d H:i:s');

    // Jurnal ikut atomik dengan dokumen pemanggil (BE-CORE-04). Kalau caller sudah
    // membuka txBegin(), ini menjadi SAVEPOINT; kalau tidak, ini transaksi sendiri.
    txBegin($conn);
    try {
        // BE-TRX-21 (journal_number): JU-{KODE}-{YYYYMM}-{seq}, reset per bulan. Counter ikut transaksi ini.
        $journal_number = allocateJournalNumber($conn, (string)$company_id, (string)$transaction_date, $username);

        dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".general_journal
                (id, company_id, journal_number, transaction_date, memo, source_module, source_document_id, transaction_status, created_by, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'posted', ?, ?)",
                [$general_journal_id, $company_id, $journal_number, (string)$transaction_date, $memo, $source_module, $source_document_id, $username, $now]);

        foreach ($lines as $idx => $line) {
            $detail_id     = generateUUID();
            $amount        = $normalized_amounts[$idx];
            $line_memo     = isset($line['memo']) && trim($line['memo']) !== '' ? (string)$line['memo'] : null;

            // BE-91: jumlah valas (foreign_amount) hanya ditulis bila ada, supaya baris biasa tetap seperti sebelumnya.
            // Tanda foreign_amount mengikuti amount (positif = menambah saldo normal akun).
            if (isset($line['foreign_amount']) && $line['foreign_amount'] !== null && $line['foreign_amount'] !== '') {
                dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".general_journal_detail
                        (id, general_journal_id, account_code_id, amount, foreign_amount, memo, created_by, created_at)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                        [$detail_id, $general_journal_id, (string)$line['account_code_id'], $amount, (string)$line['foreign_amount'], $line_memo, $username, $now]);
            } else {
                dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".general_journal_detail
                        (id, general_journal_id, account_code_id, amount, memo, created_by, created_at)
                        VALUES (?, ?, ?, ?, ?, ?, ?)",
                        [$detail_id, $general_journal_id, (string)$line['account_code_id'], $amount, $line_memo, $username, $now]);
            }
        }

        // R2-BE-94: jurnal yang menambah atau membalik baris buku kas disinkronkan ke snapshot saldo di sini.
        // Voucher dan pelunasan disinkronkan di titik tulis dokumennya; void-nya baru lengkap setelah jurnal ini.
        $is_void = in_array($source_module, ['finance_transaction_void', 'finance_payment_void'], true);
        if ($is_void || in_array($source_module, ['sales_return', 'purchase_return', 'manual_journal', 'fx_revaluation', 'auto_reversal'], true)) {
            require_once __DIR__ . '/cash_balance_snapshot.php';
            cashBalanceSyncRow($conn, (string)$company_id, (string)($is_void ? $source_document_id : $general_journal_id));
        }
    } catch (Throwable $e) {
        txRollback($conn);
        throw $e;
    }
    txCommit($conn);
    return $general_journal_id;
}

/*
 * Transaksi re-entrant untuk alur yang (langsung atau tidak langsung) memanggil
 * postGeneralJournalEntry() (BE-CORE-04 / BE-TRX-02).
 *
 * Pasangan wajib: txBegin → txCommit, atau txBegin → txRollback. Pemanggil yang juga
 * memanggil helper jurnal harus memakai pasangan ini, BUKAN $conn->begin_transaction()
 * mentah: START TRANSACTION kedua meng-commit transaksi luar secara implisit di MySQL.
 *
 * Level 1 memakai BEGIN / COMMIT / ROLLBACK. Level 2 dan seterusnya memakai SAVEPOINT,
 * sehingga kegagalan di dalam hanya membatalkan bagian itu. Exception tetap naik dan
 * caller level 1 yang memutuskan rollback penuh.
 *
 * Status tiap koneksi disimpan di WeakMap, bukan properti dinamis, karena project ini
 * mengubah warning jadi exception dan PHP 8.2+ memberi deprecation untuk properti dinamis.
 */
function txStacks(): WeakMap {
    static $stacks = null;
    return $stacks ??= new WeakMap();
}

/*
 * Antrean efek samping yang harus berjalan SETELAH commit terluar (BE-TRX-19): notifikasi,
 * WhatsApp, dan sejenisnya. Di dalam transaksi, callback ditampung; savepoint yang di-rollback
 * membuang callback yang ia daftarkan; commit terluar menjalankan sisanya. Di luar transaksi,
 * callback langsung dijalankan. Kegagalan callback hanya dicatat, tidak membatalkan dokumen.
 */
function txHooks(): WeakMap {
    static $hooks = null;
    return $hooks ??= new WeakMap();
}

function txInProgress(mysqli $conn): bool {
    return count(txStacks()[$conn] ?? []) > 0;
}

function txAfterCommit(mysqli $conn, callable $fn): void {
    if (!txInProgress($conn)) {
        $fn();
        return;
    }
    $hooks = txHooks();
    $state = $hooks[$conn] ?? ['fns' => [], 'marks' => []];
    $state['fns'][] = $fn;
    $hooks[$conn] = $state;
}

function txHookMark(mysqli $conn): void {
    $hooks = txHooks();
    $state = $hooks[$conn] ?? ['fns' => [], 'marks' => []];
    $state['marks'][] = count($state['fns']);
    $hooks[$conn] = $state;
}

// Membuang callback yang didaftarkan sejak mark terakhir (dipanggil saat savepoint di-rollback).
function txHookDiscardSince(mysqli $conn): void {
    $hooks = txHooks();
    $state = $hooks[$conn] ?? ['fns' => [], 'marks' => []];
    $mark  = array_pop($state['marks']);
    if ($mark !== null) {
        $state['fns'] = array_slice($state['fns'], 0, $mark);
    }
    $hooks[$conn] = $state;
}

// Membuang mark tanpa membuang callback (dipanggil saat savepoint di-release).
function txHookReleaseMark(mysqli $conn): void {
    $hooks = txHooks();
    $state = $hooks[$conn] ?? ['fns' => [], 'marks' => []];
    array_pop($state['marks']);
    $hooks[$conn] = $state;
}

// Mengambil semua callback yang tertunda dan mengosongkan antrean (dipanggil di commit/rollback terluar).
function txHookTakeAll(mysqli $conn): array {
    $hooks = txHooks();
    $state = $hooks[$conn] ?? ['fns' => [], 'marks' => []];
    $hooks[$conn] = ['fns' => [], 'marks' => []];
    return $state['fns'];
}

function txRunAfterCommit(array $fns): void {
    foreach ($fns as $fn) {
        try {
            $fn();
        } catch (Throwable $e) {
            error_log('txAfterCommit callback failed: ' . $e->getMessage());
        }
    }
}

function txBegin(mysqli $conn): void {
    $stacks = txStacks();
    $stack  = $stacks[$conn] ?? [];
    if (count($stack) === 0) {
        $conn->begin_transaction();
        $stack[] = null;
    } else {
        $savepoint = 'sp_' . bin2hex(random_bytes(4));
        $conn->query("SAVEPOINT $savepoint");
        $stack[] = $savepoint;
    }
    $stacks[$conn] = $stack;
    txHookMark($conn);
}

function txCommit(mysqli $conn): void {
    $stacks = txStacks();
    $stack  = $stacks[$conn] ?? [];
    if (count($stack) === 0) {
        throw new LogicException('txCommit() dipanggil tanpa txBegin()');
    }
    $savepoint = array_pop($stack);
    $stacks[$conn] = $stack;
    if ($savepoint === null) {
        $conn->commit();
        // Commit terluar: baru sekarang efek samping boleh dijalankan (BE-TRX-19).
        txRunAfterCommit(txHookTakeAll($conn));
    } else {
        $conn->query("RELEASE SAVEPOINT $savepoint");
        txHookReleaseMark($conn);
    }
}

function txRollback(mysqli $conn): void {
    $stacks = txStacks();
    $stack  = $stacks[$conn] ?? [];
    if (count($stack) === 0) {
        $conn->rollback();
        txHookTakeAll($conn);
        return;
    }
    $savepoint = array_pop($stack);
    $stacks[$conn] = $stack;
    if ($savepoint === null) {
        $conn->rollback();
        // Rollback terluar: semua efek samping yang tertunda ikut dibuang (BE-TRX-19).
        txHookTakeAll($conn);
    } else {
        $conn->query("ROLLBACK TO SAVEPOINT $savepoint");
        txHookDiscardSince($conn);
    }
}

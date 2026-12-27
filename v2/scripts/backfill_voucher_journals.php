<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
/**
 * v77 backfill: membentuk jurnal GL untuk voucher kas/bank yang sudah posted sebelum v77.
 * Sebelum script ini dijalankan, voucher lama tidak masuk laporan (neraca, laba rugi, buku besar),
 * karena sumber saldo sekarang hanya general_journal.
 *
 * Default = DRY-RUN: hanya membaca dan mencetak laporan. Tidak ada tulisan ke database.
 * --apply  : memposting jurnal untuk setiap voucher kandidat, satu transaksi per voucher.
 *
 * Voucher rekening valas yang belum punya exchange_rate TIDAK diposting diam-diam. Kurs harus diberikan
 * lewat --rates-file (CSV: voucher_id,exchange_rate). Setiap kurs yang diisi dicatat di audit log.
 * Voucher tanpa kurs dan tanpa baris di CSV dilaporkan dan dilewati.
 *
 * Usage:
 *   php v2/scripts/backfill_voucher_journals.php --company=<company_id> [--rates-file=rates.csv] [--apply] [--host=<db_host>]
 *
 * Target DB = DB_HOST + APP_SCHEMA dari .env (BE-CORE-20). --host overrides DB_HOST for this run.
 * Urutan deploy: migrasi v77 -> jalankan script ini (dry-run dulu, lalu --apply) -> deploy kode.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/fx_journal_correction_lib.php'; // fxConnect()
require_once __DIR__ . '/../helpers/finance_transaction_journal.php';
require_once __DIR__ . '/../helpers/audit_log.php';
require_once __DIR__ . '/../helpers/cash_balance_snapshot.php'; // R2-BE-94
require_once __DIR__ . '/../helpers/uuid.php'; // generateUUID(), dipanggil general_journal.php

const BACKFILL_USERNAME = 'backfill-voucher-journal';

$opts = getopt('', ['company:', 'rates-file:', 'apply', 'host:']);
$company_id = $opts['company'] ?? null;
$apply      = array_key_exists('apply', $opts);
$rates_path = $opts['rates-file'] ?? null;

if (!$company_id) {
    fwrite(STDERR, "Wajib --company=<company_id>.\n");
    exit(1);
}

$conn = fxConnect($opts['host'] ?? null);
echo 'Target DB: ' . fxTargetLabel($conn) . "\n";
echo 'Mode: ' . ($apply ? 'APPLY (menulis ke database)' : 'DRY-RUN (tanpa tulisan)') . "\n\n";

// Kurs dari CSV: voucher_id,exchange_rate
$rates = [];
if ($rates_path) {
    $fh = fopen($rates_path, 'r');
    if (!$fh) {
        fwrite(STDERR, "Tidak bisa membuka $rates_path\n");
        exit(1);
    }
    $line_no = 0;
    while (($row = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
        $line_no++;
        if (count($row) < 2 || trim((string)$row[0]) === '') continue;
        if ($line_no === 1 && strtolower(trim((string)$row[0])) === 'voucher_id') continue; // header
        $voucher_id = trim((string)$row[0]);
        $rate       = trim((string)$row[1]);
        if (!preg_match('/^\d+(\.\d+)?$/', $rate) || bccomp($rate, '0', 6) <= 0) {
            fwrite(STDERR, "Baris $line_no di $rates_path: kurs tidak valid untuk voucher $voucher_id\n");
            exit(1);
        }
        $rates[$voucher_id] = $rate;
    }
    fclose($fh);
    echo 'Kurs dari ' . basename($rates_path) . ': ' . count($rates) . " baris\n\n";
}

// Voucher posted tanpa jurnal aktif. Voucher rekening valas dulu, supaya kasusnya terlihat.
$cid = mysqli_real_escape_string($conn, $company_id);
$result = mysqli_query($conn, "SELECT ft.id, ft.voucher_number, ft.transaction_date, ft.amount, ft.exchange_rate,
        cur.currency_name AS currency_code
    FROM " . APP_SCHEMA . ".finance_transaction ft
    JOIN " . APP_SCHEMA . ".bank_account ba ON ba.id = ft.bank_account_id
    LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = ba.currency_id
    WHERE ft.company_id = '$cid' AND ft.deleted_at IS NULL AND ft.transaction_status = 'posted'
      AND NOT EXISTS (
          SELECT 1 FROM " . APP_SCHEMA . ".general_journal gj
          WHERE gj.source_module = 'finance_transaction' AND gj.source_document_id = ft.id AND gj.deleted_at IS NULL
      )
    ORDER BY ft.transaction_date, ft.id");
if (!$result) {
    fwrite(STDERR, 'Query gagal: ' . mysqli_error($conn) . "\n");
    exit(1);
}
$candidates = mysqli_fetch_all($result, MYSQLI_ASSOC);

$to_post   = [];   // [voucher, rate_to_set|null]
$skipped   = [];   // voucher valas tanpa kurs
foreach ($candidates as $v) {
    $is_idr = strtoupper((string)($v['currency_code'] ?? 'IDR')) === 'IDR' || $v['currency_code'] === null || $v['currency_code'] === '';
    if ($is_idr) {
        $to_post[] = [$v, null];
        continue;
    }
    if ($v['exchange_rate'] !== null && bccomp((string)$v['exchange_rate'], '0', 6) > 0) {
        $to_post[] = [$v, null];
        continue;
    }
    if (isset($rates[$v['id']])) {
        $to_post[] = [$v, $rates[$v['id']]];
        continue;
    }
    $skipped[] = $v;
}

echo 'Voucher posted tanpa jurnal: ' . count($candidates) . "\n";
echo 'Siap diposting: ' . count($to_post) . ' (di antaranya ' . count(array_filter($to_post, fn($x) => $x[1] !== null)) . " mengisi kurs dari CSV)\n";
echo 'Dilewati (valas tanpa kurs): ' . count($skipped) . "\n";
foreach ($skipped as $v) {
    echo '  - ' . ($v['voucher_number'] ?: $v['id']) . ' | ' . $v['transaction_date'] . ' | ' . $v['amount'] . ' ' . $v['currency_code'] . " | id=" . $v['id'] . "\n";
}
echo "\n";

if (!$apply) {
    echo "Dry-run selesai. Jalankan ulang dengan --apply untuk menulis.\n";
    exit(0);
}

$posted = 0;
$errors = [];
foreach ($to_post as [$v, $rate_to_set]) {
    txBegin($conn);
    try {
        if ($rate_to_set !== null) {
            $rate_sql = mysqli_real_escape_string($conn, $rate_to_set);
            // R2-BE-94: kurs voucher ikut menentukan nilai di buku kas, jadi snapshot baris ini disinkronkan.
            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".finance_transaction SET exchange_rate = '$rate_sql', updated_by = '" . BACKFILL_USERNAME . "', updated_at = NOW()
                    WHERE id = '" . mysqli_real_escape_string($conn, $v['id']) . "' AND company_id = '$cid'")) {
                throw new Exception(mysqli_error($conn));
            }
            insertAuditLog($conn, $company_id, 'finance_transaction', $v['id'], 'exchange_rate_backfilled', BACKFILL_USERNAME, "kurs $rate_to_set dari --rates-file");
            cashBalanceSyncRow($conn, $company_id, $v['id']);
        }
        $journal_id = postFinanceTransactionJournal($conn, $company_id, $v['id'], BACKFILL_USERNAME);
        txCommit($conn);
        if ($journal_id !== null) $posted++;
    } catch (Exception $e) {
        txRollback($conn);
        $errors[] = ($v['voucher_number'] ?: $v['id']) . ': ' . $e->getMessage();
    }
}

echo "Jurnal diposting: $posted\n";
echo 'Gagal: ' . count($errors) . "\n";
foreach ($errors as $line) echo "  - $line\n";
exit($errors ? 2 : 0);

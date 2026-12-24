<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
/**
 * Revaluasi kas valas akhir periode (butir 3 v77, PSAK 10).
 *
 * Default = DRY-RUN: hitung dan cetak penyesuaian per rekening valas, tanpa tulisan ke database.
 * --apply : posting jurnal selisih kurs per rekening dan catat di fx_revaluation.
 *
 * --rates-file (CSV: currency_code,period_end,rate; kolom pertama = label ISO / currency_name) mengisi/memperbarui kurs penutupan di currency_closing_rate
 * sebelum dihitung. Kurs yang belum ada untuk rekening valas membuat rekening itu dilaporkan 'error', bukan dilewati diam-diam.
 *
 * Usage:
 *   php v2/scripts/revalue_bank_fx.php --company=<company_id> --period-end=2026-12-31 [--rates-file=rates.csv] [--apply] [--host=<db_host>]
 *
 * Exit code: 0 = semua selesai, 2 = ada rekening yang error.
 * Urutan: migrasi v77 -> isi kurs penutupan -> dry-run -> --apply. Jalankan setelah voucher lama di-backfill
 * (scripts/backfill_voucher_journals.php), supaya saldo GL sudah lengkap.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/fx_journal_correction_lib.php'; // fxConnect(), fxTargetLabel()
require_once __DIR__ . '/../helpers/fx_revaluation.php';

const REVAL_USERNAME = 'revalue-bank-fx';

$opts       = getopt('', ['company:', 'period-end:', 'rates-file:', 'apply', 'host:']);
$company_id = $opts['company'] ?? null;
$period_end = $opts['period-end'] ?? null;
$rates_path = $opts['rates-file'] ?? null;
$apply      = array_key_exists('apply', $opts);

if (!$company_id || !$period_end) {
    fwrite(STDERR, "Wajib --company=<company_id> dan --period-end=YYYY-MM-DD.\n");
    exit(1);
}
$d = DateTime::createFromFormat('Y-m-d', $period_end);
if (!$d || $d->format('Y-m-d') !== $period_end) {
    fwrite(STDERR, "--period-end harus YYYY-MM-DD yang valid.\n");
    exit(1);
}

$conn = fxConnect($opts['host'] ?? null);
echo 'Target DB: ' . fxTargetLabel($conn) . "\n";
echo 'Mode: ' . ($apply ? 'APPLY (menulis ke database)' : 'DRY-RUN (tanpa tulisan)') . "\n\n";

$cid = mysqli_real_escape_string($conn, $company_id);

// Dry-run berjalan di dalam transaksi yang di-rollback di akhir, supaya kurs dari --rates-file tetap
// terbaca oleh perhitungan tanpa ada yang tersimpan.
if (!$apply) $conn->begin_transaction();

if ($rates_path) {
    try {
        $loaded = importClosingRatesCsv($conn, $company_id, $rates_path, REVAL_USERNAME);
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
    echo "Kurs penutupan dari " . basename($rates_path) . ": $loaded baris" . ($apply ? ' (disimpan)' : ' (dry-run, dibatalkan di akhir)') . "\n\n";
}

$banks = mysqli_fetch_all(mysqli_query($conn, "SELECT ba.id, ba.bank_name, ba.bank_number, cur.currency_name AS currency_code
    FROM " . APP_SCHEMA . ".bank_account ba
    LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = ba.currency_id
    WHERE ba.company_id = '$cid' AND ba.deleted_at IS NULL
    ORDER BY ba.bank_name"), MYSQLI_ASSOC);

$errors = 0;
foreach ($banks as $b) {
    $label = $b['bank_name'] . ' (' . ($b['bank_number'] ?? '-') . ')';
    if ($apply) {
        $res = postBankRevaluation($conn, $company_id, $b['id'], $period_end, REVAL_USERNAME);
    } else {
        $res = computeBankRevaluation($conn, $company_id, $b['id'], $period_end);
    }
    $st = $res['status'];
    if ($st === 'error') $errors++;
    if ($st === 'ok' || $st === 'posted') {
        printf("%-34s %-4s saldo valas %15s  kurs %10s  wajar %18s  GL %18s  penyesuaian %15s  [%s]\n",
            $label, $res['currency'], $res['valas_balance'], $res['closing_rate'], $res['fair_idr'],
            $res['carrying_idr'], $res['adjustment_idr'], $st === 'posted' ? 'DIPOSTING' : 'siap');
    } else {
        echo sprintf("%-34s [%s] %s\n", $label, strtoupper($st), $res['message']);
    }
}

if (!$apply) $conn->rollback(); // dry-run: tidak ada yang tersimpan
echo "\nSelesai. Error: $errors\n";
exit($errors ? 2 : 0);

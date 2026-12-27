<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
/**
 * Revaluasi piutang (ar) dan utang (ap) valas akhir periode (PSAK 10).
 *
 * Default = DRY-RUN: hitung dan cetak penyesuaian per mata uang, tanpa tulisan ke database.
 * --apply : posting penyesuaian pada period_end dan pembaliknya pada period_end + 1 hari.
 * --side  : ar | ap | all (default all).
 *
 * --rates-file (CSV: currency_code,period_end,rate; kolom pertama = label ISO / currency_name) mengisi kurs penutupan di currency_closing_rate.
 * Dry-run berjalan dalam transaksi yang di-rollback, jadi kurs dari CSV dibaca tanpa ada yang tersimpan.
 *
 * Usage:
 *   php v2/scripts/revalue_subledger_fx.php --company=<company_id> --period-end=2026-12-31 [--side=all] [--rates-file=closing.csv] [--apply] [--host=<db_host>]
 *
 * Exit code: 0 = semua selesai, 2 = ada yang error (pembatasan, kurs belum ada, saldo GL tidak cocok).
 * Urutan: migrasi v77 -> backfill voucher -> isi kurs penutupan -> dry-run -> --apply.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/fx_journal_correction_lib.php'; // fxConnect(), fxTargetLabel()
require_once __DIR__ . '/../helpers/fx_subledger_revaluation.php';

const SUBLEDGER_REVAL_USERNAME = 'revalue-subledger-fx';

$opts       = getopt('', ['company:', 'period-end:', 'side:', 'rates-file:', 'apply', 'host:']);
$company_id = $opts['company'] ?? null;
$period_end = $opts['period-end'] ?? null;
$side_opt   = $opts['side'] ?? 'all';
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
if (!in_array($side_opt, ['ar', 'ap', 'all'], true)) {
    fwrite(STDERR, "--side harus ar, ap, atau all.\n");
    exit(1);
}
$sides = $side_opt === 'all' ? ['ar', 'ap'] : [$side_opt];

$conn = fxConnect($opts['host'] ?? null);
echo 'Target DB: ' . fxTargetLabel($conn) . "\n";
echo 'Mode: ' . ($apply ? 'APPLY (menulis ke database)' : 'DRY-RUN (tanpa tulisan)') . "\n\n";

if (!$apply) $conn->begin_transaction();

if ($rates_path) {
    try {
        $loaded = importClosingRatesCsv($conn, $company_id, $rates_path, SUBLEDGER_REVAL_USERNAME);
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        if (!$apply) $conn->rollback();
        exit(1);
    }
    echo "Kurs penutupan dari " . basename($rates_path) . ": $loaded baris" . ($apply ? ' (disimpan)' : ' (dry-run, dibatalkan di akhir)') . "\n\n";
}

$errors = 0;
foreach ($sides as $side) {
    $label = $side === 'ar' ? 'PIUTANG (AR)' : 'UTANG (AP)';
    echo "== $label ==\n";
    $res = $apply
        ? postSubledgerRevaluation($conn, $company_id, $side, $period_end, SUBLEDGER_REVAL_USERNAME)
        : computeSubledgerRevaluation($conn, $company_id, $side, $period_end);

    if ($res['status'] === 'error' && empty($res['currencies'])) {
        $errors++;
        echo '  [ERROR] ' . $res['message'] . "\n\n";
        continue;
    }
    if (isset($res['gl_balance'])) {
        echo "  Saldo GL {$res['account']['account_code']} tanpa revaluasi: {$res['gl_balance']} = sub-ledger {$res['historical']}\n";
    }
    foreach ($res['currencies'] as $c) {
        if ($c['status'] === 'error') $errors++;
        if (in_array($c['status'], ['ok', 'posted'], true)) {
            printf("  %-4s  %3d invoice  sisa valas %14s  kurs %12s  historis %16s  wajar %16s  penyesuaian %14s  [%s]\n",
                $c['currency'], $c['invoices'], $c['valas_balance'], $c['closing_rate'], $c['carrying_idr'], $c['fair_idr'],
                $c['adjustment_idr'], $c['status'] === 'posted' ? 'DIPOSTING, balik ' . $c['reversal_date'] : 'siap');
        } else {
            echo sprintf("  %-4s  [%s] %s\n", $c['currency'], strtoupper($c['status']), $c['message']);
        }
    }
    if ($apply && $res['status'] === 'error') {
        echo "  Tidak ada yang diposting untuk sisi ini karena masih ada error. Lengkapi dulu, lalu jalankan ulang.\n";
    }
    echo "\n";
}

if (!$apply) $conn->rollback(); // dry-run: tidak ada yang tersimpan
echo "Selesai. Error: $errors\n";
exit($errors ? 2 : 0);

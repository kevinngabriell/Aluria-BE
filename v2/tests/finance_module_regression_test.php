<?php
// Regresi tanpa DB untuk tiga bug modul keuangan. Modul menjalankan router saat di-require,
// jadi sumbernya dibaca sebagai teks.
// Run: php tests/finance_module_regression_test.php   (exit 0 = all passed)

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$failures = 0;
$total    = 0;

function check_true(string $name, bool $ok, int &$failures, int &$total): void {
    $total++;
    if (!$ok) $failures++;
    echo ($ok ? 'ok:   ' : 'FAIL: ') . $name . PHP_EOL;
}

require_once __DIR__ . '/_env.php';

$finance = __DIR__ . '/../finance';

// Di-require sebelum ada output, karena general.php mengirim header.
$br = file_get_contents("$finance/bank-reconciliation/index.php");
preg_match_all("/^require_once __DIR__ \. '([^']+)';/m", $br, $m);
// general.php dilewati: ia membuka koneksi database saat di-require.
require_once __DIR__ . '/../config.php';
foreach ($m[1] as $path) {
    if ($path !== '/../../general.php') require_once "$finance/bank-reconciliation$path";
}

// `lines` adalah kata cadangan MySQL.
$gj = file_get_contents("$finance/general-journal/index.php");
check_true('usulan jurnal: kolom `lines` dikutip saat insert', str_contains($gj, 'memo, `lines`, status'), $failures, $total);

// Rekonsiliasi bank memakai txBegin() dan insertAuditLog(): helper-nya harus di-require modul itu sendiri.
foreach (['txBegin', 'txCommit', 'txRollback', 'insertAuditLog', 'requireModuleWrite'] as $fn) {
    check_true("rekonsiliasi bank: $fn() tersedia", function_exists($fn), $failures, $total);
}

// Voucher transfer tidak punya detail, jadi dikecualikan dari cek total detail saat approve.
$ft = file_get_contents("$finance/finance-transaction/index.php");
check_true('approve transfer: cek total detail dilewati', str_contains($ft, "empty(\$sum_row['transfer_to_bank_account_id'])"), $failures, $total);

// Buku kas: transfer punya kaki masuk di rekening tujuan, dengan row_id sendiri untuk snapshot.
require_once __DIR__ . '/../helpers/cash_book.php';
$union = buildCashBookUnion('CO');
check_true('buku kas: ada kaki transfer masuk', str_contains($union, 'ft.transfer_to_bank_account_id AS bank_account_id'), $failures, $total);
check_true('buku kas: row_id kaki masuk berbeda', str_contains($union, "CONCAT(ft.id, ':in') AS row_id"), $failures, $total);

check_true('buku kas: biaya bank pelunasan ikut', str_contains($union, 'fp.bank_fee_amount'), $failures, $total);
check_true('buku kas: retur tunai ikut', str_contains($union, "'sales_return', 'purchase_return'"), $failures, $total);
check_true('buku kas: pembalik void ikut', str_contains($union, "CONCAT(fp.id, ':v') AS row_id"), $failures, $total);

echo PHP_EOL . "Total: $total, failures: $failures" . PHP_EOL;
exit($failures === 0 ? 0 : 1);

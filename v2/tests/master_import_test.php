<?php
// Unit check untuk parser CSV dan validasi nilai import master (BE-GAP-03), serta pemetaan saldo
// debit-equivalent neraca saldo (BE-GAP-01). Hanya fungsi murni; validasi terhadap DB tidak dijalankan di sini.
// Run: php v2/tests/master_import_test.php   (exit 0 = all passed)

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../helpers/master_import.php';
require_once __DIR__ . '/../helpers/posted_ledger.php';

$failures = 0;
$total    = 0;

function check_same($name, $actual, $expected, int &$failures, int &$total): void {
    $total++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $name (expected " . json_encode($expected) . ", got " . json_encode($actual) . ")" . PHP_EOL;
    } else {
        echo "ok:   $name" . PHP_EOL;
    }
}

// Parser: BOM dibuang, header jadi huruf kecil, sel kutip boleh berisi koma dan baris baru.
$parsed = masterImportParseCsv("\xEF\xBB\xBFCustomer_Name,npwp\r\n\"PT Maju, Jaya\",01\r\n\nBudi,\"a\nb\"\n");
check_same('parse: header lowercase tanpa BOM', $parsed['headers'], ['customer_name', 'npwp'], $failures, $total);
check_same('parse: koma di dalam kutip tetap satu sel', $parsed['rows'][0][0], 'PT Maju, Jaya', $failures, $total);
check_same('parse: baris kosong dilewati (2 baris data)', count($parsed['rows']), 2, $failures, $total);
check_same('parse: baris baru di dalam kutip', $parsed['rows'][1][1], "a\nb", $failures, $total);

$empty = masterImportParseCsv('');
check_same('parse: CSV kosong tanpa header', $empty['headers'], [], $failures, $total);

// Validasi nilai.
$text_rule = ['type' => 'text', 'max' => 5, 'required' => true];
[$v, $e] = masterImportCheckValue('', $text_rule, 'customer_name');
check_same('text wajib kosong: error', $e, 'customer_name wajib diisi', $failures, $total);

[$v, $e] = masterImportCheckValue('abcdef', $text_rule, 'customer_name');
check_same('text melebihi max: error', $e, 'customer_name maksimal 5 karakter', $failures, $total);

[$v, $e] = masterImportCheckValue('Ab', $text_rule, 'customer_name');
check_same('text valid: nilai dikembalikan', [$v, $e], ['Ab', null], $failures, $total);

$int_rule = ['type' => 'int', 'max' => 365];
[$v, $e] = masterImportCheckValue('30', $int_rule, 'customer_top_days');
check_same('int valid: 30', [$v, $e], ['30', null], $failures, $total);

[$v, $e] = masterImportCheckValue('30.5', $int_rule, 'customer_top_days');
check_same('int desimal: error', $e !== null, true, $failures, $total);

[$v, $e] = masterImportCheckValue('400', $int_rule, 'customer_top_days');
check_same('int di atas max: error', $e !== null, true, $failures, $total);

[$v, $e] = masterImportCheckValue('', $int_rule, 'customer_top_days');
check_same('int opsional kosong: null tanpa error', [$v, $e], [null, null], $failures, $total);

// Enum (tipe akun COA): huruf besar/kecil diterima dan dinormalisasi, nilai lain ditolak.
$enum_rule = ['type' => 'enum', 'required' => true, 'values' => ['asset', 'liability', 'equity', 'revenue', 'expense']];
[$v, $e] = masterImportCheckValue('Asset', $enum_rule, 'account_type');
check_same('enum: huruf besar dinormalisasi', [$v, $e], ['asset', null], $failures, $total);

[$v, $e] = masterImportCheckValue('modal', $enum_rule, 'account_type');
check_same('enum: nilai di luar daftar ditolak', $e, 'account_type harus salah satu: asset, liability, equity, revenue, expense', $failures, $total);

[$v, $e] = masterImportCheckValue('', $enum_rule, 'account_type');
check_same('enum wajib kosong: error', $e, 'account_type wajib diisi', $failures, $total);

// Spec: supplier dan COA sudah bisa di-import; kolom origin memakai lookup, COA mengecek kode yang sudah dihapus.
$supplier_spec = masterImportSpec('supplier');
check_same('spec: supplier bisa di-import', $supplier_spec['import'], true, $failures, $total);
check_same('spec: supplier_origin_name di-lookup ke supplier_origin_id',
    $supplier_spec['columns']['supplier_origin_name']['lookup']['as'], 'supplier_origin_id', $failures, $total);
check_same('spec: supplier_origin_id tidak ikut kolom file',
    isset($supplier_spec['columns']['supplier_origin_id']), false, $failures, $total);
check_same('spec: supplier_currency_code di-lookup ke supplier_currency_id',
    $supplier_spec['columns']['supplier_currency_code']['lookup']['as'], 'supplier_currency_id', $failures, $total);
check_same('spec: supplier_currency_code opsional', !empty($supplier_spec['columns']['supplier_currency_code']['required']), false, $failures, $total);
check_same('spec: supplier punya row_rule mata uang', $supplier_spec['row_rule'], 'masterImportSupplierCurrencyRule', $failures, $total);

$coa_spec = masterImportSpec('account_code');
check_same('spec: account_code bisa di-import', $coa_spec['import'], true, $failures, $total);
check_same('spec: account_code cek kode terhadap baris terhapus juga', $coa_spec['names_include_deleted'], true, $failures, $total);
check_same('spec: account_code kolom account_type bertipe enum', $coa_spec['columns']['account_type']['type'], 'enum', $failures, $total);

$dec_rule = ['type' => 'decimal', 'max' => 999999999999];
[$v, $e] = masterImportCheckValue('1500000.5', $dec_rule, 'credit_limit');
check_same('decimal valid: dinormalisasi 2 desimal', [$v, $e], ['1500000.50', null], $failures, $total);

[$v, $e] = masterImportCheckValue('-5', $dec_rule, 'credit_limit');
check_same('decimal negatif: error', $e !== null, true, $failures, $total);

[$v, $e] = masterImportCheckValue('1.234', $dec_rule, 'credit_limit');
check_same('decimal 3 desimal: error', $e !== null, true, $failures, $total);

// Saldo debit-equivalent: aset dan beban normal debit, selain itu normal kredit.
check_same('neraca: aset +amount menjadi debit', trialBalanceDebitEquivalent('asset', '500.00'), '500.00', $failures, $total);
check_same('neraca: beban +amount menjadi debit', trialBalanceDebitEquivalent('expense', '75.00'), '75.00', $failures, $total);
check_same('neraca: liabilitas +amount menjadi kredit', trialBalanceDebitEquivalent('liability', '500.00'), '-500.00', $failures, $total);
check_same('neraca: pendapatan -amount menjadi debit (penurunan)', trialBalanceDebitEquivalent('revenue', '-20.00'), '20.00', $failures, $total);

echo PHP_EOL . "$total checks, $failures failed" . PHP_EOL;
exit($failures === 0 ? 0 : 1);

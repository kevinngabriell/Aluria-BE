<?php
// Tes integrasi DB untuk alur dokumen (CODE_REVIEW 2026-12-25, BE-83). Hanya membaca skema (SELECT).
// Run: TEST_DB_PORT=3306 php tests/doc_flow_db_test.php   (exit 0 = lulus atau dilewati)
//
// Yang dicek: kolom dan tabel yang dipakai kode baru sudah ada di skema yang dituju. Kolom ini datang
// dari migrasi 2026-12-25_purchase_order_item_link.sql dan 2026-12-25_sales_purchase_doc_guards.sql.
//
// Belum tercakup (butuh data uji dan MySQL lokal dengan skema lengkap): alur D4 (harga/pajak faktur sama
// dengan SO), retur penjualan dan pembelian, void penerimaan/Surat Jalan, dan BE-77 (delivered/invoiced).
// Tes ini dilewati (SKIP) bila MySQL tidak bisa dihubungi.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$host = getenv('TEST_DB_HOST') ?: '127.0.0.1';
$port = (int)(getenv('TEST_DB_PORT') ?: 3306);
$user = getenv('TEST_DB_USER') ?: 'root';
$pass = getenv('TEST_DB_PASS') ?: '';
$db   = getenv('TEST_DB_NAME') ?: 'aluria_dev';

try {
    $probe = mysqli_connect($host, $user, $pass, '', $port);
} catch (mysqli_sql_exception $e) {
    $probe = null;
}
// REQUIRE_DB_TESTS=1 mengubah SKIP menjadi FAIL (exit 1), sama seperti tests/security.
$require_db = getenv('REQUIRE_DB_TESTS') === '1';
if (!$probe) {
    echo ($require_db ? 'FAIL' : 'SKIP') . ': MySQL tidak bisa dihubungi di ' . $host . ':' . $port . ' (set TEST_DB_HOST/PORT/USER/PASS)' . PHP_EOL;
    exit($require_db ? 1 : 0);
}
$schema_ok = mysqli_select_db($probe, $db);
if (!$schema_ok) {
    echo ($require_db ? 'FAIL' : 'SKIP') . ": skema $db tidak ada di server ini" . PHP_EOL;
    exit($require_db ? 1 : 0);
}

$checks = [
    ['purchase_receive_item', 'purchase_order_item_id'],
    ['purchase_invoice_item', 'purchase_order_item_id'],
    ['purchase_receive_item', 'product_id'],
    ['warehouse_lot', 'lot_number'],
    ['warehouse_transaction_item', 'warehouse_lot_id'],
    ['sales_delivery_item', 'deleted_at'],
    ['sales_invoice', 'tax_method'],
];

$failures = 0;
$total    = 0;
foreach ($checks as [$table, $column]) {
    $total++;
    $safe_table  = mysqli_real_escape_string($probe, $table);
    $safe_column = mysqli_real_escape_string($probe, $column);
    $res = mysqli_query($probe, "SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = '" . mysqli_real_escape_string($probe, $db) . "'
          AND TABLE_NAME = '$safe_table' AND COLUMN_NAME = '$safe_column' LIMIT 1");
    if ($res && mysqli_num_rows($res) > 0) {
        echo "ok:   kolom $table.$column ada" . PHP_EOL;
    } else {
        $failures++;
        echo "FAIL: kolom $table.$column belum ada (jalankan migrasi di $db dulu)" . PHP_EOL;
    }
}

echo PHP_EOL . "Total: $total, failures: $failures" . PHP_EOL;
exit($failures === 0 ? 0 : 1);

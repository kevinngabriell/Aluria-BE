<?php
// Unit check untuk aturan dokumen penjualan yang tidak butuh database (CODE_REVIEW 2026-12-25):
// BE-30 / D4 (harga dan pajak faktur harus sama dengan SO) dan BE-29 (kurs item).
// Run: php tests/sales_purchase_doc_rules_test.php   (exit 0 = all passed)
// Yang butuh MySQL (BE-12/13 void, BE-31 cash refund, BE-72 lock saldo) belum tercakup di sini.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../helpers/business_rule.php';
require_once __DIR__ . '/../helpers/document_item_input.php';

$failures = 0;
$total    = 0;

function docCheck(string $name, bool $actual, bool $expected, int &$failures, int &$total): void {
    $total++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $name (expected " . var_export($expected, true) . ", got " . var_export($actual, true) . ")" . PHP_EOL;
    } else {
        echo "ok:   $name" . PHP_EOL;
    }
}

function docThrows(callable $fn, int $code): bool {
    try {
        $fn();
        return false;
    } catch (BusinessRuleException $e) {
        return $e->getCode() === $code;
    }
}

$order_lines = [
    ['product_id' => 'P-1', 'name_key' => 'beras premium', 'unit_price' => '10000.00'],
    ['product_id' => null,  'name_key' => 'gula pasir',    'unit_price' => '15000.00'],
];

// Harga dan pajak sama dengan SO: lolos, dan nilai yang dipakai diambil dari SO.
$m = salesInvoiceMatchOrderItem($order_lines, 'p-1', 'Beras Premium', '10000', '11', '11');
docCheck('D4: harga dan pajak sama dengan SO lolos', $m['unit_price'] === '10000.00' && $m['tax'] === '11', true, $failures, $total);

// Harga berbeda dari SO: ditolak 422.
docCheck('D4: harga beda ditolak 422', docThrows(
    fn() => salesInvoiceMatchOrderItem($order_lines, 'P-1', 'Beras Premium', '1000', '11', '11'), 422), true, $failures, $total);

// Pajak berbeda dari SO (faktur tanpa PPN): ditolak 422.
docCheck('D4: pajak beda (0 vs 11) ditolak 422', docThrows(
    fn() => salesInvoiceMatchOrderItem($order_lines, 'P-1', 'Beras Premium', '10000', '0', '11'), 422), true, $failures, $total);

// Pencocokan lewat nama untuk baris SO tanpa product_id.
$m = salesInvoiceMatchOrderItem($order_lines, null, ' Gula Pasir ', '15000', '11', '11');
docCheck('D4: pencocokan nama (tanpa product_id) lolos', $m['unit_price'] === '15000.00', true, $failures, $total);

// Produk tidak ada di SO: tidak diperiksa di sini (assertDocumentLinks yang menolak).
$m = salesInvoiceMatchOrderItem($order_lines, null, 'Produk Lain', '999', '5', '11');
docCheck('D4: produk di luar SO dilewati', $m['unit_price'] === '999' && $m['tax'] === '5', true, $failures, $total);

// Pembanding desimal: "10000.00" dan "10000" dianggap sama.
$m = salesInvoiceMatchOrderItem($order_lines, 'P-1', 'Beras Premium', '10000.0000', '11.0000', '11');
docCheck('D4: format desimal berbeda tetap sama', $m['unit_price'] === '10000.00', true, $failures, $total);

echo PHP_EOL . "Total: $total, failures: $failures" . PHP_EOL;
exit($failures === 0 ? 0 : 1);

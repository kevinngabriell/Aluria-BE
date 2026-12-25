<?php
// Unit check tanpa database untuk aturan lot dan tautan baris PO (CODE_REVIEW 2026-12-25):
// BE-73 (nomor lot di Surat Jalan) dan BE-71 (purchase_order_item_id di penerimaan).
// Run: php tests/doc_lot_link_rules_test.php   (exit 0 = all passed)

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../helpers/business_rule.php';
require_once __DIR__ . '/../helpers/document_common.php';
require_once __DIR__ . '/../helpers/document_links.php';

$failures = 0;
$total    = 0;

function linkCheck(string $name, $actual, $expected, int &$failures, int &$total): void {
    $total++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $name (expected " . var_export($expected, true) . ", got " . var_export($actual, true) . ")" . PHP_EOL;
    } else {
        echo "ok:   $name" . PHP_EOL;
    }
}

function linkThrows(callable $fn, int $code): bool {
    try {
        $fn();
        return false;
    } catch (BusinessRuleException $e) {
        return $e->getCode() === $code;
    }
}

// ── BE-73: label nomor lot per item Surat Jalan ──────────────────────────────
$lots = [
    ['product_id' => 'P1', 'quantity' => '3.000', 'lot_number' => 'LOT-A'],
    ['product_id' => 'P1', 'quantity' => '10.000', 'lot_number' => 'LOT-B'],
    ['product_id' => 'P2', 'quantity' => '4.000', 'lot_number' => 'LOT-C'],
];

$labels = documentLotLabelsForItems([['product_id' => 'P1', 'quantity' => '5']], $lots);
linkCheck('lot: qty 5 dari LOT-A (3) lalu LOT-B', $labels[0], 'LOT-A, LOT-B', $failures, $total);

$labels = documentLotLabelsForItems([
    ['product_id' => 'P1', 'quantity' => '3'],
    ['product_id' => 'P1', 'quantity' => '4'],
    ['product_id' => 'P2', 'quantity' => '4'],
], $lots);
linkCheck('lot: item pertama habis di LOT-A', $labels[0], 'LOT-A', $failures, $total);
linkCheck('lot: item kedua mulai dari sisa LOT-B', $labels[1], 'LOT-B', $failures, $total);
linkCheck('lot: produk lain tidak tercampur', $labels[2], 'LOT-C', $failures, $total);

$labels = documentLotLabelsForItems([['product_id' => 'P9', 'quantity' => '1']], $lots);
linkCheck('lot: tanpa alokasi menghasilkan label kosong', $labels[0], '', $failures, $total);

$labels = documentLotLabelsForItems([['product_id' => 'P1', 'quantity' => '2']], [
    ['product_id' => 'P1', 'quantity' => '2.000', 'lot_number' => ''],
]);
linkCheck('lot: lot tanpa nomor ditandai "-"', $labels[0], '-', $failures, $total);

// ── BE-71: tautan baris PO untuk item penerimaan ─────────────────────────────
$po_items = [
    ['id' => 'POI-1', 'product_id' => 'P1', 'product_name' => 'Resin PVC K67'],
    ['id' => 'POI-2', 'product_id' => 'P2', 'product_name' => 'Plastik Hitam'],
    ['id' => 'POI-3', 'product_id' => 'P2', 'product_name' => 'Plastik Hitam'],
];

linkCheck('link: id yang diminta valid dipakai apa adanya',
    resolvePurchaseOrderItemIdForReceive($po_items, 'POI-2', null, ''), 'POI-2', $failures, $total);
linkCheck('link: id di luar PO ditolak 422',
    linkThrows(fn() => resolvePurchaseOrderItemIdForReceive($po_items, 'POI-99', 'P1', 'Resin'), 422), true, $failures, $total);
linkCheck('link: satu baris PO cocok lewat product_id',
    resolvePurchaseOrderItemIdForReceive($po_items, null, 'P1', 'Resin PVC K67'), 'POI-1', $failures, $total);
linkCheck('link: dua baris dengan produk sama (harga bertingkat) = ambigu, null',
    resolvePurchaseOrderItemIdForReceive($po_items, null, 'P2', 'Plastik Hitam'), null, $failures, $total);
linkCheck('link: tanpa product_id, cocok lewat nama',
    resolvePurchaseOrderItemIdForReceive($po_items, null, null, 'resin pvc k67'), 'POI-1', $failures, $total);
linkCheck('link: produk tidak ada di PO = null',
    resolvePurchaseOrderItemIdForReceive($po_items, null, 'P7', 'Lain'), null, $failures, $total);

echo PHP_EOL . "Total: $total, failures: $failures" . PHP_EOL;
exit($failures === 0 ? 0 : 1);

<?php
// Validasi item dokumen penjualan dan pembelian (SO dan PO) yang dipakai bersama oleh pembuatan
// dokumen, tambah item, dan ubah item. Satu sumber aturan supaya POST dan PUT tidak berbeda lagi.
//
//   BE-29 : kurs item. IDR selalu 1; valas wajib > 0 (sqlPositiveDecimal).
//   BE-65 : qty wajib > 0 dan harga satuan tidak negatif, di POST maupun PUT.
//   BE-66 : product_id divalidasi ke master produk company dan disimpan, bukan dibuang.

require_once __DIR__ . '/sql_numeric.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/tenant_guard.php';
require_once __DIR__ . '/business_rule.php';

/** Kurs item. IDR selalu 1. Valas harus berupa desimal > 0. */
function documentItemKurs($conn, string $currency_id, $kurs): string {
    $currency_id = trim($currency_id);
    $currency    = $currency_id !== ''
        ? dbOne($conn, "SELECT currency_name FROM " . APP_SCHEMA . ".currency WHERE id = ? LIMIT 1", [$currency_id])
        : null;
    if (strtoupper(trim((string)($currency['currency_name'] ?? ''))) === 'IDR') {
        return '1';
    }
    return sqlPositiveDecimal($kurs, 'kurs');
}

/**
 * Qty, harga satuan, dan kurs satu item dengan aturan yang sama untuk POST dan PUT.
 * Mengembalikan ['quantity' => string, 'unit_price' => string, 'kurs' => string].
 */
function documentItemNumbers($conn, array $input, string $currency_id): array {
    return [
        'quantity'   => sqlPositiveDecimal($input['quantity'] ?? '', 'quantity'),
        'unit_price' => sqlDecimal($input['unit_price'] ?? '', 'unit_price', false),
        'kurs'       => documentItemKurs($conn, $currency_id, $input['kurs'] ?? ''),
    ];
}

/**
 * D4: cocokkan satu item faktur penjualan dengan baris SO. Harga dan pajak faktur harus sama dengan SO.
 * $order_lines: baris dari sales_order_item (product_id, name_key, unit_price). Bila produk tidak ada di SO,
 * pengecekan ini dilewati dan assertDocumentLinks() yang menolaknya.
 * Mengembalikan ['unit_price' => string, 'tax' => string] dari SO. Berbeda dari SO = 422.
 */
function salesInvoiceMatchOrderItem(array $order_lines, ?string $product_id, string $product_name, string $unit_price, string $tax, string $order_tax): array {
    $product_id = $product_id !== null && trim($product_id) !== '' ? strtolower(trim($product_id)) : null;
    $name_key   = strtolower(trim($product_name));
    $candidates = array_values(array_filter($order_lines, function ($line) use ($product_id, $name_key) {
        if ($product_id !== null && $line['product_id'] !== null && $line['product_id'] !== '') {
            return strtolower((string)$line['product_id']) === $product_id;
        }
        return $line['name_key'] === $name_key;
    }));
    if (empty($candidates)) {
        return ['unit_price' => $unit_price, 'tax' => $tax];
    }

    if (bccomp($tax, $order_tax, 4) !== 0) {
        throw new BusinessRuleException("Pajak $product_name di faktur ($tax%) berbeda dengan Sales order ($order_tax%). Faktur harus memakai pajak SO", 422);
    }
    foreach ($candidates as $line) {
        if (bccomp($unit_price, (string)$line['unit_price'], 4) === 0) {
            return ['unit_price' => (string)$line['unit_price'], 'tax' => $order_tax];
        }
    }
    $so_price = (string)$candidates[0]['unit_price'];
    throw new BusinessRuleException("Harga $product_name di faktur ($unit_price) berbeda dengan Sales order ($so_price). Faktur harus memakai harga SO", 422);
}

/**
 * product_id opsional. Bila diisi, harus milik company ini (404 bila tidak). Mengembalikan
 * ['product_id' => string|null, 'product_name' => string|null]. Nama diambil dari master agar
 * snapshot nama item selalu sama dengan produk yang dipilih.
 */
function documentItemProduct($conn, string $company_id, $product_id): array {
    $product_id = trim((string)($product_id ?? ''));
    if ($product_id === '') {
        return ['product_id' => null, 'product_name' => null];
    }
    if (!isTenantRefValid($conn, 'product', $product_id, $company_id)) {
        jsonResponse(404, 'Product not found');
    }
    $row = dbOne($conn, "SELECT product_name FROM " . APP_SCHEMA . ".product
        WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$product_id, $company_id]);
    return ['product_id' => $product_id, 'product_name' => (string)($row['product_name'] ?? '')];
}

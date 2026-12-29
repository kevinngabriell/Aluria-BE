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
    static $is_idr = []; // BE-79: satu query per mata uang per request, bukan per item
    $currency_id = trim($currency_id);
    if ($currency_id !== '' && !array_key_exists($currency_id, $is_idr)) {
        $currency = dbOne($conn, "SELECT currency_name FROM " . APP_SCHEMA . ".currency WHERE id = ? LIMIT 1", [$currency_id]);
        $is_idr[$currency_id] = strtoupper(trim((string)($currency['currency_name'] ?? ''))) === 'IDR';
    }
    if ($currency_id !== '' && $is_idr[$currency_id]) {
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
 * BE-71: purchase_order_item_id opsional pada item faktur/penerimaan pembelian. Bila diisi, harus baris PO
 * aktif milik PO yang sama dan company ini (404 bila tidak). Mengembalikan id atau null bila kosong.
 * Dengan id ini, item dicocokkan ke baris PO tertentu, jadi produk yang sama dengan harga PO berbeda
 * tidak lagi memblokir faktur.
 */
function documentPurchaseOrderItemLink($conn, string $company_id, string $purchase_order_id, $purchase_order_item_id): ?string {
    $item_id = trim((string)($purchase_order_item_id ?? ''));
    if ($item_id === '') {
        return null;
    }
    $row = dbOne($conn, "SELECT poi.id FROM " . APP_SCHEMA . ".purchase_order_item poi
        JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = poi.purchase_order_id
        WHERE poi.id = ? AND poi.purchase_order_id = ? AND po.company_id = ?
          AND poi.deleted_at IS NULL LIMIT 1", [$item_id, $purchase_order_id, $company_id]);
    if (!$row) {
        jsonResponse(404, 'Purchase order item not found');
    }
    return (string)$row['id'];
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

/**
 * Nomor PO manual pada item Sales Order (kolom sales_order_item.po_number).
 * Bila item memakai PO sumber (purchase_order_id terisi), nomor diambil dari PO itu, jadi
 * kolom ini dikosongkan (null). Selain itu, nilai diketik user dipangkas; kosong berarti null.
 * Mengembalikan string|null. Melebihi 100 karakter berarti 400.
 */
function documentItemPoNumber($raw, $purchase_order_id): ?string {
    if ($purchase_order_id !== null && trim((string)$purchase_order_id) !== '') {
        return null;
    }
    $value = trim((string)($raw ?? ''));
    if ($value === '') {
        return null;
    }
    if (mb_strlen($value) > 100) {
        jsonResponse(400, 'po_number maksimal 100 karakter');
        exit;
    }
    return $value;
}

<?php
// BE-TRX-21 (PPN & selisih harga): pembaca item faktur untuk pemisahan PPN dan selisih harga.
// Rumus ada di invoice_tax_math.php. File ini hanya membaca database.

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/sql_numeric.php';
require_once __DIR__ . '/ppn.php';
require_once __DIR__ . '/invoice_tax_math.php';

/** Pajak SO induk, dipakai metode 'ppn_master' untuk mengenali metode 11/12. (Dipindah dari sales-invoice.) */
function getSalesInvoiceSoPpn($conn, $sales_invoice_id): array {
    $sid = mysqli_real_escape_string($conn, $sales_invoice_id);
    $result = mysqli_query($conn, "SELECT pt.ppn_percentage, pt.ppn_name FROM " . APP_SCHEMA . ".sales_invoice si
            JOIN " . APP_SCHEMA . ".sales_order so ON so.id = si.sales_order_id AND so.company_id = si.company_id
            LEFT JOIN " . APP_SCHEMA . ".ppn_type pt ON pt.id = so.ppn_type_id
            WHERE si.id = '$sid' LIMIT 1");
    $row = $result ? mysqli_fetch_assoc($result) : null;
    return [
        'percentage' => ($row && $row['ppn_percentage'] !== null) ? (float)$row['ppn_percentage'] : null,
        'name'       => $row['ppn_name'] ?? null,
    ];
}

/**
 * Pemisahan per item Purchase Invoice, dalam mata uang faktur. Kunci: id item faktur.
 * Item dicocokkan ke PO lewat nama produk (tanpa huruf besar dan spasi di ujung).
 */
function purchaseInvoiceItemSplits($conn, string $company_id, string $pi_id): array {
    $pi = dbOne($conn, "SELECT purchase_order_id FROM " . APP_SCHEMA . ".purchase_invoice
        WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$pi_id, $company_id]);

    // BE-71: harga PO per baris (id) dan per nama (cadangan untuk item lama tanpa purchase_order_item_id).
    $po_prices    = [];
    $po_price_ids = [];
    if ($pi && !empty($pi['purchase_order_id'])) {
        foreach (dbAll($conn, "SELECT id, product_name, unit_price FROM " . APP_SCHEMA . ".purchase_order_item
                WHERE purchase_order_id = ? AND deleted_at IS NULL ORDER BY created_at ASC, id ASC",
                [$pi['purchase_order_id']]) as $row) {
            $po_price_ids[(string)$row['id']] = (string)$row['unit_price'];
            $key = strtolower(trim((string)$row['product_name']));
            if (!isset($po_prices[$key])) {
                $po_prices[$key] = (string)$row['unit_price'];
            }
        }
    }

    $splits = [];
    foreach (dbAll($conn, "SELECT id, product_name, purchase_order_item_id, quantity, vat, total FROM " . APP_SCHEMA . ".purchase_invoice_item
            WHERE purchase_invoice_id = ? AND deleted_at IS NULL", [$pi_id]) as $item) {
        $qty   = (string)$item['quantity'];
        $gross = roundMoneyHalfUp((string)$item['total'], MONEY_SCALE);
        $vat   = roundMoneyHalfUp((string)($item['vat'] ?? '0'), MONEY_SCALE);
        $net   = bcsub($gross, $vat, MONEY_SCALE);

        $key     = strtolower(trim((string)$item['product_name']));
        $link    = (string)($item['purchase_order_item_id'] ?? '');
        $po_price = $link !== '' && isset($po_price_ids[$link]) ? $po_price_ids[$link] : ($po_prices[$key] ?? null);
        $po_net  = $po_price !== null ? roundMoneyHalfUp(bcmul($qty, $po_price, 6), MONEY_SCALE) : $net;

        $splits[$item['id']] = [
            'product_name' => (string)$item['product_name'],
            'po_matched'   => $po_price !== null,
            'quantity' => $qty,
            'gross'    => $gross,
            'vat'      => $vat,
            'net'      => $net,
            'po_net'   => $po_net,
            'variance' => bcsub($net, $po_net, MONEY_SCALE),
        ];
    }
    return $splits;
}

/**
 * Pemisahan per item Sales Invoice, dalam mata uang faktur. Kunci: id item faktur.
 * Memakai metode pajak SI per perusahaan, sama dengan calculateSalesInvoiceTotal.
 */
function salesInvoiceItemSplits($conn, string $company_id, string $si_id): array {
    $method = getSalesInvoiceDocTaxMethod($conn, $company_id, $si_id);
    $so_ppn = getSalesInvoiceSoPpn($conn, $si_id);

    $splits = [];
    foreach (dbAll($conn, "SELECT id, quantity, unit_price, tax FROM " . APP_SCHEMA . ".sales_invoice_item
            WHERE sales_invoice_id = ? AND deleted_at IS NULL", [$si_id]) as $item) {
        $qty   = (string)$item['quantity'];
        $price = (string)$item['unit_price'];
        $tax   = (string)$item['tax'];

        $net   = roundMoneyHalfUp(bcmul($qty, $price, 6), MONEY_SCALE);
        $gross = roundMoneyHalfUp(salesInvoiceLineTotal($qty, $price, $tax, $method, $so_ppn['percentage'], $so_ppn['name']), MONEY_SCALE);

        $splits[$item['id']] = [
            'quantity' => $qty,
            'gross'    => $gross,
            'net'      => $net,
            'ppn'      => bcsub($gross, $net, MONEY_SCALE),
        ];
    }
    return $splits;
}

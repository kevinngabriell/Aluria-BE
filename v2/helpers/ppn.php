<?php

require_once __DIR__ . '/sql_numeric.php';
require_once __DIR__ . '/db.php';

// Satu sumber aturan PPN untuk Sales Order, ekspor SO, dan notifikasi (BE-TRX-29).
// Tarif dibaca dari master ppn_type (ppn_percentage + ppn_name). Sebelumnya hanya 11% dan 12%
// yang diakui; tarif lain menghasilkan pajak 0 secara diam-diam.
//
// Metode "11/12": pajak = 11/12 × 12% dari dasar, yaitu efektif 11%. Metode ini dikenali dari
// ppn_percentage = 12 dan ppn_name yang memuat "11/12", sama seperti sebelumnya.
//
// Catatan: Sales Invoice belum memakai helper ini. Perhitungan pajak per item di SI langsung
// dari kolom tax dan ikut ke jurnal (lihat keputusan di docs/API_CONVENTIONS.md).

const PPN_METHOD_11_12_NAME_MARKER = '11/12';

// Faktor dasar pengenaan pajak: 1 untuk metode biasa, 11/12 untuk metode 11/12.
function ppnBaseFactor(float $ppn_percentage, ?string $ppn_name): string {
    $is_11_12 = abs($ppn_percentage - 12.0) < 0.0001 && str_contains((string)$ppn_name, PPN_METHOD_11_12_NAME_MARKER);
    return $is_11_12 ? bcdiv('11', '12', 10) : '1';
}

// Tarif efektif sebagai desimal, mis. '0.1100000000' untuk 11/12 dan '0.1000000000' untuk 10%.
function ppnEffectiveRate(float $ppn_percentage, ?string $ppn_name): string {
    $rate = bcdiv(number_format($ppn_percentage, 4, '.', ''), '100', 10);
    return bcmul($rate, ppnBaseFactor($ppn_percentage, $ppn_name), 10);
}

// Pajak atas $amount (string desimal), dibulatkan half-up ke 2 desimal.
function calculatePpnAmount(string $amount, float $ppn_percentage, ?string $ppn_name): string {
    return roundMoneyHalfUp(bcmul($amount, ppnEffectiveRate($ppn_percentage, $ppn_name), 6), 2);
}

// Metode pajak Sales Invoice per perusahaan (BE-TRX-29, keputusan 2026-12-23).
//   'item_tax'  (default) perilaku lama: total = qty × harga × (1 + tax%). Jurnal yang sudah
//               diposting tidak berubah.
//   'ppn_master' pajak lewat helper di atas, sama dengan SO dan ekspor SO. Dipakai perusahaan
//               yang memang memakai metode 11/12 atau tarif master.
// Setiap perusahaan memilih sendiri. Lihat tabel sales_company_setting (migrasi v74).
const SALES_INVOICE_TAX_METHODS = ['item_tax', 'ppn_master'];

function getSalesInvoiceTaxMethod($conn, string $company_id): string {
    $company_sql = mysqli_real_escape_string($conn, $company_id);
    $result = mysqli_query($conn, "SELECT sales_invoice_tax_method FROM " . APP_SCHEMA . ".sales_company_setting
        WHERE company_id = '$company_sql' LIMIT 1");
    $row = $result ? mysqli_fetch_assoc($result) : null;
    $method = $row['sales_invoice_tax_method'] ?? 'item_tax';
    return in_array($method, SALES_INVOICE_TAX_METHODS, true) ? $method : 'item_tax';
}

// BE-61: metode pajak yang dipakai SAAT faktur dibuat, disimpan di sales_invoice.tax_method.
// Faktur lama yang belum punya nilai (NULL) memakai pengaturan perusahaan saat ini, sama seperti dulu.
// Mengganti pengaturan tidak lagi mengubah pemisahan PPN faktur yang sudah ada.
function getSalesInvoiceDocTaxMethod($conn, string $company_id, string $sales_invoice_id): string {
    $row = dbOne($conn, "SELECT tax_method FROM " . APP_SCHEMA . ".sales_invoice
        WHERE id = ? AND company_id = ? LIMIT 1", [$sales_invoice_id, $company_id]);
    $method = $row['tax_method'] ?? null;
    return in_array($method, SALES_INVOICE_TAX_METHODS, true) ? $method : getSalesInvoiceTaxMethod($conn, $company_id);
}

// Total satu baris SI. $so_ppn berisi persentase dan nama ppn_type dari SO induk; dipakai untuk
// menebak metode 11/12 hanya jika tarif item sama dengan tarif SO.
function salesInvoiceLineTotal(string $quantity, string $unit_price, string $tax, string $method, ?float $so_ppn_percentage, ?string $so_ppn_name): string {
    if ($method === 'ppn_master') {
        $dpp      = roundMoneyHalfUp(bcmul($quantity, $unit_price, 6), 2);
        $tax_name = $so_ppn_percentage !== null && abs((float)$tax - $so_ppn_percentage) < 0.0001 ? (string)$so_ppn_name : '';
        return bcadd($dpp, calculatePpnAmount($dpp, (float)$tax, $tax_name), 2);
    }
    return bcmul(bcmul($quantity, $unit_price, 6), bcadd('1', bcdiv($tax, '100', 6), 6), 6);
}

// FE-PAGE-02: vat dan total baris pembelian dihitung di server dari ppn_type dokumen (PO).
// Nilai vat/total dari client TIDAK dipakai. ppn_type_id kosong = dokumen import (tanpa PPN).
// Basis dan pembulatan sama dengan SO: dpp dibulatkan half-up ke 2 desimal, lalu calculatePpnAmount().
function purchaseLineAmounts($conn, ?string $ppn_type_id, string $quantity, string $unit_price): array {
    static $ppn_rows = []; // BE-79: satu query per jenis PPN per request, bukan per item
    $dpp = roundMoneyHalfUp(bcmul($quantity, $unit_price, 6), 2);
    $vat = '0';
    if ($ppn_type_id !== null && trim($ppn_type_id) !== '') {
        $id  = mysqli_real_escape_string($conn, trim($ppn_type_id));
        if (!array_key_exists($id, $ppn_rows)) {
            $res = mysqli_query($conn, "SELECT ppn_percentage, ppn_name FROM " . APP_SCHEMA . ".ppn_type WHERE id = '$id' LIMIT 1");
            $ppn_rows[$id] = ($res ? mysqli_fetch_assoc($res) : null) ?: null;
        }
        $row = $ppn_rows[$id];
        if (!$row) {
            throw new RuntimeException("ppn_type_id $id tidak ditemukan");
        }
        $vat = calculatePpnAmount($dpp, (float)$row['ppn_percentage'], (string)($row['ppn_name'] ?? ''));
    }
    return ['vat' => $vat, 'total' => bcadd($dpp, $vat, 2)];
}

// ppn_type_id milik dokumen induk. $doc_table: purchase_order | purchase_invoice | purchase_receive.
// Null bila dokumen tidak ditemukan di company ini atau memang import.
function purchaseOrderPpnTypeIdForDoc($conn, string $doc_table, string $doc_id, string $company_id): ?string {
    $id  = mysqli_real_escape_string($conn, $doc_id);
    $co  = mysqli_real_escape_string($conn, $company_id);
    $sql = $doc_table === 'purchase_order'
        ? "SELECT ppn_type_id FROM " . APP_SCHEMA . ".purchase_order WHERE id = '$id' AND company_id = '$co' AND deleted_at IS NULL LIMIT 1"
        : "SELECT po.ppn_type_id FROM " . APP_SCHEMA . ".$doc_table d
           JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = d.purchase_order_id AND po.company_id = d.company_id
           WHERE d.id = '$id' AND d.company_id = '$co' AND d.deleted_at IS NULL LIMIT 1";
    $res = mysqli_query($conn, $sql);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    return ($row && $row['ppn_type_id'] !== null && $row['ppn_type_id'] !== '') ? (string)$row['ppn_type_id'] : null;
}

// Hitung ulang vat dan total satu item dari quantity/unit_price yang tersimpan. Dipanggil setelah UPDATE item,
// supaya perubahan qty atau harga tidak meninggalkan pajak lama. $item_table: purchase_order_item | purchase_invoice_item | purchase_receive_item.
// $values: quantity dan unit_price yang baru saja ditulis pemanggil. Bila diisi, SELECT ulang dilewati (BE-79).
function recalcPurchaseItemTax($conn, string $item_table, string $item_id, ?string $ppn_type_id, ?array $values = null): void {
    $id  = mysqli_real_escape_string($conn, $item_id);
    if ($values !== null) {
        $row = ['quantity' => $values['quantity'], 'unit_price' => $values['unit_price']];
    } else {
        $res = mysqli_query($conn, "SELECT quantity, unit_price FROM " . APP_SCHEMA . ".$item_table WHERE id = '$id' LIMIT 1");
        $row = $res ? mysqli_fetch_assoc($res) : null;
    }
    if (!$row) return;
    $amt = purchaseLineAmounts($conn, $ppn_type_id, (string)$row['quantity'], (string)$row['unit_price']);
    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".$item_table SET vat = '{$amt['vat']}', total = '{$amt['total']}' WHERE id = '$id'");
}

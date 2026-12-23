<?php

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

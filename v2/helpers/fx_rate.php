<?php

require_once __DIR__ . '/finance_payment.php';
require_once __DIR__ . '/sql_numeric.php'; // sqlPositiveDecimal (BE-28)

// ── Kurs ke IDR untuk agregat lintas dokumen (BE-RPT-04) ─────────────────────
// Aturan: semua total yang dijumlahkan lintas dokumen memakai IDR.
//   nilai_IDR = nilai_valas × kurs   (sama dengan jurnal, lihat postPurchaseInvoiceRecognition)
// Kurs kosong atau nol berarti IDR, sama dengan default di jurnal (1.000000).
// Fungsi-fungsi ini menghasilkan potongan SQL. Alias tabel harus sesuai dengan query pemanggil.

// Kurs invoice pembelian untuk satu nomor invoice milik supplier fp.supplier_id.
// BE-09: nomor faktur pembelian ditentukan supplier, jadi pencarian wajib ikut pihak. Kalau tidak,
// kurs bisa diambil dari faktur supplier lain yang kebetulan bernomor sama.
// Aturannya sama dengan getPurchaseInvoiceRecognitionRate() (BE-TRX-14), jadi outstanding IDR cocok dengan jurnal.
// Dipakai di query yang GROUP BY fp.supplier_id, fp.invoice_number (ONLY_FULL_GROUP_BY: fp.supplier_id
// harus ikut GROUP BY karena dipakai di subquery).
function fxSqlPurchaseKursForInvoice(): string {
    return "COALESCE(NULLIF((SELECT pik.kurs FROM " . APP_SCHEMA . ".purchase_invoice pik
            WHERE pik.invoice_display_number = fp.invoice_number AND pik.company_id = fp.company_id
              AND pik.supplier_id = fp.supplier_id AND pik.deleted_at IS NULL
            ORDER BY pik.created_at ASC LIMIT 1), 0), 1)";
}

// Sisa hutang (AP) dalam IDR. Satu-satunya definisi AP IDR. Jangan tulis ulang di tempat lain.
// Dipakai di query yang GROUP BY fp.supplier_id, fp.invoice_number (BE-09).
// Dibulatkan ke 2 desimal per invoice, seperti roundMoneyHalfUp() di jurnal. Tanpa ini bcadd() memotong sen.
function fxSqlPayableOutstandingIdr(): string {
    return "ROUND((" . FINANCE_INVOICE_OUTSTANDING_SQL . ") * " . fxSqlPurchaseKursForInvoice() . ", 2)";
}

// ── Aturan kurs satu pintu (BE-28) ─────────────────────────────────────────────
// Kurs hanya bermakna untuk mata uang asing. Untuk IDR (atau dokumen tanpa mata uang) kurs dipaksa 1,
// apa pun yang dikirim klien. Semua modul (faktur pembelian, faktur penjualan, pelunasan, revisi)
// memakai dua fungsi ini, supaya tidak ada aturan kurs yang berbeda per modul.

// Mata uang dianggap IDR bila kosong atau IDR. Sama dengan isForeignCurrencyCode() yang lama.
function fxIsIdrCurrency(?string $currency_code): bool {
    $code = strtoupper(trim((string)$currency_code));
    return $code === '' || $code === 'IDR';
}

// Versi PHP untuk input tulis. Mengembalikan ekspresi SQL siap pakai: '1' untuk IDR, angka positif untuk
// valas, dan 'NULL' bila valas tanpa kurs (pemanggil memutuskan apakah itu error).
// Kurs valas yang diisi harus > 0 (sqlPositiveDecimal melempar 400 bila tidak).
function fxKursSqlForCurrency(?string $currency_code, $raw_kurs): string {
    if (fxIsIdrCurrency($currency_code)) {
        return '1';
    }
    if ($raw_kurs === null || $raw_kurs === '') {
        return 'NULL';
    }
    return sqlPositiveDecimal($raw_kurs, 'kurs');
}

// Kurs untuk baris pembelian per item (purchase_invoice_item.unit_price dalam mata uang invoice).
const SQL_KURS_PURCHASE_INVOICE = "COALESCE(NULLIF(pi.kurs, 0), 1)";
// Kurs sales invoice (v77). Kurs NULL berarti IDR. Dipakai di query yang sudah join sales_invoice si.
const SQL_KURS_SALES_INVOICE = "COALESCE(NULLIF(si.kurs, 0), 1)";

// Kurs sales invoice untuk satu nomor invoice milik customer fp.customer_id (BE-09, lihat catatan di atas).
// Aturannya sama dengan kurs yang diakui di jurnal (v77).
// Dipakai di query yang GROUP BY fp.customer_id, fp.invoice_number.
function fxSqlSalesKursForInvoice(): string {
    return "COALESCE(NULLIF((SELECT sik.kurs FROM " . APP_SCHEMA . ".sales_invoice sik
            WHERE sik.invoice_display_number = fp.invoice_number AND sik.company_id = fp.company_id
              AND sik.customer_id = fp.customer_id AND sik.deleted_at IS NULL
            ORDER BY sik.created_at ASC LIMIT 1), 0), 1)";
}

// Sisa piutang (AR) dalam IDR. Satu-satunya definisi AR IDR, sama polanya dengan fxSqlPayableOutstandingIdr().
// Dibulatkan ke 2 desimal per invoice. Dipakai di query yang GROUP BY fp.customer_id, fp.invoice_number.
function fxSqlReceivableOutstandingIdr(): string {
    return "ROUND((" . FINANCE_INVOICE_OUTSTANDING_SQL . ") * " . fxSqlSalesKursForInvoice() . ", 2)";
}

// Kurs untuk baris order penjualan per item (sales_order_item.unit_price dalam mata uang order).
const SQL_KURS_SALES_ORDER_ITEM = "COALESCE(NULLIF(soi.kurs, 0), 1)";
// Kurs pembayaran. Sama dengan pengali di jurnal pelunasan (postFinancePaymentSettlement).
const SQL_KURS_FINANCE_PAYMENT  = "COALESCE(NULLIF(fp.exchange_rate, 0), 1)";

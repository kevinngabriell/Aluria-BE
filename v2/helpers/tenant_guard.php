<?php

// BE-TRX-15: referensi FK ke master yang tenant-scoped (punya company_id) harus milik company
// yang sedang login. Tanpa pengecekan ini, id dari tenant lain bisa tersimpan, lalu query detail
// dan export ikut menampilkan nama, alamat, dan PIC-nya.
//
// Lookup global (payment_term, payment_method, origin, purchase_type, currency, ppn_type,
// shipment_period) tidak punya company_id, sehingga tidak masuk daftar ini.

require_once __DIR__ . '/db.php';

const TENANT_REF_TABLES = [
    'supplier',
    'customer',
    'bank_account',
    'product',
    'purchase_order',
    'purchase_invoice',
    'sales_order',
    'sales_delivery',
    'sales_invoice',
    'warehouse_lot',
    'warehouse_location',
];

// True kalau $id kosong (referensi opsional) atau milik $company_id dan belum dihapus.
// Pemanggil menjawab dengan 404 "<Nama> not found" bila false, dengan pola yang sama seperti
// pengecekan lain di modul ini.
function isTenantRefValid($conn, string $table, $id, string $company_id): bool {
    if (!in_array($table, TENANT_REF_TABLES, true)) {
        throw new InvalidArgumentException("Table is not tenant-scoped: $table");
    }
    if ($id === null || trim((string)$id) === '') {
        return true;
    }
    $row = dbOne($conn,
        "SELECT 1 AS ok FROM " . APP_SCHEMA . ".$table WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1",
        [trim((string)$id), $company_id]);
    return (bool)$row;
}

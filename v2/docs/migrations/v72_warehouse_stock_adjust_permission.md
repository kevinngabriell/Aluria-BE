# Aluria Schema Addendum — v72: permission `warehouse.stock.adjust` (BE-TRX-09)

Koreksi stok manual (`transaction_type = adjustment` di `POST /warehouse-transaction`) sekarang butuh
permission `warehouse.stock.adjust` dan kolom `notes` sebagai alasan koreksi. Sebelumnya cukup
`warehouse_transaction.create`.

Key ini belum ada di `app_permission`. Sama seperti v67, berikan ke **Business Owner** dulu. Role lain
(mis. Kepala Gudang) kehilangan kemampuan koreksi sampai grant-nya diputuskan. Jalankan di database
**core** (`movira_core_{env}`) sebelum deploy kode.

```sql
USE `movira_core_dev`;   -- ganti ke movira_core untuk prod
SET @app_id  := 'appe16592dc7b88eab9';   -- prod: app_id Aluria prod
SET @bo_role := (SELECT app_role_id FROM app_role WHERE app_id = @app_id AND role_name = 'Business Owner' LIMIT 1);

INSERT INTO app_permission (permission_id, app_id, permission_key, module, label, description)
SELECT UUID(), @app_id, 'warehouse.stock.adjust', 'Warehouse', 'Stock Adjustment (koreksi stok manual)', ''
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM app_permission p WHERE p.app_id = @app_id AND p.permission_key = 'warehouse.stock.adjust');

INSERT INTO app_role_permission (app_role_id, permission_id)
SELECT @bo_role, p.permission_id
FROM app_permission p
WHERE p.app_id = @app_id AND p.permission_key = 'warehouse.stock.adjust'
  AND NOT EXISTS (SELECT 1 FROM app_role_permission rp WHERE rp.app_role_id = @bo_role AND rp.permission_id = p.permission_id);
```

## Verifikasi

1. `SELECT COUNT(*) FROM app_role_permission rp JOIN app_permission p ON p.permission_id = rp.permission_id WHERE p.permission_key = 'warehouse.stock.adjust' AND rp.app_role_id = @bo_role;` menghasilkan 1.
2. Sebagai Business Owner: `POST /warehouse-transaction` dengan `transaction_type: adjustment` dan `notes` terisi → 201.
3. Sebagai role tanpa grant: 403. Tanpa `notes`: 400.

## Catatan

- Keputusan role mana yang boleh koreksi stok masih terbuka, sama seperti v67.
- Migrasi ini tidak mengubah data stok. Saldo lot yang sudah ada tetap; koreksi baru hanya lewat transaksi.

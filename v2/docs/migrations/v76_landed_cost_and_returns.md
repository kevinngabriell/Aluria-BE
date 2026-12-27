# Aluria Schema Addendum — v76: metode HPP (landed cost) dan retur

Catatan nomor: v75 sudah dipakai `v75_platform_permission_keys.md`, jadi migrasi ini v76.

Tindak lanjut BE-TRX-21 (`CODE_REVIEW_2026-12-22.md`): retur fisik dengan dampak stok dan tagihan, serta
metode HPP per perusahaan (rata-rata atau FIFO). Migrasi ini harus dijalankan **sebelum deploy kode**.

Berkas kode yang terkait: `helpers/landed_cost.php`, `helpers/document_return.php`,
`purchase/purchase-return/index.php`, `sales/sales-return/index.php`, `sales/landed-cost-setting/index.php`,
serta perubahan di `purchase/purchase-receive/index.php`, `sales/sales-delivery/index.php`, dan `sales/sales-profit/index.php`.

## 1. Harga lot dan harga item Surat Jalan

```sql
SET @schema := 'aluria_dev';
ALTER TABLE `aluria_dev`.`warehouse_lot` ADD COLUMN `unit_cost` DECIMAL(18,4) NULL AFTER `end_balance`;
ALTER TABLE `aluria_dev`.`sales_delivery_item`
  ADD COLUMN `unit_cost_fifo` DECIMAL(18,4) NULL,
  ADD COLUMN `unit_cost_average` DECIMAL(18,4) NULL;
```

- `warehouse_lot.unit_cost` diisi saat Penerimaan barang (PR) di-approve, dari `unit_price` item PR.
  Lot lama tanpa harga tetap NULL. Metode rata-rata dan FIFO yang melibatkan lot NULL menghasilkan NULL
  (tidak dipaksa 0), supaya laporan tidak diam-diam salah.
- `sales_delivery_item.unit_cost_fifo` dan `unit_cost_average` diisi saat Surat Jalan di-approve:
  - FIFO: rata-rata harga lot yang benar-benar dikeluarkan (urutan lot tertua).
  - Rata-rata: rata-rata tertimbang saldo lot yang ada **sebelum** stok keluar.

## 2. Metode HPP per perusahaan

```sql
ALTER TABLE `aluria_dev`.`sales_company_setting`
  ADD COLUMN `landed_cost_method` VARCHAR(16) NOT NULL DEFAULT 'manual';
```

Nilai: `manual` (default, perilaku lama: `landed_cost` diisi user), `fifo`, `average`.
Diubah lewat `PUT /landed-cost-setting` (permission `sales_profit.approve`).

Dampak: saat metode bukan `manual`, Sales Profit mengabaikan input `landed_cost` dan memakai rata-rata
tertimbang dari Surat Jalan untuk SO yang sama. Kalau belum ada Surat Jalan approved untuk produk itu,
simpan ditolak 422.

## 3. Retur pembelian dan retur penjualan

```sql
CREATE TABLE `aluria_dev`.`purchase_return` (
  `id`                    VARCHAR(36)  NOT NULL,
  `company_id`            VARCHAR(36)  NOT NULL,
  `return_display_number` VARCHAR(64)  NOT NULL,
  `purchase_invoice_id`   VARCHAR(36)  NOT NULL,
  `supplier_id`           VARCHAR(36)  NOT NULL,
  `return_date`           DATE         NOT NULL,
  `refund_method`         ENUM('credit_note','cash_refund') NOT NULL,
  `bank_account_id`       VARCHAR(36)  NULL,
  `location_id`           VARCHAR(36)  NOT NULL,
  `notes`                 VARCHAR(500) NULL,
  `total_amount`          DECIMAL(18,2) NOT NULL DEFAULT 0,  -- termasuk PPN (yang mengubah hutang / bank)
  `ppn_amount`            DECIMAL(18,2) NOT NULL DEFAULT 0,  -- bagian PPN dari total_amount
  `status_id`             VARCHAR(36)  NOT NULL,
  `approved_by`           VARCHAR(255) NULL,
  `approved_at`           DATETIME     NULL,
  `created_by`            VARCHAR(255) NULL,
  `created_at`            DATETIME     NULL,
  `updated_by`            VARCHAR(255) NULL,
  `updated_at`            DATETIME     NULL,
  `deleted_at`            DATETIME     NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pr_number` (`company_id`, `return_display_number`),
  KEY `idx_pr_invoice` (`purchase_invoice_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `aluria_dev`.`purchase_return_item` (
  `id`                  VARCHAR(36)  NOT NULL,
  `purchase_return_id`  VARCHAR(36)  NOT NULL,
  `invoice_item_id`     VARCHAR(36)  NOT NULL,
  `product_id`          VARCHAR(36)  NULL,
  `product_name`        VARCHAR(255) NOT NULL,
  `quantity`            DECIMAL(18,3) NOT NULL,
  `unit_price`          DECIMAL(18,4) NOT NULL,
  `amount`              DECIMAL(18,2) NOT NULL,            -- sebelum PPN
  `ppn_amount`          DECIMAL(18,2) NOT NULL DEFAULT 0,
  `created_by`          VARCHAR(255) NULL,
  `created_at`          DATETIME     NULL,
  `deleted_at`          DATETIME     NULL,
  PRIMARY KEY (`id`),
  KEY `idx_pri_return` (`purchase_return_id`),
  KEY `idx_pri_invoice_item` (`invoice_item_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- sales_return dan sales_return_item: struktur sama, dengan kolom berikut sebagai pengganti:
--   sales_return.purchase_invoice_id -> sales_invoice_id, supplier_id -> customer_id,
--   kolom nomor sama (return_display_number), item_fk sales_return_id.
```

Buat juga `sales_return` dan `sales_return_item` dengan struktur yang sama (termasuk kolom `ppn_amount` di header dan item). Ganti `purchase_*` dengan
`sales_*` dan `supplier_id` dengan `customer_id`. Nomor: `RB-{KODE}-{YYYYMM}-{seq}` (pembelian) dan
`RJ-{KODE}-{YYYYMM}-{seq}` (penjualan), counter per bulan di `document_sequence` (v70).

Status memakai `purchase_status` dan `sales_status` yang sudah ada (Draft, Approved). Tidak ada status baru.

## 4. Permission

| Key | Dipakai oleh |
|---|---|
| `purchase_return.create` / `.update` / `.delete` | POST dan DELETE draft `/purchase-return` (lewat `requireModuleWrite`) |
| `purchase_return.approve` | `PATCH /purchase-return/{id}/approve` |
| `sales_return.create` / `.update` / `.delete` | POST dan DELETE draft `/sales-return` |
| `sales_return.approve` | `PATCH /sales-return/{id}/approve` |

```sql
USE `movira_core_dev`;
SET @app_id  := 'appe16592dc7b88eab9';
SET @bo_role := (SELECT app_role_id FROM app_role WHERE app_id = @app_id AND role_name = 'Business Owner' LIMIT 1);

INSERT INTO app_permission (permission_id, app_id, permission_key, module, label, description)
SELECT UUID(), @app_id, k.key_name, k.module_name, k.label, ''
FROM (
  SELECT 'purchase_return.create' AS key_name, 'Purchase' AS module_name, 'Create purchase return' AS label
  UNION ALL SELECT 'purchase_return.update', 'Purchase', 'Update purchase return'
  UNION ALL SELECT 'purchase_return.delete', 'Purchase', 'Delete purchase return draft'
  UNION ALL SELECT 'purchase_return.approve', 'Purchase', 'Approve purchase return'
  UNION ALL SELECT 'sales_return.create', 'Sales', 'Create sales return'
  UNION ALL SELECT 'sales_return.update', 'Sales', 'Update sales return'
  UNION ALL SELECT 'sales_return.delete', 'Sales', 'Delete sales return draft'
  UNION ALL SELECT 'sales_return.approve', 'Sales', 'Approve sales return'
) k
WHERE NOT EXISTS (SELECT 1 FROM app_permission p WHERE p.app_id = @app_id AND p.permission_key = k.key_name);

INSERT INTO app_role_permission (app_role_id, permission_id)
SELECT @bo_role, p.permission_id FROM app_permission p
WHERE p.app_id = @app_id AND (p.permission_key LIKE 'purchase_return.%' OR p.permission_key LIKE 'sales_return.%')
  AND NOT EXISTS (SELECT 1 FROM app_role_permission rp WHERE rp.app_role_id = @bo_role AND rp.permission_id = p.permission_id);
```

Catatan: kode modul purchase/sales di tabel `app_permission` (kolom `module`) dipakai hanya untuk tampilan.
Periksa nilai yang dipakai master permission yang ada (mis. `Purchase` atau `purchase`) sebelum dijalankan.

## 5. Jurnal nomor (journal_number)

Tidak ada migrasi baru: kolom `general_journal.journal_number` sudah ada sejak v33. Nomor dialokasikan
lewat `document_sequence` (v70) dengan format `JU-{KODE}-{YYYYMM}-{seq}`, reset per bulan.
Pastikan `app_company.company_code` terisi untuk setiap perusahaan. Kalau kosong, posting jurnal gagal dengan pesan jelas.

## Verifikasi

```sql
SHOW COLUMNS FROM aluria_dev.warehouse_lot LIKE 'unit_cost';
SHOW COLUMNS FROM aluria_dev.sales_delivery_item LIKE 'unit_cost%';
SHOW COLUMNS FROM aluria_dev.sales_company_setting LIKE 'landed_cost_method';
SHOW CREATE TABLE aluria_dev.purchase_return\G
```

Uji: set metode `fifo`, approve Penerimaan barang dengan harga, approve Surat Jalan, lalu cek
`unit_cost_fifo` di item. Setelah itu buat dan approve retur penjualan dan cek saldo AR serta jurnal `JU-...`.

## Status

Belum dijalankan di DEV maupun PROD. Belum ada tes integrasi terhadap MySQL.


## Akun PPN dan selisih harga (tanpa DDL)

Akun `PPN MASUKAN` (asset), `PPN KELUARAN` (liability), dan `SELISIH HARGA PEMBELIAN` (expense) dicari lewat nama
di chart perusahaan. Kalau belum ada, dibuat otomatis saat posting pertama yang membutuhkannya, dengan kode
pertama yang belum dipakai dari daftar di `helpers/tax_accounts.php`. Akun yang sudah ada tidak diubah.
Kalau kode di daftar itu sudah penuh, posting gagal dengan 422 dan akun harus dibuat manual.

## Jurnal yang berubah (berlaku untuk dokumen baru setelah deploy)

- PI approve: `Dr Beban (harga PO) + Dr/Cr Selisih harga + Dr PPN Masukan / Cr Hutang (total)`.
- SI approve: `Dr Piutang (total) / Cr Pendapatan (sebelum PPN) + Cr PPN Keluaran`.
- Retur: mengikuti bentuk jurnal faktur asalnya. Faktur yang diposting sebelum deploy tidak diubah dan dibalik
  dalam bentuk kotor. Jurnal lama tidak di-restate.

## Model persediaan (metode average / fifo)

Tidak ada DDL. Metode yang sama di `sales_company_setting.landed_cost_method` mengatur dua hal:
- `manual` (default): perilaku lama. Pembelian masuk beban, HPP tidak dijurnal.
- `average` / `fifo`: pembelian (PI) masuk `PERSEDIAAN BARANG DAGANG` sebesar harga PO. Saat Surat Jalan di-approve,
  `Dr HARGA POKOK PENJUALAN / Cr PERSEDIAAN BARANG DAGANG` sebesar biaya barang yang keluar. Retur penjualan membalik HPP,
  retur pembelian mengkredit Persediaan. Akun dibuat otomatis kalau belum ada.

Syarat: FIFO otomatis di pengaturan gudang harus aktif, dan setiap lot yang keluar harus punya `unit_cost`
(lot dari PR setelah v76). Surat Jalan yang tidak memenuhi syarat ini ditolak dengan 409.

Perubahan metode hanya berlaku untuk dokumen setelahnya. Stok lama tanpa `unit_cost` akan membuat Surat Jalan ditolak
di metode average/fifo, jadi ganti metode di awal periode dan lengkapi harga lot lama lebih dulu.

### GRNI dan jurnal stok manual (model persediaan)

- PR approve: `Dr PERSEDIAAN BARANG DAGANG / Cr PENERIMAAN BARANG BELUM DITAGIH (GRNI)` sebesar qty x harga PO.
  Berjalan walau auto stock-in gudang mati. PO valas ditolak (422) karena PR belum punya kurs.
- PI approve: GRNI dilunasi untuk item yang cocok PO. Item di luar PO langsung ke persediaan. Selisih harga dan PPN tetap.
- Void PI membalik jurnal PI, jadi GRNI kembali (barang tetap diterima, faktur batal).
- Stock in, stock out, dan adjustment manual dijurnal dari harga lot. Stock in/adjustment: Dr Persediaan / Cr SELISIH
  PERSEDIAAN. Stock out: Dr HPP / Cr Persediaan. Lot tanpa `unit_cost` menolak (409). Pembatalan transaksi manual
  membalik jurnalnya. Transfer tidak dijurnal.
- Akun baru dibuat otomatis: `PENERIMAAN BARANG BELUM DITAGIH` (liability), `SELISIH PERSEDIAAN` (expense).

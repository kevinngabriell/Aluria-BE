# Aluria Schema Addendum — v73: gudang asal Surat Jalan dan kebijakan shortfall

Tindak lanjut BE-TRX-27 (`CODE_REVIEW_2026-12-22.md`). Dua masalah:

1. FIFO approval Surat Jalan mengambil stok dari gudang mana pun, padahal DO dikirim dari
   gudang tertentu. DO tidak menyimpan lokasi sama sekali.
2. Jika stok kurang, DO tetap di-approve. Selisihnya hanya masuk audit log, sehingga barang
   fisik keluar tanpa pengurangan stok sistem.

## Schema changes

1. **`sales_delivery.location_id`** (new, `VARCHAR(50) NULL`, mengikuti `warehouse_location.id`).
   Gudang asal DO. Nullable supaya DO lama tidak rusak. DO tanpa lokasi tetap di-approve, FIFO
   lintas lokasi seperti sebelumnya, dan approval mencatat `warehouse_sync_no_location` di audit log.
2. **`warehouse_company_setting.shortfall_policy`** (new, `VARCHAR(32) NOT NULL DEFAULT 'block'`).
   Nilai: `block` (default) atau `allow_with_flag`.

```sql
ALTER TABLE aluria_dev.sales_delivery
  ADD COLUMN location_id VARCHAR(50) NULL AFTER sales_order_id;

ALTER TABLE aluria_dev.warehouse_company_setting
  ADD COLUMN shortfall_policy VARCHAR(32) NOT NULL DEFAULT 'block' AFTER auto_stock_in_enabled;
```

Jalankan dengan `php v2/scripts/apply_v73_sales_delivery_location_shortfall_policy.php`.
Script ini idempotent (cek `information_schema` dulu).

## Perilaku baru

- **FIFO per lokasi.** Jika `location_id` terisi, lot yang diambil hanya dari gudang itu.
  Query lot tetap `FOR UPDATE` di dalam transaksi `withDocumentLock()`.
- **`shortfall_policy = block`.** Jika ada item yang stoknya kurang, approval ditolak dengan
  409 dan daftar item yang kurang. Pengecekan dilakukan sebelum `stock_out` ditulis, jadi tidak
  ada yang perlu di-rollback manual. Status DO tetap Draft.
- **`shortfall_policy = allow_with_flag`.** Approval tetap jalan. Stok diambil sebisanya dan
  selisih dicatat di audit log `warehouse_sync_shortfall`. Stok lot tidak pernah negatif karena
  `applyWarehouseLotDelta()` tetap menolak saldo di bawah nol.

Catatan penamaan: review awal mengusulkan `allow_negative_with_flag`. Nama itu tidak dipakai
karena stok tidak boleh negatif. Dengan `allow_with_flag`, selisih hanya tercatat di audit.

## Endpoint

- `POST/PUT` sales delivery menerima `location_id` (opsional). String kosong pada PUT melepas
  lokasi. Lokasi divalidasi dengan `isTenantRefValid('warehouse_location', ...)`.
- `GET/PUT /warehouse-setting` menerima `shortfall_policy`. Nilai lain selain dua di atas
  ditolak dengan 400.

## Dampak yang perlu diperhatikan

- Default `block` mengubah perilaku perusahaan yang sebelumnya membiarkan DO dengan stok kurang
  ter-approve. Perusahaan yang ingin perilaku lama cukup set `shortfall_policy = allow_with_flag`.
- Frontend perlu mengirim `location_id` pada form DO agar FIFO per lokasi aktif. Sampai FE
  berubah, DO baru tanpa lokasi tetap jalan (lintas lokasi, dicatat audit).

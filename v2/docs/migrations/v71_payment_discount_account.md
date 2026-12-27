# Aluria Schema Addendum — v71: akun default diskon pelunasan (BE-TRX-08)

Diskon pada pembayaran (`finance_payment.discount_amount`) sekarang ikut mengurangi sisa tagihan
dan diposting ke jurnal. Akun lawannya adalah akun default **"Diskon pelunasan"** (tipe `expense`).
Flag baru: `account_code.is_default_payment_discount`.

Tanpa flag ini, pembayaran yang membawa diskon ditolak dengan 400, dan approval yang sudah punya
diskon akan gagal dengan 409. Pembayaran tanpa diskon tidak terpengaruh.

> Sejak 2026-12-27 flag ini hanya dipakai untuk diskon dari **supplier**. Diskon ke pelanggan masuk ke akun
> Potongan Penjualan (role `sales_discount`) dan tidak membutuhkan flag ini. Jurnal lama dipindahkan dengan
> `scripts/reclass_customer_discount.php`.

Jalankan di database **app** (`aluria_{env}`), sebelum deploy kode BE-TRX-08.

```sql
-- 1. Tambah kolom flag (idempotent)
SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'account_code' AND COLUMN_NAME = 'is_default_payment_discount'
);
SET @sql := IF(@col_exists = 0,
  'ALTER TABLE account_code ADD COLUMN is_default_payment_discount TINYINT(1) NOT NULL DEFAULT 0',
  'SELECT ''is_default_payment_discount already exists'' AS note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
```

## 2. Isi akun per perusahaan

Per perusahaan yang punya bagan akun, pilih akun tipe `expense` untuk diskon pelunasan. Contoh
(sesuaikan kode akun dengan bagan masing-masing; jangan ditebak otomatis di prod):

```sql
-- Lihat dulu kandidatnya
SELECT company_id, id, account_code, account_code_name, account_type
FROM account_code
WHERE deleted_at IS NULL AND account_type = 'expense' AND is_active = 1
ORDER BY company_id, account_code;

-- Setelah dipastikan, set satu akun per perusahaan
UPDATE account_code SET is_default_payment_discount = 1
WHERE id = '<account_code.id>' AND company_id = '<company_id>' AND deleted_at IS NULL;
```

## Verifikasi setelah migrasi

1. `SELECT company_id, COUNT(*) FROM account_code WHERE is_default_payment_discount = 1 AND deleted_at IS NULL GROUP BY company_id;` menghasilkan satu baris per perusahaan yang memakai diskon.
2. Buat pembayaran dengan `discount_amount > 0` di perusahaan yang sudah diatur: 201. Di perusahaan yang belum: 400 dengan pesan "akun default Diskon pelunasan".
3. Approve pembayaran itu sampai `posted`. Jurnal `finance_payment` memuat baris akun diskon, dan total debit = total kredit.
4. Cek invoice yang outstanding-nya berkurang sebesar paid + diskon.

## Catatan

- (Berlaku sampai 2026-12-27, lihat catatan di atas.) Flag ini dipakai untuk piutang dan hutang sekaligus. Akun tipe `expense` dipakai karena potongan di kedua sisi (potongan penjualan dan diskon pembelian) sama-sama mengurangi beban/piutang dengan tanda yang konsisten di `postFinancePaymentSettlement()`. Kalau perusahaan ingin memisahkan keduanya, itu keputusan akuntansi terpisah.
- Lihat juga v70 (`document_sequence`) untuk nomor dokumen; keduanya diterapkan dalam urutan v70 lalu v71.

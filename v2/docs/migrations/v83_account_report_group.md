# Aluria Schema Addendum — v83: kelompok laporan laba rugi per akun

Laporan Laba Rugi sebelumnya hanya membedakan `account_type` (revenue / expense), jadi tidak bisa
menampilkan HPP, laba kotor, beban usaha, pendapatan/beban lain-lain, dan pajak secara terpisah.
Migrasi ini menambah kolom klasifikasi per akun. Saldo jurnal dan neraca tidak berubah; laba bersih tetap
`revenue − expense`.

Berkas kode yang memakai kolom ini: `v2/reports/profit-loss/index.php` (`PL_*`, `profitLossGroupFor`,
`buildProfitLossStatement`).

**Harus dijalankan sebelum deploy kode.** Query laba rugi membaca `ac.report_group`, jadi tanpa kolom ini
endpoint `/profit-loss` dan ekspornya gagal.

## 1. Kolom klasifikasi (idempotent)

```sql
SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'account_code' AND COLUMN_NAME = 'report_group'
);
SET @sql := IF(@col_exists = 0,
  'ALTER TABLE account_code ADD COLUMN report_group VARCHAR(32) NULL AFTER account_type',
  'SELECT ''report_group already exists'' AS note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
```

Nilai yang valid:

| Tipe akun | Nilai `report_group` |
|-----------|----------------------|
| `revenue` | `pendapatan_usaha`, `pendapatan_lain` |
| `expense` | `hpp`, `beban_usaha`, `beban_lain`, `beban_pajak` |

`NULL` atau nilai yang tidak sesuai tipe akun dianggap `pendapatan_usaha` (revenue) atau `beban_usaha`
(expense). Akun yang belum diklasifikasi tetap terhitung, hanya saja bisa muncul di kelompok yang keliru.

## 2. Isi klasifikasi per perusahaan (DEV only, perlu review)

Kode akun berbeda tiap perusahaan. Jangan jalankan backfill ini di prod tanpa memeriksa bagan akun
perusahaan tersebut. Daftar di bawah berasal dari peran akun di `helpers/tax_accounts.php` dan flag
`is_default_*`, bukan dari tebakan nama.

```sql
-- Dev: company cmp0fcd1b1c010aa508. Ganti company_id untuk perusahaan lain setelah dicek.
UPDATE aluria_dev.account_code SET report_group = 'hpp'
WHERE company_id = 'cmp0fcd1b1c010aa508' AND deleted_at IS NULL
  AND account_code IN ('501-090-000', '501-091-000',   -- HARGA POKOK PENJUALAN (peran cogs)
                       '503-001-000',                  -- PEMBELIAN (metode manual: pembelian = HPP)
                       '503-090-000', '503-091-000',   -- SELISIH HARGA PEMBELIAN
                       '503-092-000', '503-093-000');  -- SELISIH PERSEDIAAN

UPDATE aluria_dev.account_code SET report_group = 'pendapatan_usaha'
WHERE company_id = 'cmp0fcd1b1c010aa508' AND deleted_at IS NULL
  AND account_code = '401-002-000';                    -- PENDAPATAN PENJUALAN

UPDATE aluria_dev.account_code SET report_group = 'pendapatan_lain'
WHERE company_id = 'cmp0fcd1b1c010aa508' AND deleted_at IS NULL
  AND account_code = '401-001-000';                    -- PENDAPATAN LAIN-LAIN (is_default_sales_revenue di dev)

UPDATE aluria_dev.account_code SET report_group = 'beban_lain'
WHERE company_id = 'cmp0fcd1b1c010aa508' AND deleted_at IS NULL
  AND account_code = '502-004-000';                    -- BEBAN LAIN-LAIN (is_default_purchase_expense di dev)

-- Beban operasional (gaji, sewa, listrik, penyusutan, dll.) dan pajak: pemilik perlu memetakan sendiri
-- lewat master akun. Akun expense yang belum diklasifikasi default ke beban_usaha.
```

Catatan: dengan metode HPP `manual`, `503-001-000 PEMBELIAN` masuk HPP sehingga laba kotor sama dengan
`penjualan − pembelian`. Dengan metode `average` atau `fifo`, HPP dicatat ke `501-090-000` saat Surat
Jalan di-approve, dan pembelian masuk persediaan. Pada metode itu `503-001-000` seharusnya tidak lagi
berisi pembelian barang dagang.

## 3. Verifikasi

```sql
-- Laba bersih dari klasifikasi harus sama dengan revenue − expense
SELECT ac.report_group, ac.account_type, COUNT(*) AS akun
FROM aluria_dev.account_code ac
WHERE ac.company_id = 'cmp0fcd1b1c010aa508' AND ac.deleted_at IS NULL
  AND ac.account_type IN ('revenue', 'expense')
GROUP BY ac.report_group, ac.account_type
ORDER BY ac.account_type, ac.report_group;
```

Lalu bandingkan `GET /api/v2/profit-loss` sebelum dan sesudah migrasi: `net_profit` harus sama, dan
`summary.laba_bersih` juga harus sama dengan `net_profit`.

---

## PROD — NOT yet applied

Jalankan ALTER di prod hanya setelah review. Klasifikasi per perusahaan harus dibuat dari bagan akun
masing-masing, dan tidak boleh disalin dari dev.

**DEV RESULT:** belum dijalankan.

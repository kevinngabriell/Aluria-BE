# Aluria Schema Addendum — v77: jurnal voucher dalam IDR, kurs piutang, arsip rekening

Catatan nomor: v76 sudah dipakai `v76_landed_cost_and_returns.md`, jadi migrasi ini v77.

Tindak lanjut `CODE_REVIEW_2026-12-22.md`: BE-RPT-02 (neraca), BE-RPT-04 (kurs di laporan), BE-MST-02 (hapus rekening/akun
yang sudah dipakai). Keputusan yang disetujui pemilik produk: voucher dalam mata uang rekening dikonversi ke IDR dengan
kurs voucher; faktur penjualan mengikuti kurs order; rekening bisa diarsipkan.

Migrasi ini harus dijalankan **sebelum deploy kode**, lalu backfill dijalankan **sebelum** laporan dipakai lagi.

Berkas kode yang terkait:
- `helpers/finance_transaction_journal.php` (baru): baris jurnal voucher, posting, kurs.
- `helpers/posted_ledger.php`: sumber saldo tunggal sekarang `general_journal` saja.
- `helpers/fx_rate.php`: kurs AR (`fxSqlReceivableOutstandingIdr`) dan kurs penjualan (`SQL_KURS_SALES_INVOICE`).
- `finance/finance-transaction/index.php`, `finance/finance-payment/index.php`, `sales/sales-invoice/index.php`,
  `master/bank-account/index.php`.
- `scripts/backfill_voucher_journals.php` (baru).
- Laporan: `reports/balance-sheet`, `reports/cash-book`, `reports/ar-ap-report`, `reports/sales-report`, serta dashboard,
  analytics, dan digest.

## 1. Kolom baru

```sql
SET @schema := 'aluria_dev';

-- Kurs voucher (kurs ke IDR). NULL untuk voucher lama. Rekening IDR selalu disimpan 1.
ALTER TABLE `aluria_dev`.`finance_transaction`
  ADD COLUMN `exchange_rate` DECIMAL(18,6) NULL AFTER `amount`;

-- Arsip rekening. Default 1 supaya rekening yang ada tetap aktif.
ALTER TABLE `aluria_dev`.`bank_account`
  ADD COLUMN `is_active` TINYINT(1) NOT NULL DEFAULT 1;

-- Mata uang dan kurs faktur penjualan. NULL = IDR. Diisi dari sales_order_item saat faktur dibuat.
ALTER TABLE `aluria_dev`.`sales_invoice`
  ADD COLUMN `currency_id` VARCHAR(36) NULL,
  ADD COLUMN `kurs` DECIMAL(18,6) NULL;
```

Tidak ada perubahan pada tabel lain. Tidak ada index baru yang wajib; query laporan memakai index yang sudah ada.

## 2. Urutan deploy

1. Jalankan DDL di atas.
2. Backfill, dry-run dulu. Tidak ada tulisan ke database:
   ```
   php v2/scripts/backfill_voucher_journals.php --company=<company_id> --host=<db_host>
   ```
   Laporan memuat jumlah voucher yang belum punya jurnal, dan daftar voucher valas tanpa kurs yang akan dilewati.
3. Untuk voucher valas tanpa kurs, siapkan CSV `voucher_id,exchange_rate` dari bukti kurs (mis. kurs transaksi bank).
   Kurs yang diisi lewat CSV dicatat di `audit_log` dengan action `exchange_rate_backfilled`.
4. Backfill sungguhan:
   ```
   php v2/scripts/backfill_voucher_journals.php --company=<company_id> --rates-file=rates.csv --apply --host=<db_host>
   ```
   Satu transaksi per voucher. Exit code 2 kalau ada voucher yang gagal (dengan alasannya). Jalankan ulang aman: voucher yang
   sudah punya jurnal dilewati.
5. Deploy kode.

## 3. Dampak yang harus diketahui sebelum deploy

- **Neraca, laba rugi, dan buku besar turun untuk voucher lama sampai backfill selesai.** Sumber saldo sekarang hanya
  jurnal GL. Sebelumnya voucher ikut dihitung lewat `finance_transaction_detail`. Setelah backfill, angka kembali dan
  sekarang sisi bank voucher ikut tercatat (sebelumnya neraca tidak seimbang karena sisi bank tidak pernah diposting).
- **Voucher valas lama dicatat dalam IDR dengan kurs yang diberikan saat backfill**, bukan kurs historis yang tidak tersimpan.
  Kalau kurs yang dipakai salah, koreksi lewat jurnal, bukan dengan mengubah `exchange_rate` di tabel.
- **Faktur penjualan valas yang sudah di-approve sebelum v77 masih dijurnal face value** (nilai valas diperlakukan sebagai IDR).
  Migrasi ini tidak memperbaikinya otomatis. Perlu jurnal koreksi (pola yang sama dengan
  `scripts/fx_journal_correction_dryrun.php` untuk pembelian). Faktur IDR tidak terdampak.
- **Pelunasan piutang valas yang diposting sebelum v77** memakai kurs bayar untuk seluruh nilai piutang dan tidak punya
  baris selisih kurs. Ini juga perlu koreksi jurnal, dengan dasar yang sama seperti butir di atas.
- Dashboard, analytics, dan digest sekarang menampilkan AR dalam IDR. Angka AR valas akan berubah sesuai kurs faktur.
- Buku kas: voucher lama tanpa kurs tampil dengan kurs 1 sampai backfill selesai.

## 4. Kurs penutupan dan revaluasi kas valas (butir 3)

```sql
SET @schema := 'aluria_dev';

-- Kurs penutupan per mata uang dan akhir periode. Diisi sebelum revaluasi dijalankan.
CREATE TABLE `aluria_dev`.`currency_closing_rate` (
  `id`          VARCHAR(36)   NOT NULL,
  `company_id`  VARCHAR(36)   NOT NULL,
  `currency_id` VARCHAR(36)   NOT NULL,
  `period_end`  DATE          NOT NULL,
  `rate`        DECIMAL(18,6) NOT NULL,
  `created_by`  VARCHAR(255)  NULL,
  `created_at`  DATETIME      NOT NULL,
  `deleted_at`  DATETIME      NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_currency_closing_rate` (`company_id`, `currency_id`, `period_end`)
);

-- Catatan revaluasi per rekening per periode. Mencegah posting ganda.
CREATE TABLE `aluria_dev`.`fx_revaluation` (
  `id`                 VARCHAR(36)   NOT NULL,
  `company_id`         VARCHAR(36)   NOT NULL,
  `bank_account_id`    VARCHAR(36)   NOT NULL,
  `period_end`         DATE          NOT NULL,
  `valas_balance`      DECIMAL(18,2) NOT NULL,
  `closing_rate`       DECIMAL(18,6) NOT NULL,
  `carrying_idr`       DECIMAL(18,2) NOT NULL,
  `adjustment_idr`     DECIMAL(18,2) NOT NULL,
  `general_journal_id` VARCHAR(36)   NULL,
  `created_by`         VARCHAR(255)  NULL,
  `created_at`         DATETIME      NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_fx_revaluation` (`company_id`, `bank_account_id`, `period_end`)
);
```

Cara kerja (`helpers/fx_revaluation.php`, `scripts/revalue_bank_fx.php`):
- Saldo valas rekening = voucher posted (± sesuai `category_type`) + pelunasan posted yang memakai rekening itu.
- Nilai wajar = saldo valas × kurs penutupan. Penyesuaian = nilai wajar − saldo GL akun rekening.
- Jurnal ke `is_default_exchange_difference`, source `fx_revaluation`, tanggal = akhir periode.
- Dihitung ulang dari saldo GL setiap periode, jadi tidak ada jurnal pembalikan. Perubahan kurs dan transaksi baru ikut terhitung di periode berikutnya.
- Ditolak (status `error`, tidak ada posting) kalau: kurs penutupan belum diisi; ada voucher posted tanpa jurnal GL; akun GL dipakai dua rekening.
- Rekening IDR dilewati.

Asumsi: pelunasan yang memakai rekening valas diasumsikan dalam mata uang rekening itu. Kalau ada pelunasan lintas mata uang,
angka saldo valas tidak akurat dan perlu diperiksa sebelum revaluasi.

Urutan untuk akhir periode:
1. Pastikan backfill voucher sudah selesai (tidak ada voucher posted tanpa jurnal).
2. Isi kurs penutupan (CSV `currency_code,period_end,rate`) dan jalankan dry-run:
   ```
   php v2/scripts/revalue_bank_fx.php --company=<company_id> --period-end=2026-12-31 --rates-file=closing.csv --host=<db_host>
   ```
   Dry-run berjalan di dalam transaksi yang di-rollback. Kurs dari CSV dibaca, tetapi tidak ada yang tersimpan.
3. Setelah angka dicek, jalankan dengan `--apply`. Exit code 2 kalau ada rekening yang error.

### 4b. Revaluasi piutang dan utang valas (auto-reversing)

Tabel baru (`helpers/fx_subledger_revaluation.php`, `scripts/revalue_subledger_fx.php`):

```sql
CREATE TABLE `fx_revaluation_subledger` (
  `id` VARCHAR(36) NOT NULL,
  `company_id` VARCHAR(36) NOT NULL,
  `side` ENUM('ar','ap') NOT NULL,
  `currency_id` VARCHAR(36) NOT NULL,
  `period_end` DATE NOT NULL,
  `invoices` INT NOT NULL,
  `valas_balance` DECIMAL(18,2) NOT NULL,
  `closing_rate` DECIMAL(18,6) NOT NULL,
  `carrying_idr` DECIMAL(18,2) NOT NULL,
  `fair_idr` DECIMAL(18,2) NOT NULL,
  `adjustment_idr` DECIMAL(18,2) NOT NULL,
  `general_journal_id` VARCHAR(36) NULL,
  `reversal_general_journal_id` VARCHAR(36) NULL,
  `reversal_date` DATE NULL,
  `created_by` VARCHAR(100) NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_frs` (`company_id`, `side`, `currency_id`, `period_end`)
);
```

Cara kerja:
- Sisa valas per invoice sampai `period_end` = face valas − pelunasan posted (tanggal ≤ `period_end`) − diskon posted.
- Nilai historis = sisa valas × kurs faktur (sama dengan yang diakui di jurnal). Nilai wajar = sisa valas × kurs penutupan.
- Penyesuaian per mata uang = Σ nilai wajar − Σ nilai historis. Diposting pada `period_end`, dibalik pada `period_end + 1` hari dengan jumlah sama dan tanda terbalik.
- Akibatnya laporan per `period_end` menampilkan nilai wajar, sedangkan pelunasan berikutnya tetap dihitung terhadap nilai historis.
- Penjagaan, dicek sebelum posting: saldo GL akun piutang/utang (tanpa jurnal revaluasi) harus sama dengan total nilai historis sub-ledger. Kalau tidak sama, ada jurnal manual atau data lama yang perlu diperiksa dulu.
- Ditolak (status `error`) kalau: kurs penutupan belum diisi untuk mata uang yang punya sisa; invoice valas tanpa kurs (pengakuan lama, perlu koreksi jurnal dulu); akun default piutang/utang/selisih kurs belum diatur.
- Satu mata uang + sisi + periode hanya diposting sekali (unique key). Menjalankan ulang melaporkan `skip`.

Perintah:
```
php v2/scripts/revalue_subledger_fx.php --company=<company_id> --period-end=2026-12-31 --side=all --rates-file=closing.csv --host=<db_host>
php v2/scripts/revalue_subledger_fx.php --company=<company_id> --period-end=2026-12-31 --side=all --host=<db_host> --apply
```
Dry-run default. `--side` = `ar`, `ap`, atau `all`. Exit code 2 kalau ada error.

Batasan: penyesuaian dihitung dari sub-ledger (`finance_payment` + `sales_invoice` / `purchase_invoice`). Pelunasan lintas mata uang belum dimodelkan, sama seperti catatan di bagian rekening bank.

## 5. Rollback

Kolom baru aman dibiarkan (nullable atau default 1). **Jangan kembalikan kode ke versi sebelum v77 tanpa langkah tambahan.**
Versi lama membaca `finance_transaction_detail` dan juga `general_journal`, jadi setiap voucher yang sudah punya jurnal
v77 akan terhitung dua kali di neraca, laba rugi, dan buku besar.

Kalau rollback memang diperlukan, urutannya:
1. Soft-delete jurnal voucher: `UPDATE general_journal SET deleted_at = NOW() WHERE source_module = 'finance_transaction' AND deleted_at IS NULL`
   (simpan daftar id-nya dulu untuk audit).
2. Deploy kode lama.
3. Kalau v77 dipasang lagi, jalankan ulang backfill. Jurnal yang di-soft-delete tidak dianggap ada, jadi backfill membuatnya baru.

## 5. TODO: setting env lokal (setelah semua perubahan selesai)

Belum diset. Catatan ini dibuat supaya tidak terlewat. Bagian ini tidak terkait langsung dengan v77.

- `SOD_MAKER_CHECKER_ENABLED` (default `true`, dibaca di `config.php`). Maker-checker aktif: pembuat dokumen tidak boleh meng-approve dokumennya sendiri, berlaku untuk approve di modul dokumen dan `helpers/dual_approval.php`. Set `false` di `.env` hanya untuk deployment satu pengguna.
- Script yang harus dijalankan sebelum deploy, selain DDL di bagian 1: `scripts/apply_document_status_code.php` (kolom `status_code` di `purchase_status` dan `sales_status`) dan `scripts/apply_document_number_prefix_index.php` (index untuk pencarian nomor dokumen dengan prefix). Cek argumen masing-masing di header script.

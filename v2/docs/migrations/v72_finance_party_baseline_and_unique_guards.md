# Aluria Schema Addendum — v72: baseline AR/AP per pihak + UNIQUE pengaman jurnal (BE-TRX-05, BE-TRX-07)

Tiga perubahan skema, dijalankan di database **app** (`aluria_{env}`), **sebelum** deploy kode BE-TRX-04/05/06/07:

1. `finance_payment`: hapus `uq_fp_invoice_active (company_id, invoice_number, deleted_flag)`.
   Constraint itu membuat pembayaran kedua untuk invoice yang sama gagal insert (BE-TRX-07 #1),
   padahal pembayaran memang boleh banyak per invoice. Gantinya, baris **baseline** (tagihan,
   `payment_date IS NULL`) dijaga oleh kolom generated `baseline_key` yang memuat pihak + nomor invoice.
   Dengan begitu dua supplier/customer dengan nomor invoice sama tidak lagi berebut satu baris (BE-TRX-07 #2).
2. `purchase_invoice`: UNIQUE nomor invoice menjadi `(company_id, supplier_id, invoice_display_number)`.
   Nomor invoice dari supplier hanya unik per supplier (BE-TRX-07 #3).
3. `general_journal`: UNIQUE `(company_id, source_module, source_document_id)` sebagai jaring pengaman
   double-posting jurnal (BE-TRX-05 #1). Kode sudah mencegah double-approve dengan `withDocumentLock()`;
   UNIQUE ini menjaga kalau ada jalur lain yang lolos.

> **PERLU VERIFIKASI PROD.** Catatan v40 menyebut constraint ini "applied" di DEV tapi "NOT yet applied"
> di PROD. Setiap langkah di bawah memeriksa keberadaan objeknya dulu, jadi aman dijalankan di kedua
> lingkungan. Jalankan **Langkah 0** di PROD dan pastikan hasilnya kosong sebelum langkah lain.

## Langkah 0 — audit duplikat (read-only, harus kosong)

```sql
-- Baseline ganda per (company, pihak, nomor invoice). Harus 0 baris.
SELECT company_id, supplier_id, customer_id, invoice_number, COUNT(*) AS n
FROM finance_payment
WHERE payment_date IS NULL AND deleted_at IS NULL AND invoice_number IS NOT NULL
GROUP BY company_id, supplier_id, customer_id, invoice_number
HAVING COUNT(*) > 1;

-- Nomor invoice pembelian ganda per supplier. Harus 0 baris.
SELECT company_id, supplier_id, invoice_display_number, COUNT(*) AS n
FROM purchase_invoice
WHERE deleted_at IS NULL
GROUP BY company_id, supplier_id, invoice_display_number
HAVING COUNT(*) > 1;

-- Jurnal aktif ganda per dokumen sumber. Harus 0 baris sebelum langkah 3.
SELECT company_id, source_module, source_document_id, COUNT(*) AS n
FROM general_journal
WHERE deleted_at IS NULL AND source_document_id IS NOT NULL
GROUP BY company_id, source_module, source_document_id
HAVING COUNT(*) > 1;
```

Kalau langkah 3 menemukan baris, **berhenti**. Periksa dulu jurnal itu; jangan paksa UNIQUE.

## Langkah 1 — finance_payment: lepas uq_fp_invoice_active, tambah baseline_key

```sql
-- 1a. Hapus constraint lama (idempotent)
SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'finance_payment' AND INDEX_NAME = 'uq_fp_invoice_active');
SET @sql := IF(@idx > 0, 'ALTER TABLE finance_payment DROP INDEX uq_fp_invoice_active',
  'SELECT ''uq_fp_invoice_active not present, skipping'' AS note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1b. Kolom generated: hanya baris baseline aktif yang punya kunci (pembayaran = NULL, tidak bentrok)
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'finance_payment' AND COLUMN_NAME = 'baseline_key');
SET @sql := IF(@col = 0,
  'ALTER TABLE finance_payment ADD COLUMN baseline_key VARCHAR(255)
     GENERATED ALWAYS AS (CASE WHEN payment_date IS NULL AND deleted_at IS NULL AND invoice_number IS NOT NULL
       THEN CONCAT_WS(''|'', COALESCE(supplier_id, ''''), COALESCE(customer_id, ''''), invoice_number) END) VIRTUAL',
  'SELECT ''baseline_key already exists, skipping'' AS note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1c. UNIQUE untuk baseline
SET @idx2 := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'finance_payment' AND INDEX_NAME = 'uq_fp_baseline_active');
SET @sql := IF(@idx2 = 0,
  'ALTER TABLE finance_payment ADD UNIQUE KEY uq_fp_baseline_active (company_id, baseline_key)',
  'SELECT ''uq_fp_baseline_active already exists, skipping'' AS note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
```

## Langkah 2 — purchase_invoice: nomor unik per supplier

Kolom `deleted_flag` berasal dari v40. Kalau belum ada di PROD, langkah 2a menambahkannya dengan definisi yang sama.

```sql
-- 2a. deleted_flag (idempotent; definisi sama dengan v40)
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_invoice' AND COLUMN_NAME = 'deleted_flag');
SET @sql := IF(@col = 0,
  'ALTER TABLE purchase_invoice ADD COLUMN deleted_flag TINYINT(1) GENERATED ALWAYS AS (IF(deleted_at IS NULL, 0, NULL)) VIRTUAL AFTER deleted_at',
  'SELECT ''purchase_invoice.deleted_flag already exists, skipping'' AS note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2b. Ganti UNIQUE lama (company, invoice_display_number) menjadi (company, supplier, invoice_display_number)
SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_invoice' AND INDEX_NAME = 'uq_pinv_display_active');
SET @sql := IF(@idx > 0, 'ALTER TABLE purchase_invoice DROP INDEX uq_pinv_display_active',
  'SELECT ''uq_pinv_display_active not present, skipping'' AS note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx2 := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_invoice' AND INDEX_NAME = 'uq_pinv_display_active');
SET @sql := IF(@idx2 = 0,
  'ALTER TABLE purchase_invoice ADD UNIQUE KEY uq_pinv_display_active (company_id, supplier_id, invoice_display_number, deleted_flag)',
  'SELECT ''uq_pinv_display_active already exists, skipping'' AS note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
```

## Langkah 3 — general_journal: jaring pengaman satu jurnal per dokumen sumber

```sql
-- 3a. deleted_flag (idempotent; definisi sama dengan v40)
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'general_journal' AND COLUMN_NAME = 'deleted_flag');
SET @sql := IF(@col = 0,
  'ALTER TABLE general_journal ADD COLUMN deleted_flag TINYINT(1) GENERATED ALWAYS AS (IF(deleted_at IS NULL, 0, NULL)) VIRTUAL AFTER deleted_at',
  'SELECT ''general_journal.deleted_flag already exists, skipping'' AS note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3b. UNIQUE
SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'general_journal' AND INDEX_NAME = 'uq_gj_source_active');
SET @sql := IF(@idx = 0,
  'ALTER TABLE general_journal ADD UNIQUE KEY uq_gj_source_active (company_id, source_module, source_document_id, deleted_flag)',
  'SELECT ''uq_gj_source_active already exists, skipping'' AS note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
```

## Verifikasi setelah migrasi

```sql
SHOW INDEX FROM finance_payment WHERE Key_name IN ('uq_fp_invoice_active', 'uq_fp_baseline_active');  -- hanya uq_fp_baseline_active
SHOW INDEX FROM purchase_invoice WHERE Key_name = 'uq_pinv_display_active';                          -- kolom: company_id, supplier_id, invoice_display_number, deleted_flag
SHOW INDEX FROM general_journal WHERE Key_name = 'uq_gj_source_active';
```

## Catatan kode yang bergantung pada migrasi ini

- `helpers/finance_payment.php`: baseline dan saldo dicocokkan per `(pihak, invoice_number)`. Fallback 1062 di `seedFinancePaymentBaseline()` hanya memperbarui baris milik pihak itu.
- `finance/finance-payment/index.php`: pembayaran supplier mencocokkan nomor invoice **dan** supplier.
- `purchase/purchase-invoice/index.php`: cek duplikat saat create memakai `(company, supplier, nomor)`.
- Query laporan dan dashboard yang join `invoice_number` tetap berjalan. Untuk join by id (saran BE-TRX-07 penuh), lihat catatan di CODE_REVIEW.

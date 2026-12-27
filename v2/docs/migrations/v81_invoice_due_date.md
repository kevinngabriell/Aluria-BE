# Aluria Schema Addendum — v81: jatuh tempo invoice disimpan (BE-RPT-09)

## Kenapa

Aging AR/AP dulu dihitung dari `customer_top_days` / `payment_term.days` **master saat ini**, bukan dari
jatuh tempo yang berlaku ketika invoice dibuat. Akibatnya, mengubah TOP pelanggan hari ini menggeser
aging semua invoice lama. Migrasi ini menyimpan `due_date` di invoice.

- `sales_invoice.due_date` dan `purchase_invoice.due_date` (DATE, NULL).
- Diisi saat invoice dibuat, dan dihitung ulang saat `invoice_date` atau pihak invoice diubah
  (`helpers/invoice_due_date.php`: `refreshSalesInvoiceDueDate`, `refreshPurchaseInvoiceDueDate`).
- Setelah itu tidak ikut berubah walau TOP master diubah. Itu yang diminta.
- Baris lama di-backfill sekali dengan TOP master saat migrasi dijalankan. Hasil aging baris lama tidak
  berubah pada saat migrasi, tetapi sejak itu sudah tidak lagi terpengaruh perubahan TOP.
- Query aging memakai `COALESCE(due_date, <hitung dari TOP master>)`. Fallback ini hanya untuk baris yang
  backfill-nya gagal (misalnya pelanggan yang sudah dihapus). Tidak ada baris lain yang memakainya.

## Urutan deploy

**Schema dulu, baru kode.** Kode baru membaca dan menulis `due_date`. Kalau kode dideploy sebelum kolom ini
ada, query aging dan insert/update invoice akan error. Migrasi ini tidak mengubah perilaku kode lama.

## Migrasi

```sql
-- ============================================================================
-- v81 — due_date di sales_invoice dan purchase_invoice
-- Ganti @app_schema: aluria_dev untuk dev, prod sesuai .env.
-- Idempoten: setiap langkah mengecek information_schema dulu.
-- ============================================================================
SET @app_schema := 'aluria_dev';

-- 1. Kolom sales_invoice.due_date
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @app_schema AND TABLE_NAME = 'sales_invoice' AND COLUMN_NAME = 'due_date');
SET @sql := IF(@col > 0, 'SELECT ''sales_invoice.due_date already exists, skipping'' AS note',
    CONCAT('ALTER TABLE `', @app_schema, '`.sales_invoice ADD COLUMN due_date DATE NULL AFTER invoice_date'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. Kolom purchase_invoice.due_date
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @app_schema AND TABLE_NAME = 'purchase_invoice' AND COLUMN_NAME = 'due_date');
SET @sql := IF(@col > 0, 'SELECT ''purchase_invoice.due_date already exists, skipping'' AS note',
    CONCAT('ALTER TABLE `', @app_schema, '`.purchase_invoice ADD COLUMN due_date DATE NULL AFTER invoice_date'));
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. Backfill sales_invoice (hanya baris yang belum punya due_date)
SET @sql := CONCAT('UPDATE `', @app_schema, '`.sales_invoice si
    JOIN `', @app_schema, '`.customer c ON c.id = si.customer_id
    SET si.due_date = DATE_ADD(si.invoice_date, INTERVAL COALESCE(c.customer_top_days, 0) DAY)
    WHERE si.due_date IS NULL AND si.invoice_date IS NOT NULL');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4. Backfill purchase_invoice
SET @sql := CONCAT('UPDATE `', @app_schema, '`.purchase_invoice pi
    JOIN `', @app_schema, '`.supplier s ON s.id = pi.supplier_id
    LEFT JOIN `', @app_schema, '`.payment_term pt ON pt.id = s.supplier_term_id
    SET pi.due_date = DATE_ADD(pi.invoice_date, INTERVAL COALESCE(pt.days, 0) DAY)
    WHERE pi.due_date IS NULL AND pi.invoice_date IS NOT NULL');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ----------------------------------------------------------------------------
-- VERIFIKASI
-- ----------------------------------------------------------------------------
-- Harus 0: invoice aktif yang masih tanpa jatuh tempo (kecuali yang invoice_date-nya NULL).
SET @sql := CONCAT('SELECT ''sales'' AS doc, COUNT(*) AS missing_due FROM `', @app_schema, '`.sales_invoice
    WHERE deleted_at IS NULL AND due_date IS NULL AND invoice_date IS NOT NULL
    UNION ALL
    SELECT ''purchase'', COUNT(*) FROM `', @app_schema, '`.purchase_invoice
    WHERE deleted_at IS NULL AND due_date IS NULL AND invoice_date IS NOT NULL');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
```

## Checklist

- [ ] Backup sebelum backfill. Langkah 3 dan 4 mengubah banyak baris sekaligus.
- [ ] Verifikasi menunjukkan `missing_due = 0` untuk kedua dokumen.
- [ ] Uji di staging: ubah TOP sebuah customer, lalu pastikan aging invoice lama tidak berubah.
- [ ] Uji di staging: edit `invoice_date` invoice draft, lalu pastikan `due_date` ikut dihitung ulang.

## Status

- **DEV:** belum dijalankan. Dibuat dengan kode di branch ini.
- **PROD:** belum dijalankan. Butuh persetujuan review seperti perubahan skema lain di proyek ini.

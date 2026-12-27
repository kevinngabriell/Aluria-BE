# Aluria Schema Addendum — v70: `document_sequence` memakai `scope_key` (BE-TRX-10)

Mengubah tabel counter dari v41. Desain v41 memakai `(year, month)` sebagai cakupan counter, tetapi format
nomor yang ada tidak selalu punya bulan dan tahun. Contoh: nomor PO bisa tanpa `{month}`. Kalau counter
direset per bulan untuk format seperti itu, nomor baru bentrok dengan nomor lama.
Karena itu cakupan counter diganti dengan `scope_key`, yaitu template nomor yang sudah diisi token
perusahaan dan periode, dengan `{seq}` dibiarkan. Reset mengikuti format, persis seperti perilaku
`COUNT(*) LIKE` sebelumnya.

Tabel v41 belum dipakai kode, dan belum ada di prod (v41 "NOT yet applied" di prod). Jadi perubahan ini
aman dilakukan sebelum v41 masuk prod. Di dev, v41 sudah diterapkan; v70 tetap dijalankan di sana.

Jalankan di database **app** (`aluria_{env}`). Urutan: v41 (kalau belum), lalu v70, lalu deploy kode.

```sql
-- 1. Pastikan tabel kosong sebelum diubah (kode belum pernah menulis ke sini).
SELECT COUNT(*) AS rows_before FROM document_sequence;   -- harus 0; kalau tidak, berhenti dan periksa

-- 2. Ganti cakupan year/month dengan scope_key (idempotent lewat information_schema)
SET @has_scope := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'document_sequence' AND COLUMN_NAME = 'scope_key');
SET @sql := IF(@has_scope = 0,
  'ALTER TABLE document_sequence
     DROP INDEX uq_sequence,
     DROP COLUMN year,
     DROP COLUMN month,
     ADD COLUMN scope_key VARCHAR(255) NOT NULL AFTER type_id,
     MODIFY COLUMN type_id VARCHAR(64) NOT NULL DEFAULT ''none'',
     ADD UNIQUE KEY uq_sequence (company_id, document_type, type_id, scope_key)',
  'SELECT ''document_sequence already uses scope_key'' AS note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
```

## Verifikasi

1. `SHOW INDEX FROM document_sequence;` memuat `uq_sequence` dengan kolom `(company_id, document_type, type_id, scope_key)`.
2. `DESCRIBE document_sequence;` tidak lagi memuat `year` dan `month`, dan `scope_key` ada.
3. Di staging: `GET /purchase-order/generate-number?type_id=…` mengembalikan nomor berikutnya tanpa menaikkan counter (panggil dua kali, hasilnya sama).
4. Buat satu PO dan satu sales order. Nomornya berurutan dari nomor terakhir yang sudah ada. Baris `document_sequence` bertambah satu per dokumen.
5. Dua create bersamaan untuk jenis dan periode yang sama tidak menghasilkan nomor kembar (hanya bisa lewat dua permintaan paralel, uji dengan dua terminal).

## Cek data sebelum deploy (prod)

Nomor yang sudah ada di prod harus tetap dilewati counter. Cek bentrok dan lompatan dengan:

```sql
-- Nomor PO terbesar per template periode (contoh untuk satu perusahaan)
SELECT po_display_number FROM purchase_order
WHERE company_id = '<company_id>' AND deleted_at IS NULL
ORDER BY created_at DESC LIMIT 5;
```

Setelah deploy, nomor berikutnya dicari mulai dari jumlah baris lama yang cocok (termasuk yang sudah dihapus),
lalu nomor yang sudah dipakai dokumen aktif dilewati. Jadi tidak ada nomor kembar. Nomor yang dihapus
tidak dipakai ulang, dan itu disengaja untuk audit faktur.

## Catatan

- Nomor di-generate di server saat create. Field `po_display_number` / `so_display_number` / dan sejenisnya dari client diabaikan saat create. Update nomor masih boleh, tetapi bentrok dibalas 409.
- Membatalkan create yang gagal tidak meninggalkan nomor bolong, karena counter ikut di-rollback.
- Lihat juga v41 (tabel) dan v71 (akun diskon).

# Aluria Schema Addendum — v82: kolom angka master sebagai DECIMAL / BIGINT

**Tujuan.** Menutup BE-MST-06: nilai uang, faktor konversi, dan ukuran file di modul master tidak lagi
disimpan sebagai float. Kode baru (`helpers/master_input.php`) menerima angka sebagai string desimal
yang divalidasi dan menulisnya ke kolom ini.

Migrasi ini **sebaiknya dijalankan sebelum deploy kode**. Tanpa migrasi, kode tetap jalan karena MySQL
mengonversi string desimal ke kolom float, tetapi presisi yang dijanjikan tidak tercapai.

Berkas kode yang terkait: `master/sales-target/index.php`, `master/unit-of-measure/index.php`,
`master/document-center/index.php`, `helpers/master_input.php`.

## Perubahan skema (`APP_SCHEMA`)

| Tabel | Kolom | Dari | Ke | Catatan |
|---|---|---|---|---|
| `sales_target` | `target_value` | float | `DECIMAL(18,2)` | Nilai uang. |
| `unit_of_measure` | `conversion_factor` | float | `DECIMAL(18,6)` | Faktor > 0 (dijaga di kode). |
| `document_center` | `document_file_size` | float | `BIGINT` | Byte, integer. Nilai diisi server dari `file_object`. |

**Nullability: jangan diubah.** Ikuti hasil preflight. Contoh di bawah mengasumsikan `target_value` dan
`document_file_size` NOT NULL, dan `conversion_factor` NULL. Bila preflight menunjukkan sebaliknya,
sesuaikan klausa `NULL`/`NOT NULL` di setiap `MODIFY`.

## Langkah

### 1. Preflight (tidak mengubah apa pun)

```sql
-- Ganti aluria_dev dengan APP_SCHEMA yang berlaku.
SET @schema := 'aluria_dev';

SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = @schema
  AND ((TABLE_NAME = 'sales_target' AND COLUMN_NAME = 'target_value')
    OR (TABLE_NAME = 'unit_of_measure' AND COLUMN_NAME = 'conversion_factor')
    OR (TABLE_NAME = 'document_center' AND COLUMN_NAME = 'document_file_size'));

-- Harus 0 semua. Nilai di luar rentang akan terpotong atau gagal di mode ketat.
SELECT COUNT(*) AS bad_target   FROM `aluria_dev`.sales_target      WHERE target_value < 0 OR ABS(target_value) >= 1e16;
SELECT COUNT(*) AS bad_factor   FROM `aluria_dev`.unit_of_measure   WHERE conversion_factor <= 0 OR ABS(conversion_factor) >= 1e12;
SELECT COUNT(*) AS bad_filesize FROM `aluria_dev`.document_center   WHERE document_file_size < 0 OR document_file_size >= 9e18;
```

### 2. Penerapan (dalam satu sesi, setelah backup)

```sql
USE `aluria_dev`;

ALTER TABLE `sales_target`
  MODIFY COLUMN `target_value` DECIMAL(18,2) NOT NULL;

ALTER TABLE `unit_of_measure`
  MODIFY COLUMN `conversion_factor` DECIMAL(18,6) NULL DEFAULT NULL;

ALTER TABLE `document_center`
  MODIFY COLUMN `document_file_size` BIGINT NOT NULL;
```

### 3. Verifikasi

```sql
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = @schema
  AND ((TABLE_NAME = 'sales_target' AND COLUMN_NAME = 'target_value')
    OR (TABLE_NAME = 'unit_of_measure' AND COLUMN_NAME = 'conversion_factor')
    OR (TABLE_NAME = 'document_center' AND COLUMN_NAME = 'document_file_size'));
```

Setelah verifikasi, catat penerapannya dengan runner (bukan dengan mengedit dokumen ini):

```
php v2/scripts/migration_status.php --record=v82_master_numeric_columns.md --by=<nama> --execute
```

## Efek pada API

Kolom DECIMAL dikembalikan sebagai string di JSON (`"target_value": "5000000000.00"`), sama dengan
`credit_limit` yang sudah ada. Frontend yang membaca `target_value` memakai `Number(...)`, jadi aman.
Frontend yang menampilkan `conversion_factor` sebagai input `number` perlu dicek saat QA.

## Rollback

Kembalikan tipe semula (float/double, sesuai hasil preflight) dengan `MODIFY COLUMN`. Nilai desimal yang
sudah tersimpan tetap ada setelah rollback, tetapi presisinya sudah dibulatkan ke skala kolom baru.

# Aluria Schema Addendum — v72: periode akuntansi dan diff audit

**Tujuan.** Menutup sebagian BE-TRX-21 (periode akuntansi tertutup tidak bisa diposting lagi) dan
BE-TRX-20 (audit log mencatat nilai before/after untuk field bernilai).

Migrasi ini harus dijalankan **sebelum deploy kode**. Tanpa tabel `accounting_period`, endpoint
`/accounting-period` dan posting jurnal gagal. Kolom `audit_log.changes` hanya dipakai saat ada
diff, jadi pemanggil lama tetap jalan, tetapi update PO/PI/PR/lot akan gagal sampai kolom ini ada.

Berkas kode yang terkait: `helpers/accounting_period.php`, `helpers/audit_log.php`,
`finance/accounting-period/index.php`, dan `helpers/general_journal.php` (guard posting).

## Perubahan skema (`APP_SCHEMA`)

1. Kolom `audit_log.changes` (JSON, nullable). Berisi `{field: {from, to}}`.
2. Tabel baru `accounting_period`: satu baris per (company, periode `YYYY-MM`). Periode tanpa baris
   dianggap `open`.

```sql
-- Ganti aluria_dev / aluria dengan skema APP_SCHEMA yang berlaku.
SET @schema := 'aluria_dev';

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = @schema AND TABLE_NAME = 'audit_log' AND COLUMN_NAME = 'changes');
SET @sql := IF(@col > 0, 'SELECT ''audit_log.changes exists'' AS note',
  'ALTER TABLE `aluria_dev`.`audit_log` ADD COLUMN `changes` JSON NULL AFTER `notes`');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

CREATE TABLE IF NOT EXISTS `aluria_dev`.`accounting_period` (
  `id`          VARCHAR(36)  NOT NULL,
  `company_id`  VARCHAR(36)  NOT NULL,
  `period`      CHAR(7)      NOT NULL COMMENT 'YYYY-MM',
  `status`      ENUM('open','closed') NOT NULL DEFAULT 'open',
  `closed_by`   VARCHAR(36)  NULL,
  `closed_at`   DATETIME     NULL,
  `created_by`  VARCHAR(36)  NULL,
  `created_at`  DATETIME     NULL,
  `updated_by`  VARCHAR(36)  NULL,
  `updated_at`  DATETIME     NULL,
  `deleted_at`  DATETIME     NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_accounting_period` (`company_id`, `period`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

Catatan: `CREATE TABLE IF NOT EXISTS` dipakai di sini karena tabel ini baru. Migrasi lain di repo
memakai guard `information_schema`; ikuti konvensi itu bila skrip ini dijalankan lewat tooling.

## Permission baru

| Key | Modul | Dipakai oleh |
|---|---|---|
| `accounting_period.manage` | Finance | `POST /accounting-period` (tutup/buka periode) |

`GET /accounting-period` memakai `general_journal.view`, jadi tidak ada key baru untuk membaca.
Key baru diberikan ke **Business Owner** saja, mengikuti v67. Pemberian ke role lain belum diputuskan.

```sql
USE `movira_core_dev`;
SET @app_id  := 'appe16592dc7b88eab9';
SET @bo_role := (SELECT app_role_id FROM app_role WHERE app_id = @app_id AND role_name = 'Business Owner' LIMIT 1);

INSERT INTO app_permission (permission_id, app_id, permission_key, module, label, description)
SELECT UUID(), @app_id, 'accounting_period.manage', 'Finance', 'Close / reopen accounting period', ''
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM app_permission p WHERE p.app_id = @app_id AND p.permission_key = 'accounting_period.manage');

INSERT INTO app_role_permission (app_role_id, permission_id)
SELECT @bo_role, p.permission_id FROM app_permission p
WHERE p.app_id = @app_id AND p.permission_key = 'accounting_period.manage'
  AND NOT EXISTS (SELECT 1 FROM app_role_permission rp WHERE rp.app_role_id = @bo_role AND rp.permission_id = p.permission_id);
```

## Tambahan: void faktur dan usulan jurnal manual (BE-TRX-21)

Berkas kode: `helpers/invoice_void.php`, `helpers/manual_journal_rules.php`,
`purchase/purchase-invoice/index.php` (`void`), `sales/sales-invoice/index.php` (`void`),
`finance/general-journal/index.php` (usulan manual).

**Kolom void** pada `purchase_invoice` dan `sales_invoice` (jalankan sekali per tabel; cek dulu dengan
`SHOW COLUMNS`):

```sql
SET @schema := 'aluria_dev';
ALTER TABLE `aluria_dev`.`purchase_invoice`
  ADD COLUMN `voided_at` DATETIME NULL, ADD COLUMN `voided_by` VARCHAR(255) NULL, ADD COLUMN `void_reason` VARCHAR(500) NULL;
ALTER TABLE `aluria_dev`.`sales_invoice`
  ADD COLUMN `voided_at` DATETIME NULL, ADD COLUMN `voided_by` VARCHAR(255) NULL, ADD COLUMN `void_reason` VARCHAR(500) NULL;
```

**Status `Voided`** (kode `VOIDED`, lihat `DOCUMENT_STATUS_CODES`). Tabel status tidak ada di repo, jadi
cek kolom wajibnya dengan `SHOW CREATE TABLE aluria_dev.purchase_status` dan sesuaikan daftar kolom di bawah:

```sql
INSERT INTO `aluria_dev`.`purchase_status` (id, status_name, status_code)
SELECT UUID(), 'Voided', 'VOIDED' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `aluria_dev`.`purchase_status` WHERE status_code = 'VOIDED');

INSERT INTO `aluria_dev`.`sales_status` (id, status_name, status_code)
SELECT UUID(), 'Voided', 'VOIDED' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `aluria_dev`.`sales_status` WHERE status_code = 'VOIDED');
```

**Usulan jurnal manual** (maker-checker). Usulan disimpan di tabel terpisah dan baru masuk
`general_journal` setelah di-approve, jadi laporan tidak melihat draft:

```sql
CREATE TABLE IF NOT EXISTS `aluria_dev`.`general_journal_request` (
  `id`                 VARCHAR(36)  NOT NULL,
  `company_id`         VARCHAR(36)  NOT NULL,
  `transaction_date`   DATE         NOT NULL,
  `memo`               VARCHAR(500) NOT NULL,
  `lines`              JSON         NOT NULL,
  `status`             ENUM('submitted','posted','rejected') NOT NULL DEFAULT 'submitted',
  `general_journal_id` VARCHAR(36)  NULL,
  `reject_reason`      VARCHAR(500) NULL,
  `created_by`         VARCHAR(255) NULL,
  `created_at`         DATETIME     NULL,
  `approved_by`        VARCHAR(255) NULL,
  `approved_at`        DATETIME     NULL,
  `updated_by`         VARCHAR(255) NULL,
  `updated_at`         DATETIME     NULL,
  `deleted_at`         DATETIME     NULL,
  PRIMARY KEY (`id`),
  KEY `idx_gjr_company_status` (`company_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

**Permission baru** (Finance), diberikan ke Business Owner dengan pola yang sama seperti
`accounting_period.manage` di atas:

| Key | Dipakai oleh |
|---|---|
| `general_journal.request` | `POST /general-journal/manual` (buat usulan) |
| `general_journal.approve_manual` | `PATCH /general-journal/requests/{id}/approve` dan `/reject` |

Pemisahan maker-checker dijaga di kode (pembuat tidak bisa approve usulannya sendiri). Permission
`general_journal.approve_manual` sebaiknya **tidak** diberikan ke role yang sama dengan
`general_journal.request`; itu keputusan pemberian role, belum diatur di migrasi ini.

```sql
USE `movira_core_dev`;
SET @app_id  := 'appe16592dc7b88eab9';
SET @bo_role := (SELECT app_role_id FROM app_role WHERE app_id = @app_id AND role_name = 'Business Owner' LIMIT 1);

INSERT INTO app_permission (permission_id, app_id, permission_key, module, label, description)
SELECT UUID(), @app_id, k.key_name, 'Finance', k.label, ''
FROM (SELECT 'general_journal.request' AS key_name, 'Request manual journal entry' AS label
      UNION ALL SELECT 'general_journal.approve_manual', 'Approve / reject manual journal entry') k
WHERE NOT EXISTS (SELECT 1 FROM app_permission p WHERE p.app_id = @app_id AND p.permission_key = k.key_name);

INSERT INTO app_role_permission (app_role_id, permission_id)
SELECT @bo_role, p.permission_id FROM app_permission p
WHERE p.app_id = @app_id AND p.permission_key IN ('general_journal.request', 'general_journal.approve_manual')
  AND NOT EXISTS (SELECT 1 FROM app_role_permission rp WHERE rp.app_role_id = @bo_role AND rp.permission_id = p.permission_id);
```

Void memakai permission `purchase_invoice.approve` dan `sales_invoice.approve` yang sudah ada.
Tidak ada key void baru.

## Verifikasi

```sql
SHOW COLUMNS FROM aluria_dev.audit_log LIKE 'changes';
SHOW CREATE TABLE aluria_dev.accounting_period\G
```

Uji posting: tutup satu periode lewat `POST /accounting-period` (`{"period":"2026-11","status":"closed"}`),
lalu approve dokumen bertanggal November. Balasannya harus 409 dengan pesan periode tertutup.

## Status

Belum dijalankan di DEV maupun PROD. Belum ada tes integrasi terhadap MySQL.

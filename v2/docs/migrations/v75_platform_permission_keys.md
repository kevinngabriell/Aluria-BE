# Aluria Schema Addendum — v75: platform-only permission keys + PPN percentage column

**Purpose.** Fixes BE-MST-01 and BE-NTF-01 (code review 2026-12-22).

- Master data yang tidak punya `company_id` (currency, region, origin, ppn-type, purchase-status, purchase-type, sales-status, ship-via, shipment-period, payment-method, payment-term, finance-category, salary-category, unit-of-measure) dipakai bersama semua tenant. Sebelumnya write-nya dijaga `master.<x>.manage`, dan role "Business Owner" (dibagi oleh semua owner yang daftar mandiri) memegang key itu. Sekarang write dijaga `platform.master.manage`.
- Digest via HTTP (`notification/digest.php?debug=1`) sebelumnya dijaga `system.digest.run`, yang juga dimiliki semua owner. Sekarang dijaga `platform.digest.run`.
- Key `platform.*` **tidak boleh** diberikan ke role tenant. Seed v47 sudah dikoreksi (`AND p.permission_key NOT LIKE 'platform.%'`).
- `ppn_type.ppn_percentage` dikonversi ke `DECIMAL(5,2)` (tarif 0–100 dijaga di kode juga).

Idempotent. Jalankan DEV dulu, lalu PROD. Ganti `<APP_ID>` dan `<APP_SCHEMA>` / `<CORE_SCHEMA>` sesuai environment.

## 1. Catalog key platform (CORE_SCHEMA)

```sql
SET @app_id := '<APP_ID>';

INSERT INTO app_permission (permission_id, app_id, permission_key, module, label, description)
SELECT UUID(), @app_id, n.permission_key, 'Platform', n.label, 'Platform operator only. Never grant to tenant roles.'
FROM (
  SELECT 'platform.master.manage' AS permission_key, 'Manage Global Master Data (platform)' AS label
  UNION ALL
  SELECT 'platform.digest.run', 'Run Digest via HTTP (platform)'
) n
WHERE NOT EXISTS (
  SELECT 1 FROM app_permission p WHERE p.app_id = @app_id AND p.permission_key = n.permission_key
);
```

Tidak ada `INSERT` ke `app_role_permission`. Key ini sengaja tidak diberikan ke role mana pun.

## 2. Verifikasi: tidak ada role yang memegang key platform

```sql
SELECT r.role_name, p.permission_key
FROM app_role_permission rp
JOIN app_permission p ON p.permission_id = rp.permission_id
JOIN app_role r ON r.app_role_id = rp.app_role_id
WHERE p.app_id = @app_id AND p.permission_key LIKE 'platform.%';
-- Harus kosong. Jika ada hasil, cabut grant tersebut secara manual setelah dikonfirmasi.
```

## 3. Operator platform (manual, sekali)

Operator platform yang perlu mengelola master global harus memakai role terpisah (contoh: `Platform Admin`) dengan grant `platform.master.manage` dan `platform.digest.run`. **Jangan** memberikan key ini ke "Business Owner". Pembuatan role ini tidak di-seed otomatis karena keputusan siapa operator platform ada di luar kode.

## 4. Tarif PPN: kolom DECIMAL

Cek data dulu. Nilai di luar 0–100 harus dibereskan sebelum ALTER:

```sql
SELECT id, ppn_name, ppn_percentage FROM <APP_SCHEMA>.ppn_type
WHERE ppn_percentage < 0 OR ppn_percentage > 100;
-- Harus kosong.

DESCRIBE <APP_SCHEMA>.ppn_type;
-- Jika ppn_percentage sudah DECIMAL(5,2), langkah ini tidak perlu.
```

```sql
ALTER TABLE <APP_SCHEMA>.ppn_type MODIFY ppn_percentage DECIMAL(5,2) NULL;
```

## Dampak yang perlu diketahui

- Owner tenant kini hanya bisa **membaca** master global di atas. Endpoint `/v2/lookup/*` tetap bisa dipakai untuk dropdown transaksi.
- Key `master.<x>.manage` untuk 14 master itu masih ada di catalog dan di role tenant, tetapi tidak lagi dicek oleh endpoint tersebut. Frontend masih menampilkan tombol edit berdasarkan key itu; tombol akan mendapat 403. Perlu tindak lanjut di FE.
- Penomoran dokumen (`purchase-type.number_format`, `sequence_digits`) sekarang hanya bisa diubah platform. Tenant yang butuh format sendiri memerlukan desain "global default + override per company" (belum dikerjakan).

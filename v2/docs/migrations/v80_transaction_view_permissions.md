# Aluria Schema Addendum — v80: `<module>.view` untuk modul transaksi

**Tujuan.** Menutup BE-SRC-01 di `CODE_REVIEW_2026-12-22.md`. Sebelumnya tidak ada key view untuk dokumen transaksi, jadi global search memakai key create/update/approve sebagai pengganti. Sekarang setiap modul punya key `<module>.view` sendiri.

Key baru:

| permission_key | Dipakai oleh |
|---|---|
| `sales_order.view` | search grup Sales Orders |
| `sales_invoice.view` | search grup Sales Invoices |
| `sales_delivery.view` | search grup Sales Deliveries |
| `sales_sppb.view` | search grup Sales SPPBs |
| `purchase_order.view` | search grup Purchase Orders |
| `purchase_receive.view` | search grup Purchase Receives |
| `purchase_invoice.view` | search grup Purchase Invoices |
| `finance_transaction.view` | search grup Finance Transactions |
| `finance_payment.view` | search grup Finance Payments |

Customer, supplier, dan product tetap memakai `master.<entitas>.view` dari v69.

**Yang belum berubah.** Endpoint GET list dan detail modul transaksi belum di-gate dengan key view ini. Menggate-nya akan mengunci semua role yang belum punya grant. Itu keputusan terpisah.

**Aturan grant.** Supaya tidak ada pengguna yang kehilangan akses search, setiap key `<module>.view` diberikan ke:

- **Business Owner**, dan
- **setiap role yang sudah memegang salah satu** `<module>.create`, `<module>.update`, `<module>.delete`, atau `<module>.approve` untuk modul itu. Untuk modul finance, role yang punya `keuangan.approve_owner` atau `keuangan.approve_treasury` juga ikut.

Migrasi ini idempotent (anti-join pada `app_id` + `permission_key`) dan hanya menambah baris.

**Deploy migrasi ini sebelum kode.** Tanpa migrasi, grup transaksi di search hilang untuk semua role kecuali yang sudah punya key view.

Semua baris ada di `CORE_SCHEMA`.

## 1. Katalog key

```sql
SET @app_id := '<APP_ID>';

CREATE TEMPORARY TABLE tmp_tx_view (permission_key VARCHAR(100), module VARCHAR(60), label VARCHAR(150));
INSERT INTO tmp_tx_view VALUES
 ('sales_order.view','Sales','View Sales Order'),
 ('sales_invoice.view','Sales','View Sales Invoice'),
 ('sales_delivery.view','Sales','View Sales Delivery'),
 ('sales_sppb.view','Sales','View Sales SPPB'),
 ('purchase_order.view','Purchase','View Purchase Order'),
 ('purchase_receive.view','Purchase','View Purchase Receive'),
 ('purchase_invoice.view','Purchase','View Purchase Invoice'),
 ('finance_transaction.view','Finance','View Finance Transaction'),
 ('finance_payment.view','Finance','View Finance Payment');

INSERT INTO app_permission (permission_id, app_id, permission_key, module, label, description)
SELECT UUID(), @app_id, n.permission_key, n.module, n.label, ''
FROM tmp_tx_view n
WHERE NOT EXISTS (
  SELECT 1 FROM app_permission p WHERE p.app_id = @app_id AND p.permission_key = n.permission_key
);
```

## 2. Grant

```sql
-- Business Owner, plus every role that already holds a write/approve key of the same module
-- (or, for finance, a keuangan approval key).
INSERT INTO app_role_permission (app_role_id, permission_id)
SELECT DISTINCT r.app_role_id, p.permission_id
FROM app_role r
JOIN tmp_tx_view n ON 1 = 1
JOIN app_permission p ON p.app_id = @app_id AND p.permission_key = n.permission_key
WHERE r.app_id = @app_id
  AND (
    r.role_name = 'Business Owner'
    OR EXISTS (
      SELECT 1 FROM app_role_permission rp
      JOIN app_permission q ON q.permission_id = rp.permission_id
      WHERE rp.app_role_id = r.app_role_id
        AND (
          (q.permission_key LIKE CONCAT(SUBSTRING_INDEX(n.permission_key, '.', 1), '.%')
            AND q.permission_key NOT LIKE '%.view'
            AND SUBSTRING_INDEX(q.permission_key, '.', -1) IN ('create','update','delete','approve'))
          OR (n.module = 'Finance' AND q.permission_key IN ('keuangan.approve_owner','keuangan.approve_treasury'))
        )
    )
  )
  AND NOT EXISTS (
    SELECT 1 FROM app_role_permission x WHERE x.app_role_id = r.app_role_id AND x.permission_id = p.permission_id
  );

DROP TEMPORARY TABLE tmp_tx_view;
```

**Verifikasi:**

```sql
SELECT p.permission_key, COUNT(rp.app_role_id) AS roles
FROM app_permission p
LEFT JOIN app_role_permission rp ON rp.permission_id = p.permission_id
WHERE p.app_id = @app_id AND p.permission_key LIKE '%.view'
  AND p.permission_key IN ('sales_order.view','sales_invoice.view','sales_delivery.view','sales_sppb.view',
    'purchase_order.view','purchase_receive.view','purchase_invoice.view','finance_transaction.view','finance_payment.view')
GROUP BY p.permission_key;
```

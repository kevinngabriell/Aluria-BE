-- =====================================================================================
-- R2-BE-27: izin `revise` terpisah dari `approve`.
--
-- Endpoint revisi (PUT .../revision dan PATCH .../revise) sekarang memeriksa key `<modul>.revise`,
-- bukan `<modul>.approve`. Approve dan reject tetap memakai `<modul>.approve`.
-- Modul: purchase_order, purchase_receive, purchase_invoice, sales.so (sales order),
--        sales_invoice, sales_delivery, sales_profit, sales_sppb.
--
-- Aturan grant:
--   - Role yang sudah memegang `<modul>.approve` juga mendapat `<modul>.revise`, supaya perilaku
--     yang sudah ada tidak berubah. Admin dapat mencabut `revise` dari role yang tidak boleh merevisi.
--   - Business Owner mendapat semua key baru.
--   - Pemisahan tugas tetap dijaga di kode: penyetuju tidak boleh pembuat atau perevisi terakhir
--     (helpers/document_state.php, withDocumentLock).
--
-- Aman dijalankan ulang: anti-join pada app_id + permission_key, dan INSERT hanya menambah baris.
-- CATATAN: ganti nilai @app_id dengan APP_ID Aluria dari .env sebelum dijalankan.
-- JANGAN dijalankan sebelum pemilik memberi instruksi migrasi (D11). File ini hanya ditulis.
-- =====================================================================================

SET @app_id := 'APP_ID_ALURIA';

-- 1. Katalog key revise
CREATE TEMPORARY TABLE tmp_revise_key (permission_key VARCHAR(100), approve_key VARCHAR(100), module VARCHAR(60), label VARCHAR(150));
INSERT INTO tmp_revise_key (permission_key, approve_key, module, label) VALUES
 ('purchase_order.revise',    'purchase_order.approve',    'Purchase', 'Revise Purchase Order'),
 ('purchase_receive.revise',  'purchase_receive.approve',  'Purchase', 'Revise Purchase Receive'),
 ('purchase_invoice.revise',  'purchase_invoice.approve',  'Purchase', 'Revise Purchase Invoice'),
 ('sales.so.revise',          'sales.so.approve',          'Sales',    'Revise Sales Order'),
 ('sales_invoice.revise',     'sales_invoice.approve',     'Sales',    'Revise Sales Invoice'),
 ('sales_delivery.revise',    'sales_delivery.approve',    'Sales',    'Revise Sales Delivery'),
 ('sales_profit.revise',      'sales_profit.approve',      'Sales',    'Revise Sales Profit'),
 ('sales_sppb.revise',        'sales_sppb.approve',        'Sales',    'Revise Sales SPPB');

INSERT INTO app_permission (permission_id, app_id, permission_key, module, label, description)
SELECT UUID(), @app_id, n.permission_key, n.module, n.label, ''
FROM tmp_revise_key n
WHERE NOT EXISTS (
  SELECT 1 FROM app_permission p WHERE p.app_id = @app_id AND p.permission_key = n.permission_key
);

-- 2. Grant: role yang memegang approve modul yang sama mendapat revise.
INSERT INTO app_role_permission (app_role_id, permission_id)
SELECT DISTINCT ar.app_role_id, rp_new.permission_id
FROM tmp_revise_key n
JOIN app_permission ap ON ap.app_id = @app_id AND ap.permission_key = n.approve_key
JOIN app_role_permission ar ON ar.permission_id = ap.permission_id
JOIN app_permission rp_new ON rp_new.app_id = @app_id AND rp_new.permission_key = n.permission_key
WHERE NOT EXISTS (
  SELECT 1 FROM app_role_permission x WHERE x.app_role_id = ar.app_role_id AND x.permission_id = rp_new.permission_id
);

-- 3. Grant: Business Owner mendapat semua key revise baru.
INSERT INTO app_role_permission (app_role_id, permission_id)
SELECT DISTINCT r.app_role_id, p.permission_id
FROM app_role r
JOIN tmp_revise_key n ON 1 = 1
JOIN app_permission p ON p.app_id = @app_id AND p.permission_key = n.permission_key
WHERE r.app_id = @app_id AND r.role_name = 'Business Owner'
  AND NOT EXISTS (
    SELECT 1 FROM app_role_permission x WHERE x.app_role_id = r.app_role_id AND x.permission_id = p.permission_id
  );

DROP TEMPORARY TABLE tmp_revise_key;

-- 4. Verifikasi (jalankan manual setelah migrasi; hasil diharapkan: setiap key revise punya >= 1 role,
--    jumlahnya sama dengan role yang memegang approve modul yang bersangkutan)
SELECT p.permission_key, COUNT(rp.app_role_id) AS roles
FROM app_permission p
LEFT JOIN app_role_permission rp ON rp.permission_id = p.permission_id
WHERE p.app_id = @app_id
  AND p.permission_key IN ('purchase_order.revise', 'purchase_receive.revise', 'purchase_invoice.revise',
                           'sales.so.revise', 'sales_invoice.revise', 'sales_delivery.revise',
                           'sales_profit.revise', 'sales_sppb.revise')
GROUP BY p.permission_key;

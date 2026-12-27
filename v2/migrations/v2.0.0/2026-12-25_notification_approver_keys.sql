-- =====================================================================================
-- R2-BE-112: kunci penerima notifikasi approval untuk dokumen penjualan lain dan retur.
--   notification.sales_invoice.approver, notification.sales_delivery.approver,
--   notification.sales_sppb.approver, notification.sales_profit.approver,
--   notification.sales_return.approver, notification.purchase_return.approver
-- Dibaca oleh helpers/notification.php resolveApprovalRecipients() (berdasarkan permission_key, bukan nama role).
--
-- Aturan grant (keputusan teknis, bisa diubah pemilik lewat pengaturan role):
--   - Role yang memegang `<modul>.approve` juga mendapat `notification.<modul>.approver`.
--   - Business Owner mendapat semua kunci baru.
--
-- Aman dijalankan ulang: anti-join pada app_id + permission_key, dan INSERT hanya menambah baris.
-- CATATAN: ganti nilai @app_id dengan APP_ID Aluria dari .env sebelum dijalankan.
-- JANGAN dijalankan sebelum pemilik memberi instruksi migrasi (D11). File ini hanya ditulis.
-- =====================================================================================

SET @app_id := 'APP_ID_ALURIA';

-- 1. Katalog key
CREATE TEMPORARY TABLE tmp_approver_key (permission_key VARCHAR(100), approve_key VARCHAR(100), label VARCHAR(150));
INSERT INTO tmp_approver_key (permission_key, approve_key, label) VALUES
 ('notification.sales_invoice.approver',   'sales_invoice.approve',   'Notify Sales Invoice Approver'),
 ('notification.sales_delivery.approver',  'sales_delivery.approve',  'Notify Sales Delivery Approver'),
 ('notification.sales_sppb.approver',      'sales_sppb.approve',      'Notify Sales SPPB Approver'),
 ('notification.sales_profit.approver',    'sales_profit.approve',    'Notify Sales Profit Approver'),
 ('notification.sales_return.approver',    'sales_return.approve',    'Notify Sales Return Approver'),
 ('notification.purchase_return.approver', 'purchase_return.approve', 'Notify Purchase Return Approver');

INSERT INTO app_permission (permission_id, app_id, permission_key, module, label, description)
SELECT UUID(), @app_id, n.permission_key, 'Notification', n.label, ''
FROM tmp_approver_key n
WHERE NOT EXISTS (
  SELECT 1 FROM app_permission p WHERE p.app_id = @app_id AND p.permission_key = n.permission_key
);

-- 2. Grant: role yang memegang approve modul yang sama.
INSERT INTO app_role_permission (app_role_id, permission_id)
SELECT DISTINCT ar.app_role_id, np.permission_id
FROM tmp_approver_key n
JOIN app_permission ap ON ap.app_id = @app_id AND ap.permission_key = n.approve_key
JOIN app_role_permission ar ON ar.permission_id = ap.permission_id
JOIN app_permission np ON np.app_id = @app_id AND np.permission_key = n.permission_key
WHERE NOT EXISTS (
  SELECT 1 FROM app_role_permission x WHERE x.app_role_id = ar.app_role_id AND x.permission_id = np.permission_id
);

-- 3. Grant: Business Owner mendapat semua kunci baru.
INSERT INTO app_role_permission (app_role_id, permission_id)
SELECT DISTINCT r.app_role_id, p.permission_id
FROM app_role r
JOIN tmp_approver_key n ON 1 = 1
JOIN app_permission p ON p.app_id = @app_id AND p.permission_key = n.permission_key
WHERE r.app_id = @app_id AND r.role_name = 'Business Owner'
  AND NOT EXISTS (
    SELECT 1 FROM app_role_permission x WHERE x.app_role_id = r.app_role_id AND x.permission_id = p.permission_id
  );

DROP TEMPORARY TABLE tmp_approver_key;

-- 4. Verifikasi (jalankan manual setelah migrasi)
SELECT p.permission_key, COUNT(rp.app_role_id) AS roles
FROM app_permission p
LEFT JOIN app_role_permission rp ON rp.permission_id = p.permission_id
WHERE p.app_id = @app_id AND p.permission_key LIKE 'notification.%.approver'
GROUP BY p.permission_key;

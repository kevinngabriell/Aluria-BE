# Aluria Schema Addendum — v67: permission keys for transaction writes and approvals

**Purpose.** Closes BE-TRX-03 (`CODE_REVIEW_2026-12-22.md`). The code now calls `userHasPermission()` for:

- **Approve / reject / revise** on Purchase Order, Purchase Receive, and Purchase Invoice (`<module>.approve`). Sales modules already checked `<module>.approve`.
- **CRUD writes** on 13 transaction modules, through `requireModuleWrite()` (`helpers/permission.php`): POST → `.create`, PUT → `.update`, DELETE → `.delete`. Deny by default.
- **General Journal read** (`general_journal.view`).

The keys below are missing from `app_permission`, so **deploy this migration before the code**. Without it, every role except the ones that already hold the keys gets 403 on writes in these modules. Business Owner gets all new keys here.

All rows live in `CORE_SCHEMA` only. Idempotent (anti-join on `app_id` + `permission_key`). Every new key is granted to **Business Owner** only, following v47. **Decision pending:** which other roles (Admin Sales, Kepala Gudang, Finance, and so on) should hold each key. Until that is set, those roles lose write access in these modules after deploy. Their approve access on Sales modules is unchanged.

## Key list (43 rows)

| Module | Keys |
|---|---|
| Purchase | `purchase_order.approve`, `purchase_receive.approve`, `purchase_invoice.approve`, and `.create` / `.update` / `.delete` for `purchase_order`, `purchase_receive`, `purchase_invoice` |
| Sales | `.create` / `.update` / `.delete` for `sales_order`, `sales_sppb`, `sales_delivery`, `sales_invoice`, `sales_profit` |
| Finance | `.create` / `.update` / `.delete` for `finance_transaction`, `finance_payment`; `general_journal.view` |
| Warehouse | `.create` / `.update` / `.delete` for `warehouse_transaction`, `warehouse_lot`, `reorder_point` |

## DEV (`movira_core_dev`)

```sql
USE `movira_core_dev`;
SET @app_id  := 'appe16592dc7b88eab9';
SET @bo_role := (SELECT app_role_id FROM app_role WHERE app_id = @app_id AND role_name = 'Business Owner' LIMIT 1);

CREATE TEMPORARY TABLE tmp_new_perm (permission_key VARCHAR(100), module VARCHAR(60), label VARCHAR(150));
INSERT INTO tmp_new_perm VALUES
 ('purchase_order.approve','Purchase','Approve Purchase Order'),
 ('purchase_receive.approve','Purchase','Approve Purchase Receive'),
 ('purchase_invoice.approve','Purchase','Approve Purchase Invoice'),
 ('purchase_order.create','Purchase','Create Purchase Order'),
 ('purchase_order.update','Purchase','Update Purchase Order'),
 ('purchase_order.delete','Purchase','Delete Purchase Order'),
 ('purchase_receive.create','Purchase','Create Purchase Receive'),
 ('purchase_receive.update','Purchase','Update Purchase Receive'),
 ('purchase_receive.delete','Purchase','Delete Purchase Receive'),
 ('purchase_invoice.create','Purchase','Create Purchase Invoice'),
 ('purchase_invoice.update','Purchase','Update Purchase Invoice'),
 ('purchase_invoice.delete','Purchase','Delete Purchase Invoice'),
 ('sales_order.create','Sales','Create Sales Order'),
 ('sales_order.update','Sales','Update Sales Order'),
 ('sales_order.delete','Sales','Delete Sales Order'),
 ('sales_sppb.create','Sales','Create Sales SPPB'),
 ('sales_sppb.update','Sales','Update Sales SPPB'),
 ('sales_sppb.delete','Sales','Delete Sales SPPB'),
 ('sales_delivery.create','Sales','Create Sales Delivery'),
 ('sales_delivery.update','Sales','Update Sales Delivery'),
 ('sales_delivery.delete','Sales','Delete Sales Delivery'),
 ('sales_invoice.create','Sales','Create Sales Invoice'),
 ('sales_invoice.update','Sales','Update Sales Invoice'),
 ('sales_invoice.delete','Sales','Delete Sales Invoice'),
 ('sales_profit.create','Sales','Create Sales Profit'),
 ('sales_profit.update','Sales','Update Sales Profit'),
 ('sales_profit.delete','Sales','Delete Sales Profit'),
 ('finance_transaction.create','Finance','Create Finance Transaction'),
 ('finance_transaction.update','Finance','Update Finance Transaction'),
 ('finance_transaction.delete','Finance','Delete Finance Transaction'),
 ('finance_payment.create','Finance','Create Finance Payment'),
 ('finance_payment.update','Finance','Update Finance Payment'),
 ('finance_payment.delete','Finance','Delete Finance Payment'),
 ('general_journal.view','Finance','View General Journal'),
 ('warehouse_transaction.create','Warehouse','Create Warehouse Transaction'),
 ('warehouse_transaction.update','Warehouse','Update Warehouse Transaction'),
 ('warehouse_transaction.delete','Warehouse','Delete Warehouse Transaction'),
 ('warehouse_lot.create','Warehouse','Create Warehouse Lot'),
 ('warehouse_lot.update','Warehouse','Update Warehouse Lot'),
 ('warehouse_lot.delete','Warehouse','Delete Warehouse Lot'),
 ('reorder_point.create','Warehouse','Create Reorder Point'),
 ('reorder_point.update','Warehouse','Update Reorder Point'),
 ('reorder_point.delete','Warehouse','Delete Reorder Point');

INSERT INTO app_permission (permission_id, app_id, permission_key, module, label, description)
SELECT UUID(), @app_id, n.permission_key, n.module, n.label, ''
FROM tmp_new_perm n
WHERE NOT EXISTS (SELECT 1 FROM app_permission p WHERE p.app_id = @app_id AND p.permission_key = n.permission_key);

INSERT INTO app_role_permission (app_role_id, permission_id)
SELECT @bo_role, p.permission_id
FROM app_permission p
JOIN tmp_new_perm n ON n.permission_key = p.permission_key
WHERE p.app_id = @app_id
  AND NOT EXISTS (SELECT 1 FROM app_role_permission rp WHERE rp.app_role_id = @bo_role AND rp.permission_id = p.permission_id);

DROP TEMPORARY TABLE tmp_new_perm;
```

**Verify:**

```sql
SELECT COUNT(*) FROM app_permission p
JOIN app_role_permission rp ON rp.permission_id = p.permission_id
WHERE p.app_id = 'appe16592dc7b88eab9' AND rp.app_role_id = (
  SELECT app_role_id FROM app_role WHERE app_id = 'appe16592dc7b88eab9' AND role_name = 'Business Owner' LIMIT 1)
  AND p.permission_key REGEXP '^(purchase_|sales_|finance_|warehouse_|reorder_point|general_journal)';
-- expect >= 43 after applying
```

## PROD (`movira_core`) — NOT yet applied

Same statements with `USE movira_core;` and `@app_id` set to Aluria's prod app_id. Run only after the deploy window is agreed (same gate as every other schema change).

## Checklist

- [ ] Apply on DEV, then run the verify query.
- [ ] Decide which non-BO roles get each key (see pending decision above). Record the decision in `PERMISSION_KEYS_REFERENCE.md`.
- [ ] Apply on PROD **before** deploying the API code.
- [ ] Smoke test as Admin Sales and Kepala Gudang: create/update on sales order and warehouse lot, plus approve on PO. Expect 403 until the grant exists.

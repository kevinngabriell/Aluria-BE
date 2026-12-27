# Aluria Schema Addendum — v69: `master.<entity>.view` for master list and detail reads

**Purpose.** Closes the GET part of BE-HR-02 (`CODE_REVIEW_2026-12-22.md`). Until now every logged-in user could read every master list and detail. From this release:

- `GET /v2/<master>` and `GET /v2/<master>/{id}` need `master.<entity>.view` (24 keys, one per master).
- Transaction screens (dropdowns, labels on detail pages) read the same rows through `GET /v2/lookup/{entity}` and `GET /v2/lookup/{entity}/{id}`. Lookups need no permission and return the same row shape.
- Writes keep their own keys (`master.*.manage`, `master.*.create|update|delete`).

**Deploy this migration before the code.** Without it, users without the new keys get 403 on master list and detail pages.

All rows live in `CORE_SCHEMA` only. Idempotent (anti-join on `app_id` + `permission_key`). Purely additive.

## Grant rule

Every new `master.<entity>.view` key goes to:

- **Business Owner**, and
- **every role that already holds any `master.%` or `settings.%` key**.

That keeps the admin pages (settings, master CRUD, detail dialogs) working for every role that can open them today. Roles that only hold transaction keys (sales, purchase, finance, warehouse) lose direct master browsing, but keep dropdowns through lookups.

## DEV (`movira_core_dev`)

```sql
USE `movira_core_dev`;
SET @app_id  := 'appe16592dc7b88eab9';

CREATE TEMPORARY TABLE tmp_new_perm (permission_key VARCHAR(100), module VARCHAR(60), label VARCHAR(150));
INSERT INTO tmp_new_perm VALUES
 ('master.region.view','Master','View Region'),
 ('master.origin.view','Master','View Origin'),
 ('master.unit_of_measure.view','Master','View Unit of Measure'),
 ('master.currency.view','Master','View Currency'),
 ('master.ppn_type.view','Master','View Tax Type (PPN)'),
 ('master.purchase_status.view','Master','View Purchase Status'),
 ('master.purchase_type.view','Master','View Purchase Type'),
 ('master.sales_status.view','Master','View Sales Status'),
 ('master.ship_via.view','Master','View Ship Via'),
 ('master.payment_method.view','Master','View Payment Method'),
 ('master.payment_term.view','Master','View Payment Term'),
 ('master.finance_category.view','Master','View Finance Category'),
 ('master.shipment_period.view','Master','View Shipment Period'),
 ('master.account_code.view','Master','View Account Code'),
 ('master.bank_account.view','Master','View Bank Account'),
 ('master.customer.view','Master','View Customer'),
 ('master.supplier.view','Master','View Supplier'),
 ('master.product.view','Master','View Product'),
 ('master.warehouse_location.view','Master','View Warehouse Location'),
 ('master.document_center.view','Master','View Document Center'),
 ('master.document_signature.view','Master','View Document Signature'),
 ('master.document_watermark.view','Master','View Document Watermark'),
 ('master.salary_category.view','Master','View Salary Category'),
 ('master.sales_target.view','Master','View Sales Target');

INSERT INTO app_permission (permission_id, app_id, permission_key, module, label, description)
SELECT UUID(), @app_id, n.permission_key, n.module, n.label, ''
FROM tmp_new_perm n
WHERE NOT EXISTS (SELECT 1 FROM app_permission p WHERE p.app_id = @app_id AND p.permission_key = n.permission_key);

-- Business Owner, plus every role that already holds a master.* or settings.* key
INSERT INTO app_role_permission (app_role_id, permission_id)
SELECT DISTINCT r.app_role_id, p.permission_id
FROM app_role r
CROSS JOIN tmp_new_perm n
JOIN app_permission p ON p.app_id = @app_id AND p.permission_key = n.permission_key
WHERE r.app_id = @app_id
  AND (r.role_name = 'Business Owner'
       OR EXISTS (SELECT 1 FROM app_role_permission rp
                  JOIN app_permission q ON q.permission_id = rp.permission_id
                  WHERE rp.app_role_id = r.app_role_id
                    AND (q.permission_key LIKE 'master.%' OR q.permission_key LIKE 'settings.%')))
  AND NOT EXISTS (SELECT 1 FROM app_role_permission x WHERE x.app_role_id = r.app_role_id AND x.permission_id = p.permission_id);

DROP TEMPORARY TABLE tmp_new_perm;
```

**Verify:**

```sql
SELECT p.permission_key, COUNT(rp.app_role_id) AS roles
FROM app_permission p
LEFT JOIN app_role_permission rp ON rp.permission_id = p.permission_id
WHERE p.app_id = 'appe16592dc7b88eab9' AND p.permission_key LIKE 'master.%.view'
GROUP BY p.permission_key;
-- expect every key >= 1 role (Business Owner at least)
```

Also check the lookup endpoints as a role with no `master.*` keys: `GET /v2/lookup/customer` returns 200, and `GET /v2/customer` returns 403.

## PROD (`movira_core`) — NOT yet applied

Same statements with `USE movira_core;` and `@app_id` set to Aluria's prod app_id. Run only after the deploy window is agreed.

## Checklist

- [ ] Apply on DEV, then run the verify queries.
- [ ] Apply on PROD **before** deploying the API and frontend code.
- [ ] Smoke test as a sales role: a new sales order shows customer, product, UoM, PPN, and status dropdowns (lookups). Settings → Customer page as a role without `master.customer.view` shows 403.

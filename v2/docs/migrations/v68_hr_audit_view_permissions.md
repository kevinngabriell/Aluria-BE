# Aluria Schema Addendum — v68: permission keys for HR employee/salary and the audit log

**Purpose.** Closes BE-HR-02 (`CODE_REVIEW_2026-12-22.md`). Four endpoints read sensitive data without any permission check:

| Endpoint | Key | Gate |
|---|---|---|
| `GET /employee`, `GET /employee/{id}` (personal data) | `hr.employee.view` | GET |
| `GET /salary-transaction` (salary) | `hr_salary_transaction.view` | GET |
| `POST/PUT/DELETE /salary-transaction` | `hr_salary_transaction.create` / `.update` / `.delete` | `requireModuleWrite()` |
| `GET /audit-log` (company-wide trail) | `audit.log.view` | GET, except a single document's history (`module` + `reference_id`) |

Approve/reject of employees is unchanged (`settings.users.set_status`).

**Deploy this migration before the code.** Without it, users lacking the keys get 403 on these reads and writes.

All rows live in `CORE_SCHEMA` only. Idempotent (anti-join on `app_id` + `permission_key`). Purely additive.

## Grant rules

- **Business Owner** receives all six keys.
- `hr.employee.view` and `audit.log.view` also go to every role that already holds `settings.users.set_status`. Those roles already manage employees (approve/reject), so they keep the screens they use today.
- `hr_salary_transaction.*` goes to **Business Owner** and to the **Finance** role (by name). Any other role gets no salary access.
- **HR role:** not in the seed list yet (see `PERMISSION_KEYS_REFERENCE.md`). Once it exists, grant the four `hr_salary_transaction.*` keys to it the same way as the Finance block below.

## DEV (`movira_core_dev`)

```sql
USE `movira_core_dev`;
SET @app_id  := 'appe16592dc7b88eab9';
SET @bo_role := (SELECT app_role_id FROM app_role WHERE app_id = @app_id AND role_name = 'Business Owner' LIMIT 1);

CREATE TEMPORARY TABLE tmp_new_perm (permission_key VARCHAR(100), module VARCHAR(60), label VARCHAR(150));
INSERT INTO tmp_new_perm VALUES
 ('hr.employee.view','HR','View Employees'),
 ('audit.log.view','Audit','View Audit Log'),
 ('hr_salary_transaction.view','HR','View Salary Transactions'),
 ('hr_salary_transaction.create','HR','Create Salary Transaction'),
 ('hr_salary_transaction.update','HR','Update Salary Transaction'),
 ('hr_salary_transaction.delete','HR','Delete Salary Transaction');

INSERT INTO app_permission (permission_id, app_id, permission_key, module, label, description)
SELECT UUID(), @app_id, n.permission_key, n.module, n.label, ''
FROM tmp_new_perm n
WHERE NOT EXISTS (SELECT 1 FROM app_permission p WHERE p.app_id = @app_id AND p.permission_key = n.permission_key);

-- Business Owner: all six keys
INSERT INTO app_role_permission (app_role_id, permission_id)
SELECT @bo_role, p.permission_id
FROM app_permission p
JOIN tmp_new_perm n ON n.permission_key = p.permission_key
WHERE p.app_id = @app_id
  AND NOT EXISTS (SELECT 1 FROM app_role_permission rp WHERE rp.app_role_id = @bo_role AND rp.permission_id = p.permission_id);

-- Finance role (by name): salary keys
INSERT INTO app_role_permission (app_role_id, permission_id)
SELECT r.app_role_id, p.permission_id
FROM app_role r
JOIN app_permission p ON p.app_id = @app_id AND p.permission_key IN ('hr_salary_transaction.view','hr_salary_transaction.create','hr_salary_transaction.update','hr_salary_transaction.delete')
WHERE r.app_id = @app_id AND r.role_name = 'Finance'
  AND NOT EXISTS (SELECT 1 FROM app_role_permission x WHERE x.app_role_id = r.app_role_id AND x.permission_id = p.permission_id);

-- Roles that already manage employees: view employee and audit log
INSERT INTO app_role_permission (app_role_id, permission_id)
SELECT DISTINCT rp.app_role_id, v.permission_id
FROM app_role_permission rp
JOIN app_permission src ON src.permission_id = rp.permission_id AND src.permission_key = 'settings.users.set_status'
JOIN app_permission v   ON v.app_id = @app_id AND v.permission_key IN ('hr.employee.view', 'audit.log.view')
WHERE src.app_id = @app_id
  AND NOT EXISTS (SELECT 1 FROM app_role_permission x WHERE x.app_role_id = rp.app_role_id AND x.permission_id = v.permission_id);

DROP TEMPORARY TABLE tmp_new_perm;
```

**Verify:**

```sql
SELECT p.permission_key, COUNT(rp.app_role_id) AS roles
FROM app_permission p
LEFT JOIN app_role_permission rp ON rp.permission_id = p.permission_id
WHERE p.app_id = 'appe16592dc7b88eab9'
  AND p.permission_key IN ('hr.employee.view','audit.log.view','hr_salary_transaction.view','hr_salary_transaction.create','hr_salary_transaction.update','hr_salary_transaction.delete')
GROUP BY p.permission_key;
-- expect every key >= 1 role; hr.employee.view and audit.log.view >= the number of settings.users.set_status holders
```

## PROD (`movira_core`) — NOT yet applied

Same statements with `USE movira_core;` and `@app_id` set to Aluria's prod app_id. Run only after the deploy window is agreed (same gate as every other schema change).

## Checklist

- [ ] Apply on DEV, then run the verify query.
- [ ] Confirm the role name `Finance` exists in DEV and PROD (the grant matches by name). Create an HR role and grant it the salary keys if needed.
- [ ] Apply on PROD **before** deploying the API code.
- [ ] Smoke test: employee-management page as a role without `settings.users.set_status` (expect 403), audit timeline on a sales order as any role (expect it to load), salary page as HR (expect 403 until granted).

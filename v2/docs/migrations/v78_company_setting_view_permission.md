# Aluria Schema Addendum — v78: `master.company_setting.view`

**Purpose.** Closes the GET part of BE-HR-02 for the company setting menu (`CODE_REVIEW_2026-12-22.md`, BE-MST-03).

- `GET /v2/company-setting-menu`, `GET /v2/company-setting-menu/{id}`, and `GET .../{id}/details[/{detail_id}]` now need `master.company_setting.view`.
- Writes keep `master.company_setting.manage`.
- **Grant rule:** every role of the app gets the key, so all employees can still view the menu by default. Remove it from a role only if that role should not see these settings.

**Deploy this migration before the code.** Without it, every role gets 403 on the company setting menu.

All rows live in `CORE_SCHEMA`. Idempotent (anti-join on `app_id` + `permission_key`). Purely additive.

## 1. Catalog key (CORE_SCHEMA)

```sql
SET @app_id := '<APP_ID>';

INSERT INTO app_permission (permission_id, app_id, permission_key, module, label, description)
SELECT UUID(), @app_id, 'master.company_setting.view', 'Master', 'View Company Setting', ''
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM app_permission p
  WHERE p.app_id = @app_id AND p.permission_key = 'master.company_setting.view'
);
```

## 2. Grant to every role of the app

```sql
SET @app_id := '<APP_ID>';

INSERT INTO app_role_permission (app_role_id, permission_id)
SELECT r.app_role_id, p.permission_id
FROM app_role r
JOIN app_permission p ON p.app_id = @app_id AND p.permission_key = 'master.company_setting.view'
WHERE r.app_id = @app_id
  AND NOT EXISTS (
    SELECT 1 FROM app_role_permission x
    WHERE x.app_role_id = r.app_role_id AND x.permission_id = p.permission_id
  );
```

**Verify:**

```sql
SELECT r.role_name, (SELECT COUNT(*) FROM app_role_permission rp
                     JOIN app_permission p ON p.permission_id = rp.permission_id
                     WHERE rp.app_role_id = r.app_role_id AND p.permission_key = 'master.company_setting.view') AS has_view
FROM app_role r
WHERE r.app_id = '<APP_ID>';
```

Every row should show `has_view = 1`.

Run on DEV first, then PROD. Replace `<APP_ID>` with the app id of the environment.

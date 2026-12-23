# Aluria Schema Addendum — v64: file_object metadata for object storage (BE-CORE-13)

Closes BE-CORE-13 in `CODE_REVIEW_2026-12-22.md`. Before this change, `/api/v2/files` kept no
record of who uploaded an object, which module uses it, or its hash. Any authenticated user of a
company could delete any object of that company, including watermarks and signatures owned by
other modules. Nothing could be traced or audited.

## Schema

Replace `<APP_SCHEMA>` with the Aluria app schema of the target environment (the value of
`APP_SCHEMA` in `.env`, same schema as `document_watermark` and `audit_log`).

```sql
CREATE TABLE IF NOT EXISTS `<APP_SCHEMA>`.`file_object` (
  `id`          VARCHAR(36)  NOT NULL,
  `company_id`  VARCHAR(50)  NOT NULL,
  `file_key`    VARCHAR(512) NOT NULL,
  `file_name`   VARCHAR(255) NOT NULL,
  `content_type` VARCHAR(127) NOT NULL,
  `file_size`   BIGINT UNSIGNED NOT NULL,
  `sha256`      CHAR(64)     NOT NULL,
  `module`      VARCHAR(64)  NOT NULL DEFAULT 'general',
  `ref_id`      VARCHAR(64)  NULL,
  `uploaded_by` VARCHAR(64)  NOT NULL,
  `uploaded_at` DATETIME     NOT NULL,
  `deleted_by`  VARCHAR(64)  NULL,
  `deleted_at`  DATETIME     NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_file_object_key` (`file_key`),
  KEY `idx_file_object_company_module` (`company_id`, `module`, `ref_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
```

Run it once. `CREATE TABLE IF NOT EXISTS` makes a re-run safe. There is no backfill: objects
uploaded before this change have no row (see "Behaviour after this change").

## Deploy order (required)

1. Apply the `CREATE TABLE` above in the target environment.
2. Deploy the backend code and the matching FE change (the watermark dialog now sends
   `module=document_watermark`).

Without step 1, every upload fails with 503 (the insert runs after the object is stored, and the
stored object is removed again). Old FE clients that do not send `module` keep working: the
upload is filed under `general`.

## Behaviour after this change

- `POST /api/v2/files` (multipart): optional fields `module` (default `general`; one of
  `general`, `document_watermark`, `document_signature`, `document_center`) and `ref_id`
  (optional, max 64 characters).
  - The extension must be allowed **and** the real bytes must match it (`finfo`). A PDF renamed
    from a text file is rejected with 400 `File content does not match its extension`.
  - Uploading into a module that has a permission (`master.<module>.manage`) requires that
    permission. Otherwise 403.
  - The row is written to `file_object` and an audit entry is written (`files` / `upload`).
    If the row cannot be written, the object is removed from storage again.
- `DELETE /api/v2/files?key=...`:
  - 404 when there is no live row for the key in this company. This includes objects uploaded
    before this change.
  - 403 unless the caller is the uploader, or holds the module's `manage` permission.
  - Soft delete: `deleted_by` and `deleted_at` are set, and an audit entry is written
    (`files` / `delete`). The object is removed from storage first. If that fails, the row stays
    live and the caller can retry.
- `GET /api/v2/files?key=...`: unchanged. It still checks only that the key belongs to the company.

## Not in this addendum

- Objects that have no `file_object` row (uploaded before v64) cannot be deleted through the API.
  A one-off backfill would need the module for each key, and that is not in the data.
- Deleting a watermark does not delete its object yet (the watermark endpoints never called
  storage). The orphan now has a row, so it can be found, but nothing removes it.
- `ref_id` is not checked against the owning module's table.
- GET does not require a row, so it still works for legacy keys.

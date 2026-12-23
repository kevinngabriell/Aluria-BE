# Files API (object storage)

> **Base URL:** `/api/v2/files`
> **Auth:** All endpoints require `Authorization: Bearer <access_token>`

Files are stored in the S3-compatible Cloudeka object storage. Credentials come from
`v2/.env` (`S3_ENDPOINT`, `S3_REGION`, `S3_BUCKET`, `S3_ACCESS_KEY_ID`, `S3_SECRET_ACCESS_KEY`);
if unset, endpoints return `503 Object storage is not configured`.
Object keys are `{company_id}/{folder}/{uuid}.{ext}`; a company can only read/delete its own keys.
Every upload is recorded in `file_object` (see `docs/migrations/v64_file_object.md`).

| Method | Path | Description |
|--------|------|-------------|
| POST   | `/api/v2/files` | Upload a file (`multipart/form-data`) |
| GET    | `/api/v2/files?key=` | Get a 5-minute pre-signed download URL |
| DELETE | `/api/v2/files?key=` | Delete a file (uploader or module `manage` permission) |

### POST `/api/v2/files`

Form fields:
- `file` (required, max 10 MB; pdf, png, jpg, jpeg, gif, webp, doc, docx, xls, xlsx, csv, txt). The file content must match the extension, checked with `finfo`.
- `folder` (optional, `[a-z0-9_-]`, default `general`).
- `module` (optional, default `general`): `general`, `document_watermark`, `document_signature`, `document_center`. A module other than `general` requires `master.<module>.manage`.
- `ref_id` (optional, max 64 characters): id of the record that uses the file.

`201 Created`:

```json
{ "status_code": 201, "status_message": "File uploaded successfully",
  "data": { "key": "cmp.../watermark/<uuid>.png", "file_name": "logo.png", "file_size": 20480, "content_type": "image/png", "module": "document_watermark", "ref_id": null } }
```

`400` file missing, too large, type not allowed, content does not match extension, unknown module, or `ref_id` too long. `403` no permission for the module.

### GET `/api/v2/files?key=...`

`200 OK` → `data: { "url": "<pre-signed url>", "expires_in": 300 }`. `400` if the key is missing or not owned by the company.

### DELETE `/api/v2/files?key=...`

`200 OK`. `400` if the key is missing or not owned by the company. `404` if the company has no live record for the key (including objects uploaded before `file_object` existed). `403` if the caller is neither the uploader nor a holder of the module's `manage` permission. Deletion is a soft delete in `file_object` and is written to the audit log.

### Errors from object storage

`503` with a generic message. The details are written to the server log only.

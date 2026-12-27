# Company API

> **Last updated:** 2026-12-02 00:00:00 WIB
> **Base URL:** `/api/v2/company`
> **Auth:** All endpoints require `Authorization: Bearer <access_token>`

Minimal, read-only. Returns the caller's own company — `company_code`, which an employee needs to
self-register via `/account/register` (there is no in-app "invite" flow; the owner shares this code
manually), plus `company_name` and `company_address` for printed documents. Full company-profile
editing is a separate, not-yet-built concern.

---

## Endpoints

| Method | Path | Description |
|--------|------|-------------|
| GET | `/api/v2/company` | Get the caller's own company (`company_code`, `company_name`, `company_address`) |

---

### GET `/api/v2/company`

#### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "Company found",
  "data": {
    "company_code": "PTTEST1A2B",
    "company_name": "PT Test",
    "company_address": "Jl. Contoh No. 1, Jakarta"
  }
}
```

#### Response `404 Not Found`

```json
{ "status_code": 404, "status_message": "Company not found", "data": [] }
```

#### Response `405 Method Not Allowed`

Any method other than `GET`.

# Purchase Order API

> **Last updated:** 2026-07-25 17:58:51 WIB
> **Base URL:** `/api/v2/purchase-order`
> **Auth:** All endpoints require `Authorization: Bearer <access_token>`

---

## Endpoints

| Method | Path | Description |
|--------|------|-------------|
| GET    | `/api/v2/purchase-order/generate-number` | Generate the next `po_display_number` for the given purchase type |
| GET    | `/api/v2/purchase-order/settings/delivery-address` | Get the authenticated company's name and address (delivery address shown on Purchase Order Local) |
| GET    | `/api/v2/purchase-order/settings/shipping-marks-default` | Get the authenticated company's default "Shipping Marks" template text |
| PUT    | `/api/v2/purchase-order/settings/shipping-marks-default` | Set the authenticated company's default "Shipping Marks" template text |
| GET    | `/api/v2/purchase-order` | List all purchase orders (paginated) |
| POST   | `/api/v2/purchase-order` | Create a new purchase order (with items) |
| GET    | `/api/v2/purchase-order/{id}` | Get purchase order detail (with items) |
| PUT    | `/api/v2/purchase-order/{id}` | Update a purchase order |
| DELETE | `/api/v2/purchase-order/{id}` | Delete a purchase order |
| PATCH  | `/api/v2/purchase-order/{id}/approve` | Approve a purchase order |
| PATCH  | `/api/v2/purchase-order/{id}/reject` | Reject a purchase order |
| PUT    | `/api/v2/purchase-order/{id}/revision` | Revise a rejected purchase order atomically (header, items, status Draft) |
| PATCH  | `/api/v2/purchase-order/{id}/revise` | Revise a rejected purchase order back to Draft |
| GET    | `/api/v2/purchase-order/{id}/export` | Download the purchase order as a `.docx` file |
| GET    | `/api/v2/purchase-order/{id}/items` | List items of a purchase order |
| POST   | `/api/v2/purchase-order/{id}/items` | Add an item to a purchase order |
| GET    | `/api/v2/purchase-order/{id}/items/{item_id}` | Get a single purchase order item |
| PUT    | `/api/v2/purchase-order/{id}/items/{item_id}` | Update a purchase order item |
| DELETE | `/api/v2/purchase-order/{id}/items/{item_id}` | Delete a purchase order item |

---

### GET `/api/v2/purchase-order/generate-number`

Generate the next `po_display_number` for the authenticated company **and** the given `type_id`. This is a read-only preview — it does not reserve or persist the number; it is not guaranteed to remain the next number if another purchase order of the same type is created in the meantime. Call it right before submitting the `POST` request.

The number format is **not hardcoded** — it is read from `purchase_type.number_format` (a template string) and `purchase_type.sequence_digits` for the given `type_id` (see `GET /api/v2/purchase-type`). Supported tokens in the template: `{company_code}` (the authenticated company's `app_company.company_code`, uppercased), `{month}` (Roman numeral, `I`–`XII`), `{yyyy}` (4-digit year), `{yy}` (2-digit year), `{seq}` (zero-padded counter, width = `sequence_digits`). The counter resets whenever any token other than `{seq}` changes value (e.g. a new month or year) because it counts existing `po_display_number` rows matching the rendered pattern for that `company_id` + `type_id`.

Current configured formats (seeded to match the pre-existing purchase order numbers on this system):

| Purchase type | `number_format` | `sequence_digits` | Example |
|----------------|------------------|--------------------|---------|
| Import | `{company_code}/{yy}/{month}/{seq}` | 4 | `VKN/26/VII/0030` |
| Local | `{company_code}/L/{month}/{yyyy}/{seq}` | 3 | `VKN/L/VI/2026/015` |

A purchase type with no `number_format` configured (e.g. a newly created type) cannot generate numbers until an admin sets one via `PUT /api/v2/purchase-type/{id}` — see the `purchase-type` module doc.

#### Query parameters

| Parameter | Type   | Required | Description |
|-----------|--------|----------|-------------|
| type_id   | string | Yes      | The `purchase_type` ID to generate the number for |

#### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "Purchase order number generated successfully",
  "data": {
    "po_display_number": "VKN/26/VII/0030"
  }
}
```

#### Response `400 Bad Request`

```json
{
  "status_code": 400,
  "status_message": "type_id is required",
  "data": []
}
```

#### Response `404 Not Found`

```json
{
  "status_code": 404,
  "status_message": "Purchase type not found",
  "data": []
}
```

#### Response `500 Internal Server Error`

```json
{
  "status_code": 500,
  "status_message": "Purchase type \"New Type\" has no number_format configured",
  "data": []
}
```

---

### GET `/api/v2/purchase-order/settings/delivery-address`

Returns the authenticated company's own name and address (`app_company.company_name` / `company_address`). The Purchase Order (Local) form shows it as the read-only "Delivery Address". `delivery_address` is `""` if the company has no address on file.

```json
{ "status_code": 200, "status_message": "Delivery address retrieved", "data": { "company_name": "PT Maju Bersama", "delivery_address": "Jl. ..." } }
```

---

### GET `/api/v2/purchase-order/settings/shipping-marks-default`

Get the authenticated company's default "Shipping Marks" template text — the prefill text a client should use to seed the free-text `shipping_marks` field on `POST /api/v2/purchase-order` (e.g. on the New Purchase Order (Import) form). This is a per-company setting, not a purchase-order field.

#### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "Shipping marks default retrieved",
  "data": {
    "shipping_marks_default": "VIK - PO - No....\nInv. No....DD......\nJakarta"
  }
}
```

`shipping_marks_default` is `""` (empty string) if the company has never set one — there is no separate 404 case.

---

### PUT `/api/v2/purchase-order/settings/shipping-marks-default`

Set the authenticated company's default "Shipping Marks" template text.

#### Request body (`application/json`)

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| shipping_marks_default | string | Yes | The new default template text. May be an empty string to clear it — this is an upsert, not a partial update, so the field must always be present. |

#### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "Shipping marks default updated successfully",
  "data": {
    "shipping_marks_default": "VIK - PO - No....\nInv. No....DD......\nJakarta"
  }
}
```

#### Response `400 Bad Request`

```json
{
  "status_code": 400,
  "status_message": "shipping_marks_default is required",
  "data": []
}
```

---

### GET `/api/v2/purchase-order`

List all purchase orders belonging to the authenticated company.

#### Query parameters

| Parameter   | Type   | Required | Default | Description |
|-------------|--------|----------|---------|-------------|
| page        | int    | No       | 1       | Page number |
| limit       | int/string | No | 15 | Items per page (max 15), or `all` to return every matching row (used by list exports) |
| search      | string | No       | —       | Search on `po_display_number` |
| status_id   | string | No       | —       | Filter by `status_id` |
| supplier_id | string | No       | —       | Filter by `supplier_id` |
| type_id     | string | No       | —       | Filter by `type_id` — e.g. the `purchase_type` row for `"Local"` or `"Import"` (see `GET /api/v2/purchase-type`) |
| date_from   | string (date) | No | —    | Filter `po_date >=` this date (`YYYY-MM-DD`) |
| date_to     | string (date) | No | —    | Filter `po_date <=` this date (`YYYY-MM-DD`) |

#### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "Purchase orders found",
  "data": {
    "data": [
      {
        "id": "a1b2c3d4-e5f6-4a5b-8c9d-0e1f2a3b4c5d",
        "company_id": "b2c3d4e5-f6a7-4b5c-9d0e-1f2a3b4c5d6e",
        "po_display_number": "PO-2026-0001",
        "po_date": "2026-07-01",
        "supplier_id": "c3d4e5f6-a7b8-4c5d-0e1f-2a3b4c5d6e7f",
        "supplier_name": "PT Sumber Baja",
        "shipment_method": "FOB",
        "shipment_period_id": "shp_early_jul",
        "period_name": "Early July",
        "term_id": "d4e5f6a7-b8c9-4d5e-1f2a-3b4c5d6e7f8a",
        "term_name": "Net 30",
        "payment_method_id": "e5f6a7b8-c9d0-4e5f-2a3b-4c5d6e7f8a9b",
        "method_name": "Bank Transfer",
        "origin_id": "f6a7b8c9-d0e1-4f5a-3b4c-5d6e7f8a9b0c",
        "origin_name": "China",
        "shipping_marks": "N/A",
        "remarks": "Urgent order",
        "status_id": "a7b8c9d0-e1f2-4a5b-4c5d-6e7f8a9b0c1d",
        "status_name": "Approved",
        "type_id": "b8c9d0e1-f2a3-4b5c-5d6e-7f8a9b0c1d2e",
        "type_name": "Import",
        "currency_id": "c9d0e1f2-a3b4-4c5d-6e7f-8a9b0c1d2e3f",
        "currency_code": "USD",
        "currency_name": "US Dollar",
        "ppn_type_id": "d0e1f2a3-b4c5-4d5e-7f8a-9b0c1d2e3f4a",
        "ppn_name": "PPN 11%",
        "container_number": "CONT1234567",
        "bl_number": "BL-998877",
        "vessel_name": "MV Nusantara",
        "etd_date": "2026-07-10",
        "eta_date": "2026-07-20",
        "approved_by": null,
        "approved_at": null,
        "created_by": "Budi Santoso",
        "created_at": "2026-07-01 10:00:00",
        "updated_by": null,
        "updated_at": null,
        "deleted_at": null
      }
    ],
    "pagination": {
      "total": 42,
      "page": 1,
      "limit": 10,
      "total_pages": 5
    }
  }
}
```

#### Response `404 Not Found`

```json
{
  "status_code": 404,
  "status_message": "No purchase orders found",
  "data": []
}
```

---

### POST `/api/v2/purchase-order`

Create a new purchase order together with its items. Server-side sets `status_id` to the `Draft` purchase status — the client does not send `status_id`.

#### Request body (`application/json`)

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| po_display_number | string | No | Nomor PO manual (opsional). Kalau diisi, dipakai apa adanya setelah dicek unik: `409` kalau sudah dipakai, `400` kalau format tidak valid (maks 50 karakter: huruf, angka, `/`, `-`, `.`, `_`, spasi). Kalau kosong, server mengalokasikan nomor dari format tipe. |
| po_date | string (date) | Yes | PO date |
| supplier_id | string | Yes | Supplier ID |
| items | array | Yes | Non-empty array of order items — see below |
| shipment_method | string | No | One of `FOB`, `CIF`, `EXW`, `CFR`, `CIP`, `DAP`, `DDP`, `FCA` |
| shipment_period_id | string | No | FK to `shipment_period.id` — the ETA shipment period (e.g. "Early July"), see `GET /api/v2/shipment-period` |
| term_id | string | No | — |
| payment_method_id | string | No | — |
| origin_id | string | No | — |
| shipping_marks | string | No | — |
| remarks | string | No | — |
| type_id | string | No | — |
| currency_id | string | No | — |
| ppn_type_id | string | No | — |
| container_number | string | No | — |
| bl_number | string | No | — |
| vessel_name | string | No | — |
| etd_date | string (date) | No | Estimated time of departure |
| eta_date | string (date) | No | Estimated time of arrival |

**`items[]` object:**

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| product_name | string | Yes | — |
| product_id | string | No | Optional link to the product master (`GET /api/v2/product`). When provided, must reference an existing, non-deleted product in the same company; `product_name` is then overwritten with that product's current name |
| quantity | number | Yes | — |
| packaging_size | number | Yes | — |
| unit_price | number | Yes | — |
| vat | number | No | Defaults to `0` |
| total | number | No | Defaults to `(quantity * unit_price) + vat` if not provided |

#### Response `201 Created`

```json
{
  "status_code": 201,
  "status_message": "Purchase order created successfully",
  "data": {
    "purchase_order_id": "a1b2c3d4-e5f6-4a5b-8c9d-0e1f2a3b4c5d"
  }
}
```

#### Response `400 Bad Request`

```json
{
  "status_code": 400,
  "status_message": "po_display_number is required",
  "data": []
}
```

```json
{
  "status_code": 400,
  "status_message": "items must be a non-empty array",
  "data": []
}
```

```json
{
  "status_code": 400,
  "status_message": "items.product_name is required",
  "data": []
}
```

```json
{
  "status_code": 400,
  "status_message": "shipment_method must be one of FOB, CIF, EXW, CFR, CIP, DAP, DDP, FCA",
  "data": []
}
```

#### Response `409 Conflict`

```json
{
  "status_code": 409,
  "status_message": "Purchase order already exists",
  "data": []
}
```

---

### GET `/api/v2/purchase-order/{id}`

Get detail of a single purchase order, including its nested `items` array.

#### Path parameters

| Parameter | Type | Description |
|-----------|------|-------------|
| id | string | The purchase order ID (UUID) |

#### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "Purchase order found",
  "data": {
    "id": "a1b2c3d4-e5f6-4a5b-8c9d-0e1f2a3b4c5d",
    "company_id": "b2c3d4e5-f6a7-4b5c-9d0e-1f2a3b4c5d6e",
    "po_display_number": "PO-2026-0001",
    "po_date": "2026-07-01",
    "supplier_id": "c3d4e5f6-a7b8-4c5d-0e1f-2a3b4c5d6e7f",
    "supplier_name": "PT Sumber Baja",
    "shipment_method": "FOB",
    "shipment_period_id": "shp_early_jul",
    "period_name": "Early July",
    "term_id": "d4e5f6a7-b8c9-4d5e-1f2a-3b4c5d6e7f8a",
    "term_name": "Net 30",
    "payment_method_id": "e5f6a7b8-c9d0-4e5f-2a3b-4c5d6e7f8a9b",
    "method_name": "Bank Transfer",
    "origin_id": "f6a7b8c9-d0e1-4f5a-3b4c-5d6e7f8a9b0c",
    "origin_name": "China",
    "shipping_marks": "N/A",
    "remarks": "Urgent order",
    "status_id": "a7b8c9d0-e1f2-4a5b-4c5d-6e7f8a9b0c1d",
    "status_name": "Approved",
    "type_id": "b8c9d0e1-f2a3-4b5c-5d6e-7f8a9b0c1d2e",
    "type_name": "Import",
    "currency_id": "c9d0e1f2-a3b4-4c5d-6e7f-8a9b0c1d2e3f",
    "currency_code": "USD",
    "currency_name": "US Dollar",
    "ppn_type_id": "d0e1f2a3-b4c5-4d5e-7f8a-9b0c1d2e3f4a",
    "ppn_name": "PPN 11%",
    "container_number": "CONT1234567",
    "bl_number": "BL-998877",
    "vessel_name": "MV Nusantara",
    "etd_date": "2026-07-10",
    "eta_date": "2026-07-20",
    "approved_by": null,
    "approved_at": null,
    "created_by": "Budi Santoso",
    "created_at": "2026-07-01 10:00:00",
    "updated_by": null,
    "updated_at": null,
    "deleted_at": null,
    "items": [
      {
        "id": "e1f2a3b4-c5d6-4e5f-8a9b-0c1d2e3f4a5b",
        "purchase_order_id": "a1b2c3d4-e5f6-4a5b-8c9d-0e1f2a3b4c5d",
        "product_name": "Steel Rod 12mm",
        "quantity": 100,
        "packaging_size": 10,
        "unit_price": 50000,
        "vat": 5000,
        "total": 5005000,
        "created_by": "Budi Santoso",
        "created_at": "2026-07-01 10:00:00",
        "updated_by": null,
        "updated_at": null,
        "deleted_at": null
      }
    ]
  }
}
```

#### Response `404 Not Found`

```json
{
  "status_code": 404,
  "status_message": "Purchase order not found",
  "data": []
}
```

---

### PUT `/api/v2/purchase-order/{id}`

Update a purchase order. Only send the fields you want to change. Does not update items — use the items sub-resource for that. `status_id` cannot be changed here — status transitions only happen via `approve`/`reject`/`revise`.

#### Path parameters

| Parameter | Type | Description |
|-----------|------|-------------|
| id | string | The purchase order ID |

#### Request body (`application/json`)

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| po_display_number | string | No | Cannot be empty if provided |
| supplier_id | string | No | Cannot be empty if provided |
| term_id | string | No | Cannot be empty if provided |
| payment_method_id | string | No | Cannot be empty if provided |
| origin_id | string | No | Cannot be empty if provided |
| shipping_marks | null \| string | No | Send `""` to clear it to `NULL` |
| remarks | null \| string | No | Send `""` to clear it to `NULL` |
| type_id | string | No | Cannot be empty if provided |
| currency_id | string | No | Cannot be empty if provided |
| ppn_type_id | string | No | Cannot be empty if provided |
| container_number | string | No | Cannot be empty if provided |
| bl_number | string | No | Cannot be empty if provided |
| vessel_name | string | No | Cannot be empty if provided |
| shipment_period_id | string | No | Cannot be empty if provided. FK to `shipment_period.id` |
| po_date | string (date) | No | — |
| etd_date | string (date) | No | — |
| eta_date | string (date) | No | — |
| shipment_method | string | No | One of `FOB`, `CIF`, `EXW`, `CFR`, `CIP`, `DAP`, `DDP`, `FCA` |

#### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "Purchase order updated successfully",
  "data": []
}
```

#### Response `400 Bad Request`

```json
{
  "status_code": 400,
  "status_message": "No fields provided for update",
  "data": []
}
```

#### Response `404 Not Found`

```json
{
  "status_code": 404,
  "status_message": "Purchase order not found",
  "data": []
}
```

---

### DELETE `/api/v2/purchase-order/{id}`

Soft-deletes the purchase order (sets `deleted_at`) — it will no longer appear in list/detail responses.

#### Path parameters

| Parameter | Type | Description |
|-----------|------|-------------|
| id | string | The purchase order ID |

#### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "Purchase order deleted successfully",
  "data": []
}
```

#### Response `404 Not Found`

```json
{
  "status_code": 404,
  "status_message": "Purchase order not found",
  "data": []
}
```

---

### PATCH `/api/v2/purchase-order/{id}/approve`

Approve a purchase order. Server-side sets `status_id` to the `Approved` purchase status, plus `approved_by`, `approved_at`. The client does not send `status_id`.

#### Path parameters

| Parameter | Type | Description |
|-----------|------|-------------|
| id | string | The purchase order ID |

#### Request body (`application/json`)

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| notes | string | No | Optional note recorded on the audit log entry |

#### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "Purchase order approved successfully",
  "data": []
}
```

#### Response `404 Not Found`

```json
{
  "status_code": 404,
  "status_message": "Purchase order not found",
  "data": []
}
```

---

### PATCH `/api/v2/purchase-order/{id}/reject`

Reject a purchase order. Server-side sets `status_id` to the `Rejected` purchase status (does not set `approved_by`/`approved_at`). The client does not send `status_id`.

#### Path parameters

| Parameter | Type | Description |
|-----------|------|-------------|
| id | string | The purchase order ID |

#### Request body (`application/json`)

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| notes | string | No | Optional note recorded on the audit log entry |

#### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "Purchase order rejected successfully",
  "data": []
}
```

#### Response `404 Not Found`

```json
{
  "status_code": 404,
  "status_message": "Purchase order not found",
  "data": []
}
```

---

### PUT `/api/v2/purchase-order/{id}/revision`

Revise a rejected purchase order in one atomic request: update its header and items, then move it from `Rejected` back to `Draft`. Everything is written in a single database transaction. If any step fails, nothing is saved and the document stays `Rejected`.

Use this instead of the separate `PUT` header → `PUT .../items/{item_id}` → `PATCH .../revise` sequence. Those calls are not atomic, and the header and item `PUT` calls are only allowed in `Draft`, so the old sequence fails for a `Rejected` document.

Requires permission `purchase_order.approve`. Every active item of the document must appear in `items`, so none is left on its old values.

Removed items are soft-deleted: list their IDs in `removed_item_ids` (array of strings, optional). An ID must not appear both in `items` and in `removed_item_ids`. Local and Import purchase orders use this same endpoint.

#### Path parameters

| Parameter | Type | Description |
|-----------|------|-------------|
| id | string | The purchase order ID |

#### Request body (`application/json`)

Header fields are optional. Only the fields you send are changed and validated.

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| po_date | string | No | `YYYY-MM-DD`. If sent, must be a valid date |
| eta_date | string | No | `YYYY-MM-DD`. Empty string clears it |
| supplier_id, shipment_period_id, payment_method_id, term_id, origin_id, currency_id | string | No | Must not be empty if sent. `supplier_id` must belong to this company |
| shipping_marks, remarks | string | No | Empty string clears the value |
| notes | string | No | Optional note recorded on the audit log entry |
| items | array | Yes | Non-empty list of items to update |

Each entry of `items`:

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| id | string | Yes | Item ID. Unique within the request, must belong to this document |
| quantity | string or number | Yes | Must be greater than 0 |
| unit_price | string or number | Yes | Must be 0 or greater |
| product_name | string | No | Must not be empty if sent |

#### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "Purchase order revised successfully",
  "data": []
}
```

#### Response `400 Bad Request`

Returned before any write for invalid input (for example a bad date, an empty required value, a quantity that is not greater than 0, or a duplicate item `id`). Also returned inside the transaction when an active item is missing from `items`, so nothing is saved.

#### Response `404 Not Found`

The purchase order or one of its items was not found. Nothing is saved.

#### Response `409 Conflict`

The current status is not `Rejected`. Nothing is saved.

#### Response `500 Internal Server Error`

Unexpected database error, or the `Draft` status is not configured. Nothing is saved.

---

### PATCH `/api/v2/purchase-order/{id}/revise`

Move a rejected purchase order back to `Draft` so it can be edited and resubmitted. Only allowed when the current status is `Rejected`.

#### Path parameters

| Parameter | Type | Description |
|-----------|------|-------------|
| id | string | The purchase order ID |

#### Request body (`application/json`)

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| notes | string | No | Optional note recorded on the audit log entry |

#### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "Purchase order revised successfully",
  "data": []
}
```

#### Response `400 Bad Request`

```json
{
  "status_code": 400,
  "status_message": "Only rejected purchase orders can be revised",
  "data": []
}
```

#### Response `404 Not Found`

```json
{
  "status_code": 404,
  "status_message": "Purchase order not found",
  "data": []
}
```

---

### GET `/api/v2/purchase-order/{id}/export`

Download the purchase order as a `.docx` file, matching the layout of the legacy v1 export (`purchase/exportPDF.php`). The template used is chosen by the purchase order's `type_name` (case-insensitive substring match): a `type_name` containing `"import"` uses the Import layout (supplier, term, origin, shipment, PPN-exclusive grand total), a `type_name` containing `"local"` uses the Local layout (supplier, payment, delivery date, PPN-inclusive total). Both layouts have a fixed 5-row item table (matching the original Word templates) — orders with fewer than 5 items leave the remaining rows blank; only the first 5 items are included if there are more.

#### Path parameters

| Parameter | Type | Description |
|-----------|------|-------------|
| id | string | The purchase order ID |

#### Response `200 OK`

Binary `.docx` file. Headers:

```
Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document
Content-Disposition: attachment; filename="POImport-{po_display_number}.docx"
```

(`POLocal-{po_display_number}.docx` for the Local layout.) The filename's `po_display_number` has any character outside `[A-Za-z0-9_-]` replaced with `-`.

#### Response `400 Bad Request`

```json
{
  "status_code": 400,
  "status_message": "Export template is not configured for purchase type \"New Type\"",
  "data": []
}
```

Returned when the purchase order's `type_name` does not contain `"import"` or `"local"` — there is no generic/fallback template.

#### Response `404 Not Found`

```json
{
  "status_code": 404,
  "status_message": "Purchase order not found",
  "data": []
}
```

---

### Purchase order items (`/api/v2/purchase-order/{id}/items`)

Items are also a sub-resource in their own right, separate from the nested `items` array returned on the purchase order itself. `{id}` below is the parent purchase order ID; the item's own ID is `{item_id}`.

#### GET `/api/v2/purchase-order/{id}/items`

List all items belonging to the purchase order.

##### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "Purchase order items found",
  "data": {
    "data": [
      {
        "id": "e1f2a3b4-c5d6-4e5f-8a9b-0c1d2e3f4a5b",
        "purchase_order_id": "a1b2c3d4-e5f6-4a5b-8c9d-0e1f2a3b4c5d",
        "product_name": "Steel Rod 12mm",
        "quantity": 100,
        "packaging_size": 10,
        "unit_price": 50000,
        "vat": 5000,
        "total": 5005000,
        "created_by": "Budi Santoso",
        "created_at": "2026-07-01 10:00:00",
        "updated_by": null,
        "updated_at": null,
        "deleted_at": null
      }
    ]
  }
}
```

##### Response `404 Not Found`

```json
{
  "status_code": 404,
  "status_message": "No purchase order items found",
  "data": []
}
```

If the parent purchase order does not belong to the company or does not exist, all item endpoints respond:

```json
{
  "status_code": 404,
  "status_message": "Purchase order not found",
  "data": []
}
```

#### POST `/api/v2/purchase-order/{id}/items`

Add a new item to an existing purchase order.

##### Request body (`application/json`)

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| product_name | string | Yes | — |
| quantity | number | Yes | — |
| packaging_size | number | Yes | — |
| unit_price | number | Yes | — |
| vat | number | No | Defaults to `0` |
| total | number | No | Defaults to `(quantity * unit_price) + vat` if not provided |

##### Response `201 Created`

```json
{
  "status_code": 201,
  "status_message": "Purchase order item created successfully",
  "data": {
    "purchase_order_item_id": "e1f2a3b4-c5d6-4e5f-8a9b-0c1d2e3f4a5b"
  }
}
```

##### Response `400 Bad Request`

```json
{
  "status_code": 400,
  "status_message": "product_name is required",
  "data": []
}
```

#### GET `/api/v2/purchase-order/{id}/items/{item_id}`

Get a single purchase order item.

##### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "Purchase order item found",
  "data": {
    "id": "e1f2a3b4-c5d6-4e5f-8a9b-0c1d2e3f4a5b",
    "purchase_order_id": "a1b2c3d4-e5f6-4a5b-8c9d-0e1f2a3b4c5d",
    "product_name": "Steel Rod 12mm",
    "quantity": 100,
    "packaging_size": 10,
    "unit_price": 50000,
    "vat": 5000,
    "total": 5005000,
    "created_by": "Budi Santoso",
    "created_at": "2026-07-01 10:00:00",
    "updated_by": null,
    "updated_at": null,
    "deleted_at": null
  }
}
```

##### Response `404 Not Found`

```json
{
  "status_code": 404,
  "status_message": "Purchase order item not found",
  "data": []
}
```

#### PUT `/api/v2/purchase-order/{id}/items/{item_id}`

Update a purchase order item. Only send the fields you want to change.

##### Request body (`application/json`)

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| product_name | string | No | Cannot be empty if provided |
| quantity | number | No | — |
| packaging_size | number | No | — |
| unit_price | number | No | — |
| vat | number | No | — |
| total | number | No | — |

##### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "Purchase order item updated successfully",
  "data": []
}
```

##### Response `400 Bad Request`

```json
{
  "status_code": 400,
  "status_message": "No fields provided for update",
  "data": []
}
```

##### Response `404 Not Found`

```json
{
  "status_code": 404,
  "status_message": "Purchase order item not found",
  "data": []
}
```

#### DELETE `/api/v2/purchase-order/{id}/items/{item_id}`

Soft-deletes the purchase order item (sets `deleted_at`) — it will no longer appear in list/detail responses.

##### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "Purchase order item deleted successfully",
  "data": []
}
```

##### Response `404 Not Found`

```json
{
  "status_code": 404,
  "status_message": "Purchase order item not found",
  "data": []
}
```

---

## Error responses (all endpoints)

| Code | When |
|------|------|
| 400  | Validation failed — missing or invalid field |
| 401  | Missing or expired Bearer token |
| 404  | Resource not found |
| 405  | HTTP method not allowed on this path |
| 409  | Duplicate — resource already exists |
| 500  | Internal server error |

---

## Notes

- `shipment_method`, when provided, must be one of: `FOB`, `CIF`, `EXW`, `CFR`, `CIP`, `DAP`, `DDP`, `FCA`.
- Header + items creation is wrapped in a single database transaction — either the purchase order and all its items are created together, or nothing is saved.
- The list endpoint (`GET /api/v2/purchase-order`) does not include the nested `items` array; only the detail endpoint (`GET /api/v2/purchase-order/{id}`) does. The create response only returns `purchase_order_id`.
- Approve/reject/revise write an `audit_log` row with action `approved`/`rejected`/`revised`; create/update/delete write `created`/`updated`/`deleted` audit_log rows. Query this history via `GET /api/v2/audit-log?module=purchase_order&reference_id={id}` — see the `audit-log` module doc.
- `approve` sets `approved_by` and `approved_at`; `reject` and `revise` do not.
- **`status_id` is no longer a client-supplied field on any endpoint.** It is resolved server-side by matching `purchase_status.status_name`: `POST` sets it to `"Draft"`, `PATCH .../approve` sets it to `"Approved"`, `PATCH .../reject` sets it to `"Rejected"`, `PATCH .../revise` sets it back to `"Draft"`. `PUT` (general update) cannot change `status_id` at all — status transitions only happen via `approve`/`reject`/`revise`. This removes the previous requirement for the frontend to know/send a `status_id` UUID, and the correctness risk that came with it (`purchase_status.id` is a UUID generated independently per environment — the same status name has a different `id` in dev vs. production).
- `revise` only succeeds when the purchase order's current status is `Rejected`; any other status returns `400`.
- **`created_by`, `updated_by`, and `approved_by` are now resolved to the acting user's full name** (`"First Last"`, joined from the core user directory), on every endpoint that returns a purchase order or a purchase order item — list, detail, and items. Previously these fields held the raw user ID; there is no separate `*_id` field for them, the resolved name **is** the value. `updated_by`/`approved_by` are `null` until the record has actually been updated/approved; `created_by` can be `null` only if the creating user has since been deleted.
- **List and detail responses now also resolve reference IDs to their display names**, alongside the existing `*_id` field (both are returned): `supplier_id` → `supplier_name`, `status_id` → `status_name`, `term_id` → `term_name`, `payment_method_id` → `method_name`, `origin_id` → `origin_name`, `type_id` → `type_name`, `currency_id` → `currency_code` + `currency_name`, `ppn_type_id` → `ppn_name`, `shipment_period_id` → `period_name`. All are `LEFT JOIN`ed, so the resolved field is `null` if the referenced master record is missing or was deleted; the `*_id` field is unaffected either way.
- **`shipment_period_id` is a coarse ETA estimate** (e.g. "Early July"), not an exact date — it references `GET /api/v2/shipment-period`, a fixed global list of 36 values (`Early`/`Mid`/`End` × each month). This is distinct from `etd_date`/`eta_date` (exact dates, filled in later as the shipment actually progresses) and from `shipment_method` (the Incoterm, e.g. `CIF`).
- **`GET .../generate-number` requires `type_id`** because the number format is per purchase type, not global (unlike `sales-order`'s single-format `generate-number`). It reads `purchase_type.number_format`/`sequence_digits`, not a hardcoded pattern — see the endpoint doc above and `purchase-type.md` for how to configure a type's format.
- **`POST` (create) and `PATCH .../approve`/`.../reject` now trigger notifications** — in-app + WhatsApp to the users holding `notification.purchase_order.approver` on create, and to the order's creator on approve/reject. This is a side effect only; it does not change this endpoint's own request/response shape. See `notification.md`.
- **`GET .../export` reuses the legacy v1 Word templates** (`v2/purchase/purchase-order/templates/template.docx` for Import, `local_template.docx` for Local), rendered via `PhpOffice\PhpWord\TemplateProcessor` with its macro delimiters reconfigured to the templates' original `{placeholder}` syntax (PhpWord's own default is `${placeholder}`). Since `purchase_type` is now a free-form, per-company table rather than two fixed system types, template selection matches on `type_name` containing `"import"`/`"local"` (case-insensitive) rather than a hardcoded type ID; a type that matches neither returns `400`.
- **`settings/shipping-marks-default` is not a purchase order record** — it is stored in the generic per-company `company_setting` key/value table (same mechanism `notification-settings`'s `working-days` endpoint uses), under the key `purchase_order.shipping_marks_default`. It has no `id` of its own and does not appear in `GET /api/v2/purchase-order` or any purchase order's detail response. `PUT` updates write an `audit_log` row (`module: company_setting`, `reference_id: purchase_order.shipping_marks_default`, action `updated`).

- **`GET .../export` template per company** — the bundled `.docx` templates carry PT Venken's letterhead, signer, invoice-under and delivery address, so they are used only when `app_company.company_name` contains "venken". Any other company gets a generic `PhpWord` document (company name/address header, all items, delivery address = company address for Local).

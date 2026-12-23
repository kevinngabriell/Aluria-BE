# Aluria Schema Addendum — v65: idempotency_key (BE-CORE-16 / BE-HLP-01)

Closes BE-CORE-16 (and BE-HLP-01, MED-21) in `CODE_REVIEW_2026-12-22.md`.

Adds one table used by the `Idempotency-Key` header on authenticated POST requests
(`helpers/idempotency.php`, `beginIdempotentRequest()` / `completeIdempotentRequest()`).
The per-user throttle does not need a table: it uses `CORE_SCHEMA.rate_limit_counter` from v63.

The table is additive. No existing rows change.

## Step 1: create the table

Replace `<APP_SCHEMA>` with the Aluria app schema of the target environment (`aluria_dev` in dev,
the production value of `APP_SCHEMA` in `.env` in prod).

```sql
CREATE TABLE IF NOT EXISTS `<APP_SCHEMA>`.`idempotency_key` (
  `user_id`          VARCHAR(64)   NOT NULL,
  `idempotency_key`  VARCHAR(128)  NOT NULL,
  `request_hash`     CHAR(64)      NOT NULL,
  `response_code`    SMALLINT UNSIGNED NULL,       -- NULL = reserved, request still running
  `response_message` VARCHAR(1000) NULL,
  `response_data`    MEDIUMTEXT    NULL,
  `created_at`       DATETIME      NOT NULL,
  PRIMARY KEY (`user_id`, `idempotency_key`),
  KEY `idx_idempotency_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
```

## Deploy order

1. v63 must already be applied (`rate_limit_counter`). Without it the per-user throttle fails open
   (logged to the PHP error log as `[rate_limit] counter unavailable`), so the API keeps working.
2. Apply step 1.
3. Deploy the backend code.

Without step 1, requests that send `Idempotency-Key` get 503. Requests without the header are not
affected.

## Behaviour

- **Opt-in.** Only POST requests that send `Idempotency-Key` (8-128 chars: letters, digits, `. _ : -`)
  are affected. Clients that do not send it behave as before.
- **Scope:** authenticated routes only (the guard runs in `requireAuth()`). Keys are per user.
- **Retry with the same key and body:** the stored response is returned with `Idempotent-Replayed: true`.
- **Same key, different body:** 422.
- **Same key while the first request is still running:** 409. Retry after a moment.
- **First request failed with 5xx or crashed:** the key is released and the retry runs again.
- **TTL:** 24 hours. Expired rows are ignored and pruned now and then.
- **Body hash:** SHA-256 of the raw body. Multipart bodies are not visible in `php://input`, so for
  them only the key and user are compared.

## Throttle (no migration, uses v63)

| Scope | Limit | Routes |
|---|---|---|
| `api:user:{id}` | 300 requests / minute | every authenticated request |
| `api-heavy:user:{id}` | 60 requests / minute | dashboard, analytics, search, the 7 report modules, any route with an `export` segment |

Limits are constants in `helpers/rate_limit.php` (`API_RATE_LIMIT_PER_MINUTE`,
`API_HEAVY_RATE_LIMIT_PER_MINUTE`). Change them there after watching real traffic.

## Verification

- `php -l` on `helpers/rate_limit.php`, `general.php`, `helpers/error_handler.php`, `index.php`.
- After deploy: send a POST create twice with the same `Idempotency-Key` and the same body. The second
  response must have the same body and the header `Idempotent-Replayed: true`, and only one row must
  exist in the target table.
- Send the same key with a different body. Expect 422.
- Send 61 dashboard requests in one minute as one user. The 61st must return 429.

# SumoPod Webhook Forwarding Guide — Movira → Aluria

This document explains two related but separate things Movira does for SumoPod payments it owns the URL for:

1. **Server-to-server webhook** (§1–8): Movira forwards Aluria's payment events to **Aluria (v2)**, so Aluria can activate the company's subscription.
2. **Browser return** (§9): after paying (or cancelling) on SumoPod's hosted page, the buyer's own browser is redirected to Movira's `GET /pay/redirect`, which sends it on to the right app's frontend — resolving both *which app* and *which environment (dev/prod)* from the URL the buyer was already on.

It is derived from `v2/subscription/webhook.php`, `v2/subscription/index.php`, `v2/helpers/sumopod.php` and `v2/helpers/subscription.php` on the Aluria side, and `src/Controller/WebhookController.php` + `config/routes.php` in `movira_api`. If that code changes, re-derive this doc from source rather than hand-editing it out of sync.

Related: [v39_subscription_payment_schema.md](migrations/v39_subscription_payment_schema.md) (tables, permission, packages), [SHARED_AUTH_MOVIRA_CORE_GUIDE.md](SHARED_AUTH_MOVIRA_CORE_GUIDE.md) (shared `movira_core_dev`).

---

> **Implemented** in `movira_api` as `POST /webhooks/sumopod` (`WebhookController`, `SvixSignature`). Set `SUMOPOD_WEBHOOK_SECRET` and `ALURIA_WEBHOOK_URL` in Movira's `.env`; point SumoPod's webhook at `https://<movira-api>/webhooks/sumopod`.

## 1. Why forwarding is needed

- SumoPod allows **one webhook URL per project** (Settings → Webhook). That URL points at Movira.
- Aluria creates its payments through the same SumoPod project (`POST /api/v1/payments`, see `createSumoPodPayment()`), so Movira receives **every** event for that project — Aluria's and its own.
- Activation logic (mark payment completed, create/extend `app_subscription`, sync `app_company.expired_at`) lives in Aluria, next to the `subscription_payment` table. Movira should not duplicate it; it forwards.

## 2. Flow

```
SumoPod ──POST (svix-* headers + JSON)──▶ Movira webhook
                                           │ 1. verify svix signature (shared whsec_ secret)
                                           │ 2. parse JSON only to read data.order_id
                                           │ 3. order_id starts with "ALU-SUB-" ?
                                           │      no  → Movira's own handling
                                           │      yes ↓
                                           ▼
                        POST {ALURIA}/api/v2/subscription/webhook
                        (SAME raw body bytes + SAME 3 svix-* headers)
                                           │
                        Aluria re-verifies signature, dedupes by svix-id,
                        activates subscription, replies { status_code, ... }
                                           │
Movira returns Aluria's HTTP status ◀──────┘   (non-2xx ⇒ SumoPod retries)
```

## 3. Identifying Aluria events

Aluria generates `order_id` as `'ALU-SUB-' . strtoupper(bin2hex(random_bytes(10)))` (e.g. `ALU-SUB-6AD36A5AE5CAE0F1B2C3`, 28 characters). Do not assume a fixed length beyond the prefix. That prefix is the **only** routing key — route on `data.order_id` starting with `ALU-SUB-`.

Events carrying no `data.order_id` (e.g. `payment.test`) cannot be attributed. Movira should answer those itself with `200`; Aluria also answers `payment.test` with `200` if it is forwarded.

Events Aluria acts on: `payment.completed`, `payment.failed`, `payment.expired`. `payment.test` is acknowledged; any other event type is acknowledged and ignored (`200`).

## 4. Forwarding contract (what Movira must do exactly)

| Requirement | Detail |
|---|---|
| **Method / URL** | `POST` to Aluria's `/api/v2/subscription/webhook`. Behind the nginx `/venken-api/` location the public path is `/venken-api/v2/subscription/webhook` (the router pads it back to `api/v2/...`). Use the per-environment Aluria base URL. |
| **Body** | The **raw request bytes, unmodified**. Never `json_decode` → `json_encode` before forwarding: a single changed whitespace character breaks the HMAC (SumoPod's docs say the same). Read the body once (`php://input`), keep the string, forward that string. |
| **Headers** | Forward `svix-id`, `svix-timestamp`, `svix-signature` **unchanged**. Also send `Content-Type: application/json`. Aluria reads them as `HTTP_SVIX_ID`, `HTTP_SVIX_TIMESTAMP`, `HTTP_SVIX_SIGNATURE`. |
| **No JWT** | The endpoint is intentionally public (no `Authorization` header). Authenticity is the Svix signature. |
| **Forward immediately** | Aluria rejects timestamps older/newer than **300 seconds** from now. Do not queue forwards for later; retry only within that window (SumoPod re-sends with a fresh signature anyway). |
| **Timeout** | SumoPod requires a `2xx` within **10 seconds**. Use a forward timeout of ~8s. |
| **Secret** | The same `whsec_...` secret must be configured in Movira (`SUMOPOD_WEBHOOK_SECRET` or equivalent) **and** Aluria (`SUMOPOD_WEBHOOK_SECRET` in `v2/.env`). Movira's own verification is recommended (don't forward unsigned junk), but Aluria always re-verifies independently. |

## 5. Return codes — what Movira should answer to SumoPod

Movira should **pass Aluria's HTTP status through** (and may pass the JSON body through too). Everything Aluria returns uses the standard shape `{ "status_code", "status_message", "data" }`.

| Aluria status | `status_message` | Meaning | Movira → SumoPod |
|---|---|---|---|
| `200` | `Test event received` | `payment.test` | `200` |
| `200` | `Event ignored` | Unsupported event type, or no `order_id` | `200` |
| `200` | `Event already processed` | Same `svix-id` seen before (retry) | `200` |
| `200` | `Unknown order, ignored` | `order_id` has no `subscription_payment` row | `200` |
| `200` | `Payment already completed` / `failed` / `expired` | Payment no longer pending | `200` |
| `200` | `Payment marked failed` / `expired` | `payment.failed` / `payment.expired` applied | `200` |
| `200` | `Payment completed and subscription activated` | Success | `200` |
| `401` | `Invalid signature` | Bad/missing signature, secret mismatch, or timestamp outside ±300s | `401` (SumoPod retries). Persistent 401s ⇒ secrets differ between Movira and Aluria. |
| `400` | `Invalid JSON body` | Body not valid JSON | `400` |
| `405` | `Method Not Allowed` | Not a `POST` | — (indicates a Movira bug) |
| `409` | `Amount mismatch` | `payment.completed` amount ≠ the amount Aluria requested. **Subscription is NOT activated.** | pass `409`. SumoPod will keep retrying and it will keep failing — **alert a human**, do not suppress. |
| `500` | `Webhook is not configured` | `SUMOPOD_WEBHOOK_SECRET` empty in Aluria's `.env` | `500` (retry after fix) |
| `500` | `Webhook processing failed` | DB/transaction error; everything rolled back | `500` (SumoPod retries; safe because nothing was committed) |

**Network error / timeout reaching Aluria** → Movira must answer non-2xx (e.g. `502`/`504`) so SumoPod retries. Never answer `200` unless Aluria answered `2xx`.

### Idempotency & retries

- Aluria dedupes on `svix-id` (`payment_webhook_event` primary key) **inside the same DB transaction** as the activation. A processing failure rolls the dedupe row back, so a retry is processed normally; a successful delivery replayed is a harmless `200 Event already processed`.
- Therefore Movira may retry forwards freely (within the 300s timestamp window) and SumoPod's retries are safe. Movira does **not** need its own dedupe for Aluria events.

## 6. Reference sketch (PHP)

A sketch only — adapt to Movira's own conventions. The two things that matter are: keep `$raw_body` untouched, and map Aluria's status back to SumoPod.

```php
<?php
$raw_body  = file_get_contents('php://input');
$svix_id   = $_SERVER['HTTP_SVIX_ID']        ?? '';
$svix_ts   = $_SERVER['HTTP_SVIX_TIMESTAMP'] ?? '';
$svix_sig  = $_SERVER['HTTP_SVIX_SIGNATURE'] ?? '';

// 1. verify with the shared whsec_ secret (Svix algorithm, same as SumoPod's PHP sample)
// if (!verifyWebhookSignature(...)) { http_response_code(401); exit; }

// 2. parse ONLY to read the routing key — never forward this decoded copy
$event    = json_decode($raw_body, true);
$order_id = (string)($event['data']['order_id'] ?? '');

if (str_starts_with($order_id, 'ALU-SUB-')) {
    $ch = curl_init(ALURIA_BASE_URL . '/api/v2/subscription/webhook');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $raw_body,           // raw bytes, unchanged
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'svix-id: '        . $svix_id,
            'svix-timestamp: ' . $svix_ts,
            'svix-signature: ' . $svix_sig,
        ],
    ]);
    $response  = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    http_response_code($http_code >= 200 && $http_code < 300 ? $http_code : ($http_code ?: 502));
    header('Content-Type: application/json');
    echo $response ?: json_encode(['error' => 'Aluria unreachable']);
    exit;
}

// ...Movira's own event handling for every other order_id prefix...
```

## 7. Setup checklist

- [ ] SumoPod → Settings → Webhook: URL = Movira's webhook endpoint; save; copy the generated signing secret (`whsec_...`). Use **Live** and **Sandbox** pairs separately.
- [ ] Put the **same** `whsec_...` secret in Movira and in Aluria `v2/.env` (`SUMOPOD_WEBHOOK_SECRET`). Aluria currently has it **empty** → its endpoint returns `500 Webhook is not configured` until set.
- [ ] Aluria `v2/.env` also needs `SUMOPOD_API_KEY` (already set on dev). Use the key of the same SumoPod project/mode whose webhook points at Movira.
- [ ] Movira needs the Aluria base URL per environment, and Aluria must be reachable from Movira's server (dev Aluria sits on Tailscale `100.98.160.119`'s network — confirm reachability from wherever Movira runs).
- [ ] Prod: the two `aluria.*` tables from the v39 migration must exist first (see that doc's PROD section — **not yet applied**).
- [ ] Assign the `subscription.manage` permission to a role in Aluria (otherwise checkout returns 403 and no payments will ever be created).
- [ ] Set `ALURIA_FRONTEND_URL` (and `AGENTRA_FRONTEND_URL`, `DEFAULT_PAY_REDIRECT_URL`) in **each** `movira_api` environment's `.env` — dev's point at the dev frontend, prod's at prod. Without it the buyer is stuck on a generic `200 Payment received`/`Payment cancelled` after paying (see §9).
- [ ] Set `SUMOPOD_SUCCESS_URL` / `SUMOPOD_CANCEL_URL` in **Aluria's** `v2/.env` to that environment's `movira_api` `/api/v2/pay/redirect` endpoint (same base path as the webhook, `/api/v2/webhooks/sumopod` — movira_api's own prefix stripping expects the full `api/v2/...` path; nginx must forward it unstripped, see the 2026-12 incident note in §9) with `?status=success` / `?status=cancel` (e.g. `https://dev.getmovira.com/api/v2/pay/redirect?status=success`) — **not** a direct Aluria frontend URL.

## 8. Testing

1. **SumoPod "Save & Test"** sends `payment.test` to Movira → Movira should answer `200`.
2. **Forward path, signed manually** — send a signed `payment.completed` to Aluria with a real pending `order_id` (created via `POST /api/v2/subscription/checkout`). Signing (same as SumoPod's Svix scheme): `base64(HMAC_SHA256(base64decode(secret without "whsec_"), "{svix-id}.{svix-timestamp}.{raw_body}"))`, header value `v1,<signature>`.
3. **Expected Aluria results** for a correct signed `payment.completed` whose `data.amount` equals the requested amount:
   - `200 Payment completed and subscription activated`
   - `subscription_payment.status = 'completed'`, core `app_subscription` row `active`/`paid`, `current_period_end` = +1 month (or +1 year), `app_company.expired_at` = period end 23:59:59.
   - Replaying the same `svix-id` → `200 Event already processed`.
   - Wrong `data.amount` → `409 Amount mismatch` and the payment stays `pending`.
   - Altered body or secret → `401 Invalid signature`.
4. **Negative path through Movira**: stop Aluria (or block the route) and confirm Movira returns a non-2xx so SumoPod marks the delivery failed and can resend it from the Webhooks tab.

## 9. Browser return (`GET /api/v2/pay/redirect`)

> **Public path note (2026-12):** movira_api's own routing (`config/routes.php`, `src/Http/Request.php`) expects the full `api/v2/...` path to arrive at PHP intact — it does its own prefix stripping and does not rely on nginx stripping `/api`. An nginx `proxy_pass http://127.0.0.1:9000/;` (trailing slash) was stripping `/api/` before forwarding, which made *every* `/api/*` route — not just this one — 404 with a generic gateway shape (`{"code":404,...}`, distinguishable from movira_api's own `Response::notFound()`, which always uses a string `error.code` like `"ERR_COMMON_002"`). Fixed by dropping the trailing slash (`proxy_pass http://127.0.0.1:9000;`) in the nginx vhost. If `/api/v2/...` routes ever 404 with that generic shape again, check this first before assuming a code/route bug.

This is independent of the webhook above — it's the buyer's own browser, not a signed server call, and there is no Svix signature to verify. Nothing here can activate a subscription; it only decides where to send the buyer's browser after SumoPod's hosted payment page.

**Why it goes through Movira at all:** SumoPod's `success_return_url` / `cancel_return_url` are set once per payment (`createSumoPodPayment()` payload), but there's nothing stopping each app or environment from using a different literal URL — so this hop isn't strictly required by a SumoPod platform limit the way the webhook's one-URL-per-project is. It's used anyway so routing stays in one place (same `order_id`-prefix table the webhook already uses) instead of being duplicated per app, and so the *environment* resolves automatically: dev Aluria talks to a dev `movira_api`, prod Aluria to prod `movira_api`, and each instance's own `.env` points at its own frontend.

```
Buyer's browser ──(after paying)──▶ Movira GET /api/v2/pay/redirect?status=success&order_id=ALU-SUB-...
                                       │ order_id starts with "ALU-SUB-"?
                                       │   yes → 302 to ALURIA_FRONTEND_URL?status=success&order_id=...
                                       │   AGT-SUB- → AGENTRA_FRONTEND_URL, same way
                                       │   no match / target env empty → DEFAULT_PAY_REDIRECT_URL,
                                       │     else a generic "Payment received/cancelled" 200
                                       ▼
                        Aluria/Agentra frontend's own success or cancel page
```

- **Aluria side**: `helpers/subscription.php`'s `startSubscriptionPayment()` sets `success_return_url` / `cancel_return_url` to `SUMOPOD_SUCCESS_URL` / `SUMOPOD_CANCEL_URL` (Movira's `/api/v2/pay/redirect?status=success` / `?status=cancel`) with `order_id` and `payment_id` appended by `appendPaymentQueryToRedirectUrl()` — never a direct Aluria frontend URL.
- **Movira side**: `WebhookController::payRedirect()` reads `order_id` + `status` from the query string to pick a target (same prefix table as the webhook: `FRONTEND_TARGETS`, `ALU-SUB-` → `ALURIA_FRONTEND_URL`, `AGT-SUB-` → `AGENTRA_FRONTEND_URL`), then issues a `302 Location` to `{that app's frontend URL}` with **every** incoming query param forwarded as-is (plus `status` normalized to `success`/`cancel`) — so `order_id`, `payment_id`, or anything an app adds later all survive without Movira needing to know their names. Unmatched prefix or unconfigured target URL → `DEFAULT_PAY_REDIRECT_URL` if set, else a plain `200 Payment received`/`Payment cancelled`.
- This is a **separate** env setup from the webhook's `ALURIA_WEBHOOK_URL` / `AGENTRA_WEBHOOK_URL`: `ALURIA_FRONTEND_URL` points at a page in the app's UI (`https://aluria.getmovira.com/subscription/return`, VenkenReact's `SubscriptionReturn` page), not at an API endpoint.
- `SubscriptionReturn` bounces straight into `/settings/subscription` (through `/login?redirect=...` first if the session was lost in the tab SumoPod's QR page opened in), which already loads `latest_payment` on mount. The webhook is what actually activates the subscription and can race the browser redirect, or fail independently — so nothing here trusts `status=success` as proof of payment; it only reflects what SumoPod's hosted page did.
- `DEFAULT_PAY_REDIRECT_URL` (Movira frontend, `~/movira`, `src/app/pay/status`) is a generic, app-agnostic fallback — it doesn't know or claim which app was paid for, just acknowledges the browser return.

## 10. Things Movira should know

- A user's JWT carries `days_remaining` from login time. After activation the company page / Aluria shows the new period only after the user logs in again (or the token refreshes).
- Paid subscriptions are **not** written to core `app_invoice` / `app_payment` (the core portal owns invoice numbering and `unique_code` matching). If Movira's company page lists invoices, Aluria subscription payments will not appear there — they live in `aluria_dev.subscription_payment` (`aluria.subscription_payment` in prod). Open decision.
- Enterprise is sales-assisted ("Hubungi sales") and is not part of this flow.

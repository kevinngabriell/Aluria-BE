# Aluria Schema Addendum — v61: session revocation (`token_version`) for JWT auth (BE-CORE-05)

Closes `CODE_REVIEW_2026-12-22.md` BE-CORE-05. JWTs were valid until `exp` (10 hours),
even after suspension, role change, company deactivation, or password reset. There was
no logout and no way to revoke a token.

This addendum adds one column to `CORE_SCHEMA.app_user`. It is additive and backward
compatible:

- `token_version INT UNSIGNED NOT NULL DEFAULT 0`. Existing rows get 0. Other apps on
  `movira_core` that do not select or write this column are unaffected.

## Schema

```sql
ALTER TABLE `movira_core_dev`.`app_user`
  ADD COLUMN `token_version` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `updated_at`;
```

Replace `movira_core_dev` with `CORE_SCHEMA` for the target environment (`movira_core`
in production). Run once per environment. MySQL 8 has no `ADD COLUMN IF NOT EXISTS`,
so check `information_schema.COLUMNS` first if you need to re-run.

## Deploy order (required)

1. Apply the `ALTER TABLE` above. The code now selects `u.token_version` in
   `login.php`, `sso-callback.php` and `helpers/auth_state.php`. Without the column,
   login and every authenticated request fail with a SQL error.
2. Deploy the backend code.

Existing tokens have no `tv` claim, which is treated as 0. They stay valid until the
user's `token_version` is bumped (reset password or logout-all). Nobody is logged out
by the deploy itself.

## Behaviour after this change

Every `requireAuth()` call and every WebSocket `auth` message now loads the user's state
from `app_user` JOIN `app_company` (one primary-key lookup). The token is rejected with
401 when any of these hold:

- `account_status` is not `verified` (covers suspended, disabled, pending, waiting_payment)
- `app_company.status` is `inactive`
- the token's `tv` claim does not match `app_user.token_version`

`app_role_id`, `company_id` and `position_id` are taken from the DB, not the token. A role
change or a move between positions applies on the next request.

`token_version` is bumped by:

- `POST /api/v2/account/reset-password` (in the same transaction as the password change)
- `POST /api/v2/account/logout` (logout from all devices)

## Not in this addendum (decisions and follow-ups)

- **Access TTL stays at 10 hours.** Lowering it to 15–60 minutes needs a refresh-token
  flow in the FE. Without one, users are logged out every 15–60 minutes. The DB check
  above already closes the gap for suspension and role changes. Shortening the TTL is a
  separate, FE-coordinated change.
- **Single-device logout** is not supported. Tokens are stateless, so the only
  revocation granularity is per user.
- **Authenticated change-password** (BE-CORE-09) is not added here.
- **Dead refresh code** (`JWT::encodeRefresh`, `REFRESH_TTL`) is removed. The
  `allowRefresh` branch in `JWT::decode()` is still there and unused.
- **Frontend wiring**: the FE should call `POST /api/v2/account/logout` on logout and
  treat 401 "Session is no longer valid" as a forced logout. This is tracked as FE-CORE-03.

## Code

- `v2/helpers/auth_state.php` (new): `fetchAuthState()`, `isAuthStateValid()`,
  `revokeUserSessions()`.
- `v2/general.php`: `requireAuth()` checks the session state and overrides
  `app_role_id`, `company_id`, `position_id` from the DB.
- `v2/helpers/jwt.php`: `encodeRefresh()` and `REFRESH_TTL` removed.
- `v2/auth/login.php`, `v2/auth/sso-callback.php`: tokens carry `tv`.
- `v2/auth/reset-password.php`: bumps `token_version` with the password change.
- `v2/auth/logout.php` (new): `POST /api/v2/account/logout`, revokes all tokens for the caller.
- `v2/index.php`: route `account/logout`.
- `v2/notification/ws-server.php`: WebSocket auth uses the same rules as `requireAuth()`.
- `tests/auth_state_test.php` (new): `php tests/auth_state_test.php`. Unit check for the
  validity rules. The SQL paths are only covered by the checklist below.

## Verification checklist

- [ ] Migration applied on the target environment; `SHOW COLUMNS FROM app_user LIKE 'token_version'` returns one row.
- [ ] Login returns a token. Decoding the payload shows `"tv": 0`.
- [ ] Authenticated request with that token returns 200.
- [ ] Set `account_status = 'suspended'` for the test user. The same token returns 401 on the next request.
- [ ] Reset the password for the test user. The old token returns 401 "Session is no longer valid".
- [ ] `POST /account/logout` with a valid token returns 200. Reusing that token returns 401.
- [ ] Change `app_role_id` for the test user. The next request reflects the new role's permissions without a new login.
- [ ] WebSocket: connect with a token, then revoke it. A fresh `auth` message returns `auth:error`.

# Aluria Schema Addendum — v63: atomic rate limit and unique account email (BE-CORE-08)

Closes BE-CORE-08 in `CODE_REVIEW_2026-12-22.md`.

Before this change, the auth limits were check-then-act: the rate limit counted rows in `log`
that were written only after the request finished, `attempt_count` was read before it was
incremented, and the OTP was marked used without checking `used_at`. A burst of parallel
requests passed all of these checks at once, so it could make 1000 guesses instead of 5, or
register the same OTP twice.

This addendum adds:

1. `CORE_SCHEMA.rate_limit_counter`, a fixed-window counter used by `consumeRateLimit()`.
2. A unique index on `CORE_SCHEMA.app_user (app_id, email)`. The code now relies on it to reject
   parallel registrations with the same email (duplicate key 1062 becomes 409 REG_003).

Both changes are additive. No existing rows are modified.

## Step 1: pre-check for duplicate accounts (must return 0 rows)

The unique index fails if two accounts in the same app already share an email (case-insensitive,
per the `utf8mb4_general_ci` collation). Resolve any row returned here before step 3.

```sql
SELECT app_id, LOWER(email) AS email, COUNT(*) AS n
  FROM `movira_core_dev`.`app_user`
 WHERE email IS NOT NULL
 GROUP BY app_id, LOWER(email)
HAVING COUNT(*) > 1;
```

## Step 2: create the counter table

```sql
CREATE TABLE `movira_core_dev`.`rate_limit_counter` (
  `scope_key`    VARCHAR(191) NOT NULL,
  `window_start` INT UNSIGNED NOT NULL,
  `cnt`          INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`scope_key`, `window_start`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
```

## Step 3: add the unique index

```sql
ALTER TABLE `movira_core_dev`.`app_user`
  ADD UNIQUE INDEX `uq_app_user_app_email` (`app_id`, `email`);
```

Replace `movira_core_dev` with `CORE_SCHEMA` for the target environment (`movira_core` in
production). Run once per environment. Check `SHOW INDEX FROM app_user` first if you re-run.

## Deploy order (required)

1. Run step 1. If it returns rows, resolve them and stop.
2. Apply steps 2 and 3.
3. Deploy the backend code.

Deploying the code before step 2 makes every register, register-owner and reset-password request
fail with a SQL error (`rate_limit_counter` does not exist). Deploying before step 3 is safe, but
the parallel-registration guarantee does not apply until step 3 is in place.

## Behaviour after this change

- **Rate limits (`register`, `register-owner`, `reset-password`):** every request is counted when
  it reaches the limit check, before any work. Limits are unchanged: 10 per IP and 3 per email per
  hour for register, 10 per IP per hour for reset-password. The counter is per fixed window, so a
  limit can reset up to one window early.
- **OTP attempts:** every guess counts against `attempt_count` before the hash is compared
  (`hash_equals`). The 5th attempt is the last one allowed, correct or not.
- **OTP consumption:** `used_at` is set with `WHERE used_at IS NULL`. If `affected_rows` is not 1,
  the transaction is rolled back and the request gets 400 REG_004 or PWD_002. The password is not
  changed and no account is created.

## Not in this addendum

- `login.php`, `send-otp.php`, `forgot-password.php` and `subscription/public.php` still use the
  legacy `checkRateLimitByIP` / `checkRateLimitByEmail` helpers. These helpers count `log` rows and
  are still racy. `login` counts failed attempts only, so a counter that increments before work
  would lock out successful logins. It needs its own design, so it is a follow-up.

## Verification checklist

- [ ] Step 1 returns 0 rows.
- [ ] `SHOW INDEX FROM app_user WHERE Key_name = 'uq_app_user_app_email'` returns 2 rows.
- [ ] Send 20 parallel `POST /auth/reset-password` with a wrong OTP, from one IP. The IP limit is 10/hour, so at most 10 reach the OTP check. Of those, at most 5 get 400 PWD_002 and the rest get 429 PWD_003. `attempt_count` ends at 5, never higher.
- [ ] Send 3 parallel `POST /auth/register` with the same correct OTP and the same email. The email limit is 3/hour, so all 3 reach the OTP check. Exactly one returns 201; the others return 400 REG_004 or 409 REG_003.
- [ ] Send 4 sequential `POST /auth/register` requests for the same email within an hour, each with valid format and a different OTP. The 4th returns 429 RATE_003.

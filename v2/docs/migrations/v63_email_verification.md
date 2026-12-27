# Aluria Schema Addendum — v63: email verification before login, trial and payment (BE-CORE-06)

Closes the email part of `CODE_REVIEW_2026-12-22.md` BE-CORE-06. Before this change, an email
address was never proven. Anyone could sign up with a victim's address, get a free trial on it,
and block the real owner from registering. v62 bound the OTP to a phone. This addendum requires
proof of the email as well.

## Schema

```sql
ALTER TABLE `movira_core_dev`.`app_user`
  ADD COLUMN `email_verified_at` DATETIME NULL AFTER `email`,
  ADD COLUMN `signup_service_id` VARCHAR(64) NULL AFTER `email_verified_at`;

-- Accounts that already exist were created before this check. Mark them verified so nobody is locked out.
UPDATE `movira_core_dev`.`app_user`
   SET `email_verified_at` = `created_at`
 WHERE `app_id` = '<APP_ID>' AND `email_verified_at` IS NULL;
```

Replace `movira_core_dev` with `CORE_SCHEMA` for the target environment (`movira_core` in
production) and `<APP_ID>` with the Aluria app id. The `UPDATE` only touches this app. Run the
`ALTER` once, check `information_schema.COLUMNS` before any re-run (MySQL 8 has no
`ADD COLUMN IF NOT EXISTS`), and run the `UPDATE` right after it.

Verification codes reuse `otp_codes` with `purpose = 'verify_email'`. No new table is needed.

## Deploy order (required)

1. Apply the `ALTER TABLE` and the backfill `UPDATE` (v62 must already be applied).
2. Set the SMTP variables in the server `.env`: `SMTP_HOST`, `SMTP_PORT` (465), `SMTP_USER`,
   `SMTP_PASS`, `SMTP_FROM_EMAIL`, `SMTP_FROM_NAME`. Same variables as Raki.
3. Run `composer install --no-dev` on the server so `vendor/phpmailer` exists. `helpers/mailer.php`
   fails to load without it.
4. Deploy the backend code.

Without step 1, login and register fail with SQL errors. Without step 2 or 3, verification codes
are not delivered, and new accounts stay blocked until the user uses resend. Nothing else breaks.

## Behaviour after this change

- `POST /account/register` and `POST /account/register-owner` create the account as before, then
  email a 6-digit code (valid 10 minutes). Register-owner no longer starts the trial or the
  payment in the same request. It stores the chosen package in `signup_service_id` and returns
  `email_verification_required: true`.
- `POST /account/verify-email` `{email, otp_code}` marks the email verified. For a Business Owner
  who signed up with a trial package, the trial starts in the same transaction as the verification.
  For a paid package, the payment link is created afterwards. The OTP is single-use
  (`markOtpUsed`) and attempt-limited (`consumeOtpAttempt`). Wrong codes are logged and rate-limited
  (`verify_email_failed`).
- `POST /account/resend-email-verification` `{email}` always returns the same generic 200, whether
  or not the account exists. At most 3 codes per email per hour, 10 requests per IP per hour.
- `POST /account/login`, `POST /account/sso-callback` and `POST /subscription/owner-checkout` return
  403 `EMAIL_001` while `email_verified_at` is NULL. Owner checkout is included because an
  unverified owner is in `waiting_payment` and could otherwise start a payment.

## Not in this addendum

- **Frontend.** The sign-up screen needs a code-entry step after register, and login needs to
  handle `EMAIL_001` with a resend button. Until the FE does this, new users are stuck at login
  with the "verify your email" message.
- **Password reset** (`forgot-password` / `reset-password`) still sends its code to the phone on
  file. It does not check the email. This is a different entry point, not a sign-up path.
- **Mailbox ownership after the fact.** An account verified by the backfill is trusted as before.

## Verification checklist

- [ ] `SHOW COLUMNS FROM app_user LIKE 'email_verified_at'` and `... 'signup_service_id'` return one row each.
- [ ] Existing account: login still works (backfill ran).
- [ ] New employee: register returns 201 with `email_sent: true`. Login before verify returns 403 `EMAIL_001`.
- [ ] `verify-email` with the emailed code returns 200. Login then works (or returns the pending-approval message).
- [ ] Wrong code three times, then `verify-email` returns 429 `EMAIL_003`.
- [ ] New owner with a trial package: register returns no `trial`. `verify-email` returns `trial` and the account is `verified`.
- [ ] New owner with a paid package: `verify-email` returns a `payment` link. `owner-checkout` before verify returns 403.
- [ ] `resend-email-verification` on an unknown email returns the same 200 body as on a real one.
- [ ] `php tests/email_verification_test.php` passes.

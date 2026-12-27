# Aluria Schema Addendum — v62: bind registration OTP to the phone it was sent to (BE-CORE-06)

Closes the phone-binding part of `CODE_REVIEW_2026-12-22.md` BE-CORE-06.

Before this change, `send-otp` sent the code to a phone chosen by the requester, but stored only
the email in `otp_codes.identifier`. `register` and `register-owner` matched on email alone and
saved whatever phone the body carried, so the number that received the code was never tied to
the account.

This addendum adds one nullable column to `CORE_SCHEMA.otp_codes`. It is additive:

- `channel_target VARCHAR(20) NULL`: the normalized phone (`08…`) the register OTP was sent to.
  Rows created before this change keep NULL and can no longer be matched. They expire within
  10 minutes, so this only affects codes that were already issued at deploy time.

## Schema

```sql
ALTER TABLE `movira_core_dev`.`otp_codes`
  ADD COLUMN `channel_target` VARCHAR(20) NULL AFTER `identifier`,
  ADD INDEX `idx_otp_channel_purpose` (`channel_target`, `purpose`, `created_at`);
```

Replace `movira_core_dev` with `CORE_SCHEMA` for the target environment (`movira_core` in
production). Run once per environment. MySQL 8 has no `ADD COLUMN IF NOT EXISTS`, so check
`information_schema.COLUMNS` first if you need to re-run.

## Deploy order (required)

1. Apply the `ALTER TABLE` above. `send-otp.php` now inserts `channel_target`, so without the
   column every OTP request fails with a SQL error.
2. Deploy the backend code.

## Behaviour after this change

- `send-otp`: the phone is normalized (`+62 812…`, `62812…`, `0812…` all become `0812…`). The
  code is stored with that phone and sent to it. New limit: at most 3 register codes per phone
  per hour, counted from `otp_codes`. This applies on top of the existing per-IP and per-email
  limits, so rotating emails or IPs no longer multiplies the WhatsApp messages to one number.
- `register` and `register-owner`: the OTP lookup requires `identifier = email` AND
  `channel_target = normalized phone`. The phone saved in `app_user` is the normalized one.
  A code sent to one number cannot be redeemed with a different number.

## Not in this addendum (open decision)

- **Email ownership is still not verified.** An attacker who controls a phone can request a code
  for a victim's email, receive it on their own phone, and register with that email. This
  change proves only that the registrant controls the phone. It does not prove the email
  belongs to them. Fixing that needs an email delivery channel (none exists in this repo yet)
  and a decision on whether owner trials wait for email verification.
- Reset-password OTP (`forgot-password` / `reset-password`) is not bound to a phone here. It already
  sends to the phone on file, but its match still uses the email only (see BE-CORE-08).

## Verification checklist

- [ ] `SHOW COLUMNS FROM otp_codes LIKE 'channel_target'` returns one row.
- [ ] `send-otp` with `+62812…` followed by `register` with `0812…` (same number, same email) returns 201.
- [ ] `send-otp` for email A with phone X, then `register` for email A with phone Y returns 400 REG_004.
- [ ] Fourth `send-otp` to the same phone within an hour (different email each time) returns 429 RATE_003.
- [ ] `register-owner` follows the same two rules.

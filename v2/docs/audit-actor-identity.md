# Actor identity in audit columns

Written for: backend engineers adding endpoints, audit columns, or log writes. (BE-CORE-33)

## One identity for the actor

| Where | Value | Notes |
|---|---|---|
| JWT `user_id` | `app_user.user_id` | The identity. |
| JWT `sub` | same as `user_id` | Standard subject claim. Set in `JWT::encode()` (`v2/helpers/jwt.php`) when missing. |
| JWT `username` / `email` | the email | Display only. Not an identity. |
| DB `*_by` columns (`created_by`, `updated_by`, `action_by`, `app_user_id`, ...) | `app_user.user_id` | Always the user id, never the email. |
| `log.actor_username`, `log_request.username` | the email | Log tables only. `login_failed` has no user id, so the email is the only value there. |
| `log_request.user_id` | `app_user.user_id` | Added in v68. NULL for rows before that. |

## How to read the actor in code

Use the helper from `v2/general.php`:

```php
$authUser = requireAuth();
$actorId  = currentActorId($authUser); // ?string, the app_user.user_id
```

Do not read `$authUser['user_id']` or `$authUser['sub']` directly, and do not use `username` as an actor. Tokens issued before the `sub` claim existed have only `user_id`; the helper falls back to it, so they behave the same.

## Request log

`log_request` also stores `user_id` (added by `docs/migrations/v68_log_request_user_id.md`). Match a request
to a person by `user_id`; `username` (email) is kept for readability. Rows written before v68 have NULL `user_id`.

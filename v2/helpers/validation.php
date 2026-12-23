<?php
// Field rules shared by the auth endpoints (BE-CORE-28). Each function answers yes/no; the
// caller owns the client-facing message, so the wording stays with the endpoint.

/** Person name: 2-100 letters, spaces or hyphens. */
function validatePersonName(string $value): bool {
    return preg_match('/^[a-zA-Z\s\-]{2,100}$/', $value) === 1;
}

/** Email: valid format and at most 50 characters (the column limit). */
function validateEmailAddress(string $value): bool {
    return filter_var($value, FILTER_VALIDATE_EMAIL) !== false && strlen($value) <= 50;
}

/** Indonesian mobile number before normalization: prefix 08 or +62, then 8-13 digits. */
function validateIndonesianPhone(string $value): bool {
    return preg_match('/^(\+62|08)[0-9]{8,13}$/', $value) === 1;
}

/** OTP code: exactly 6 digits. */
function validateOtpCode(string $value): bool {
    return preg_match('/^[0-9]{6}$/', $value) === 1;
}

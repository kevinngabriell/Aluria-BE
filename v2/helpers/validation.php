<?php
// Field rules shared by the auth endpoints (BE-CORE-28). Each function answers yes/no; the
// caller owns the client-facing message, so the wording stays with the endpoint.

/**
 * Person name (D14): 1-100 characters of Unicode letters and marks, spaces, dots, apostrophes
 * (straight or curly), commas and hyphens. Used by register, register-owner and profile.
 * Mirrored in the FE (shared validation); keep both in step.
 */
function validatePersonName(string $value): bool {
    return preg_match("/^[\\p{L}\\p{M}\\s.'\u{2019},\\-]{1,100}$/u", $value) === 1;
}

/**
 * Last name is optional (D14). An empty value is accepted; a filled one must pass validatePersonName().
 */
function validateOptionalPersonName(string $value): bool {
    return trim($value) === '' || validatePersonName($value);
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

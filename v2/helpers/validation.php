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

/**
 * Phone number before normalization. Two forms:
 * - Indonesian: 08 or +62, then 8-13 national digits (the national part starts with 8).
 * - International: + and a country code (never +62), 9-16 digits in total: a 1-3 digit country code plus 8-13 national digits.
 * Without a country table the backend cannot split the international part, so only the total length is checked.
 */
function validatePhoneNumber(string $value): bool {
    $value = trim($value);
    if (preg_match('/^(\+62|0)8[0-9]{7,12}$/', $value) === 1) {
        return true;
    }
    return preg_match('/^\+(?!62)[1-9][0-9]{8,15}$/', $value) === 1;
}

/** OTP code: exactly 6 digits. */
function validateOtpCode(string $value): bool {
    return preg_match('/^[0-9]{6}$/', $value) === 1;
}

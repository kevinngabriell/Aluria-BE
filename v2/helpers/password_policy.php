<?php
// Password policy following NIST SP 800-63B (section 5.1.1.2):
//  - minimum length 12 characters (above the 8 the standard allows, since this is a single-factor
//    password login on a system holding business data),
//  - no composition rules (no forced upper/lower/digit/symbol),
//  - the maximum is 72 bytes (bcrypt hashes only the first 72 bytes; longer input is rejected, not cut),
//  - rejected if on a common-password list or in a known breach (HIBP, k-anonymity),
//  - rejected if it contains the user's name or email local part.
// Rules are enforced here. The FE check (Aluria-FE/src/main/utils/passwordPolicy.js) is UX only.

const PASSWORD_POLICY_MIN_CHARS = 12;
const PASSWORD_POLICY_MAX_BYTES = 72;

// Used only when common_passwords.txt is missing.
const PASSWORD_POLICY_FALLBACK_COMMON = [
    'password', 'password1', 'password123', '12345678', '123456789',
    '1234567890', 'qwerty123', 'iloveyou', 'admin123', 'welcome1',
    'monkey123', 'dragon123', 'master123', 'sunshine1', 'princess1',
    'letmein1', 'football', 'baseball', 'basketball', 'superman1',
];

function commonPasswordSet(): array {
    static $set = null;
    if ($set !== null) {
        return $set;
    }
    $set  = [];
    $file = __DIR__ . '/common_passwords.txt';
    $entries = file_exists($file)
        ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
        : PASSWORD_POLICY_FALLBACK_COMMON;
    foreach ($entries as $entry) {
        $set[strtolower(trim($entry))] = true;
    }
    return $set;
}

function isCommonPassword(string $password): bool {
    $set   = commonPasswordSet();
    $lower = strtolower($password);
    if (isset($set[$lower])) {
        return true;
    }
    // A common word with a digit or symbol suffix ("Password1!", "football2026") is the same guess.
    $base = rtrim($lower, '0123456789!@#$%^&*()-_=+[]{};\':",.<>?/\\|`~');
    return $base !== '' && isset($set[$base]);
}

// True if the HIBP range response (lines of "SUFFIX:COUNT") lists the given suffix with a count above 0.
// Padding lines from Add-Padding have count 0 and are ignored.
function breachRangeContains(string $body, string $suffix): bool {
    $suffix = strtoupper($suffix);
    foreach (preg_split('/\r?\n/', $body) as $line) {
        $parts = explode(':', trim($line));
        if (strtoupper($parts[0] ?? '') === $suffix && (int)($parts[1] ?? 0) > 0) {
            return true;
        }
    }
    return false;
}

// Have I Been Pwned "Pwned Passwords" range API. Only the first 5 hex chars of the SHA-1 leave the server.
// Fails open: if the service is down or slow, the check is skipped and logged, so sign-in and reset
// are not blocked by an outside service. The common-password list still applies. Set
// PASSWORD_BREACH_CHECK to false to disable (tests, air-gapped environments).
function isBreachedPassword(string $password): bool {
    if (defined('PASSWORD_BREACH_CHECK') && PASSWORD_BREACH_CHECK === false) {
        return false;
    }
    $sha1   = strtoupper(sha1($password));
    $prefix = substr($sha1, 0, 5);
    $suffix = substr($sha1, 5);

    $ch = curl_init('https://api.pwnedpasswords.com/range/' . $prefix);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT        => 3,
        CURLOPT_HTTPHEADER     => ['Add-Padding: true', 'User-Agent: aluria-api'],
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($body === false || $code !== 200) {
        error_log('password breach check skipped: HIBP returned ' . $code);
        return false;
    }
    return breachRangeContains((string)$body, $suffix);
}

const PASSWORD_BREACHED_MESSAGE = 'This password has appeared in a known data breach. Please choose a different password.';

// $check_breach = false (R2-BE-43): skips the outside HIBP call. A caller that rate-limits first runs
// isBreachedPassword() itself after the limit, so a flood of requests cannot hold PHP-FPM workers on HIBP.
function validatePasswordPolicy(string $password, string $first_name, string $last_name, string $email, bool $check_breach = true): ?string {
    if (strlen($password) > PASSWORD_POLICY_MAX_BYTES) {
        return 'Password must be at most ' . PASSWORD_POLICY_MAX_BYTES . ' bytes.';
    }
    if (mb_strlen($password, 'UTF-8') < PASSWORD_POLICY_MIN_CHARS) {
        return 'Password must be at least ' . PASSWORD_POLICY_MIN_CHARS . ' characters.';
    }
    if (isCommonPassword($password)) {
        return 'Password is too common. Please choose a more unique password.';
    }
    if ($check_breach && isBreachedPassword($password)) {
        return PASSWORD_BREACHED_MESSAGE;
    }
    if ($first_name !== '' && stripos($password, $first_name) !== false) {
        return 'Password must not contain your name or email address.';
    }
    if ($last_name !== '' && stripos($password, $last_name) !== false) {
        return 'Password must not contain your name or email address.';
    }
    $email_local = explode('@', $email)[0] ?? '';
    if ($email_local !== '' && stripos($password, $email_local) !== false) {
        return 'Password must not contain your name or email address.';
    }
    return null;
}

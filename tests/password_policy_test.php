<?php
/**
 * Password policy (NIST SP 800-63B, see v2/helpers/password_policy.php).
 *  - minimum 12 characters, no composition rules,
 *  - maximum 72 bytes (no silent bcrypt truncation),
 *  - common-password list also catches a digit/symbol suffix ("Password1234!"),
 *  - HIBP range response parsing (offline; the live call is not made here).
 *
 * Run: php tests/password_policy_test.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Keep the test offline. The live HIBP call is checked by hand, see the BE-CORE-32 notes.
define('PASSWORD_BREACH_CHECK', false);

require dirname(__DIR__) . '/v2/helpers/password_policy.php';

$failures = 0;
$passes   = 0;

function check(string $name, bool $ok, string $detail = ''): void {
    global $failures, $passes;
    if ($ok) {
        $passes++;
        echo "ok    $name\n";
    } else {
        $failures++;
        echo "FAIL  $name" . ($detail !== '' ? ": $detail" : '') . "\n";
    }
}

// Names and email are chosen so none of them appears inside the test passwords.
function policy(string $password): ?string {
    return validatePasswordPolicy($password, 'Quinn', 'Harrow', 'qh.user@example.test');
}

const TOO_COMMON = 'Password is too common. Please choose a more unique password.';

// Accepted: 12+ characters, not on the list, no composition needed.
check('12-character passphrase accepted', policy('vX7-plume-harbor') === null, var_export(policy('vX7-plume-harbor'), true));
check('lowercase-only phrase accepted (no composition rule)', policy('sunny meadow river') === null, var_export(policy('sunny meadow river'), true));
check('strong random password accepted', policy('k9#Lq2vRm8tZ') === null, var_export(policy('k9#Lq2vRm8tZ'), true));

// Minimum length counts characters: 11 is too short, 12 is the floor.
check('11 characters rejected', policy('abcdefghijk') === 'Password must be at least 12 characters.', var_export(policy('abcdefghijk'), true));
check('12 characters accepted at the floor', policy('abcdefghijkl') === null, var_export(policy('abcdefghijkl'), true));

// Maximum is 72 bytes. The boundary is allowed, one more byte is rejected with a clear message.
$p72 = str_repeat('a', 36) . str_repeat('B', 36);
check('72-byte password accepted', strlen($p72) === 72 && policy($p72) === null, var_export(policy($p72), true));
$p73 = str_repeat('a', 36) . str_repeat('B', 37);
check('73-byte password rejected', policy($p73) === 'Password must be at most 72 bytes.', var_export(policy($p73), true));

// Multibyte: 37 x "é" is 37 characters but 74 bytes, so it is rejected on bytes.
$multi = str_repeat('é', 37);
check('multibyte input counted in bytes', policy($multi) === 'Password must be at most 72 bytes.', var_export(policy($multi), true));

// Common words, including with a digit/symbol suffix that used to pass.
check('"Password1234!" rejected as common', policy('Password1234!') === TOO_COMMON, var_export(policy('Password1234!'), true));
check('"football2026!" rejected as common', policy('football2026!') === TOO_COMMON, var_export(policy('football2026!'), true));
check('list lookup is case-insensitive', isCommonPassword('PASSWORD123') === true);
check('unlisted passphrase is not common', isCommonPassword('vX7-plume-harbor') === false);

// Name and email context still apply.
check('password containing first name rejected', policy('quinn-is-here-2026') === 'Password must not contain your name or email address.', var_export(policy('quinn-is-here-2026'), true));
check('password containing email local part rejected', policy('qh.user-passphrase') === 'Password must not contain your name or email address.', var_export(policy('qh.user-passphrase'), true));

// Breach check is skipped when disabled.
check('breach check off returns false', isBreachedPassword('password') === false);

// HIBP range parsing. "password" has SHA-1 5BAA61E4C9B93F3F0682250B6CF8331B7EE68FD8.
$suffixPassword = '1E4C9B93F3F0682250B6CF8331B7EE68FD8';
$body = "0018A45C4D1DEF81644B54AB7F969B88D65:1\r\n"
      . "$suffixPassword:3861493\r\n"
      . "00000000000000000000000000000000000:0\r\n";
check('breached suffix found in range response', breachRangeContains($body, $suffixPassword) === true);
check('suffix match is case-insensitive', breachRangeContains($body, strtolower($suffixPassword)) === true);
check('unlisted suffix not found', breachRangeContains($body, 'FFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFF') === false);
check('zero-count padding line is not a breach', breachRangeContains($body, '00000000000000000000000000000000000') === false);

echo "\n$passes passed, $failures failed\n";
exit($failures > 0 ? 1 : 0);

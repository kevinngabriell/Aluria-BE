<?php
// Unit check for isPhoneChanged() in helpers/account_security.php (BE-CORE-09).
// Run: php tests/account_security_test.php   (exit 0 = all passed)
// The DB and WhatsApp paths (issueOtp / verifyOtp / change-password endpoint) are covered by
// manual verification against a dev environment, not here.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/_env.php';
require_once __DIR__ . '/../helpers/account_security.php';

$failures = 0;
$total    = 0;

function check(string $name, bool $actual, bool $expected, int &$failures, int &$total): void {
    $total++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $name (expected " . var_export($expected, true) . ", got " . var_export($actual, true) . ")" . PHP_EOL;
    } else {
        echo "ok:   $name" . PHP_EOL;
    }
}

check('same number, same format',              isPhoneChanged('081234567890', '081234567890'), false, $failures, $total);
check('same number, +62 vs 08 format',         isPhoneChanged('081234567890', '+6281234567890'), false, $failures, $total);
check('stored +62, requested 08',              isPhoneChanged('+6281234567890', '081234567890'), false, $failures, $total);
check('different number',                      isPhoneChanged('081234567890', '081234567891'), true, $failures, $total);
check('different number, +62 format',          isPhoneChanged('081234567890', '+6287654321098'), true, $failures, $total);
check('no phone stored yet',                   isPhoneChanged(null, '081234567890'), true, $failures, $total);
check('empty stored phone',                    isPhoneChanged('', '081234567890'), true, $failures, $total);

echo PHP_EOL . ($total - $failures) . "/$total passed" . PHP_EOL;
exit($failures === 0 ? 0 : 1);

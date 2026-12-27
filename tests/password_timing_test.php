<?php
/**
 * Regression test for BE-CORE-22: unknown emails must go through the same bcrypt work as known
 * ones, so the login timing does not reveal registered emails.
 *
 * Run: php tests/password_timing_test.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/v2/helpers/password_timing.php';

$failures = 0;
$check = function (string $name, bool $ok) use (&$failures): void {
    echo ($ok ? 'PASS' : 'FAIL') . "  {$name}\n";
    if (!$ok) {
        $failures++;
    }
};

$info = password_get_info(DUMMY_BCRYPT_HASH);
$check('dummy hash is bcrypt', $info['algoName'] === 'bcrypt');
$check('dummy hash cost matches real passwords (12)', ($info['options']['cost'] ?? null) === 12);
$check('dummy hash never verifies a real password', password_verify('anything', DUMMY_BCRYPT_HASH) === false);

echo $failures === 0 ? "\nAll checks passed.\n" : "\n{$failures} check(s) failed.\n";
exit($failures === 0 ? 0 : 1);

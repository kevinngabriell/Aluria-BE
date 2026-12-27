<?php
// Unit check for the numeric SQL guard in helpers/sql_numeric.php (BE-TRX-01).
// Run: php tests/sql_numeric_test.php   (exit 0 = all passed)
// Only the pure predicate isSqlDecimal() is covered; sqlDecimal() exits via jsonResponse on failure.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../helpers/sql_numeric.php';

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

// Valid decimals
check('integer',                 isSqlDecimal('12'), true, $failures, $total);
check('decimal',                 isSqlDecimal('12.5'), true, $failures, $total);
check('numeric float value',     isSqlDecimal(0.125), true, $failures, $total);
check('negative allowed',        isSqlDecimal('-3.25'), true, $failures, $total);
check('negative rejected',       isSqlDecimal('-3', false), false, $failures, $total);
check('surrounding spaces',      isSqlDecimal(' 7 '), true, $failures, $total);

// Injection payloads from the review and common variants
check('comment payload',         isSqlDecimal('0 WHERE 1=1 -- '), false, $failures, $total);
check('subquery payload',        isSqlDecimal('(SELECT 1)'), false, $failures, $total);
check('subquery with comma',     isSqlDecimal('1, status_id=(SELECT 2)'), false, $failures, $total);
check('hex literal',             isSqlDecimal('0x417070726f766564'), false, $failures, $total);
check('double dash',             isSqlDecimal('1--1'), false, $failures, $total);
check('equals sign',             isSqlDecimal('1=1'), false, $failures, $total);
check('hash comment',            isSqlDecimal('1#x'), false, $failures, $total);
check('exponent',                isSqlDecimal('1e3'), false, $failures, $total);
check('plus sign',               isSqlDecimal('+1'), false, $failures, $total);
check('trailing dot',            isSqlDecimal('1.'), false, $failures, $total);
check('leading dot',             isSqlDecimal('.5'), false, $failures, $total);
check('empty string',            isSqlDecimal(''), false, $failures, $total);
check('null',                    isSqlDecimal(null), false, $failures, $total);
check('bool true',               isSqlDecimal(true), false, $failures, $total);
check('array',                   isSqlDecimal(['1']), false, $failures, $total);
check('too long',                isSqlDecimal(str_repeat('1', 41)), false, $failures, $total);

echo PHP_EOL . "$total checks, $failures failed" . PHP_EOL;
exit($failures === 0 ? 0 : 1);

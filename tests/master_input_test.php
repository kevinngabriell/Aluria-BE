<?php
/**
 * BE-MST-05 / BE-MST-06: validasi input master tanpa database.
 * Run: php tests/master_input_test.php   (exit 0 = all passed)
 *
 * jsonResponse() di sini diganti stub yang melempar exception, sehingga helper bisa diuji
 * tanpa keluar dari proses (respond() di produksi memanggil exit).
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/v2/helpers/sql_numeric.php';
require_once dirname(__DIR__) . '/v2/helpers/master_input.php';

class MasterInputRejected extends RuntimeException {}

function jsonResponse($code, $message, $data = []): void {
    throw new MasterInputRejected((string)$message, (int)$code);
}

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

/** Mengembalikan kode status jika dilempar, null jika fungsi selesai tanpa error. */
function rejectedCode(callable $fn): ?int {
    try {
        $fn();
        return null;
    } catch (MasterInputRejected $e) {
        return $e->getCode();
    }
}

// requireMasterInputObject: body harus objek, nilai tidak boleh array.
check('object body passes', rejectedCode(fn() => requireMasterInputObject(['a' => 'x'])) === null, true, $failures, $total);
check('array value rejected 422', rejectedCode(fn() => requireMasterInputObject(['a' => ['x']])) === 422, true, $failures, $total);
check('object value rejected 422', rejectedCode(fn() => requireMasterInputObject(['a' => (object)['x' => 1]])) === 422, true, $failures, $total);
check('scalar body rejected 400', rejectedCode(fn() => requireMasterInputObject('abc')) === 400, true, $failures, $total);

// masterDecimal: angka tanpa tanda minus, dikembalikan sebagai string.
check('decimal: plain kept as string', masterDecimal('12.50', 'f') === '12.50', true, $failures, $total);
check('decimal: float input converted', masterDecimal(0.5, 'f') === '0.5', true, $failures, $total);
check('decimal: surrounding spaces trimmed', masterDecimal(' 5 ', 'f') === '5', true, $failures, $total);
check('decimal: text rejected 422', rejectedCode(fn() => masterDecimal('abc', 'f')) === 422, true, $failures, $total);
check('decimal: empty rejected 422', rejectedCode(fn() => masterDecimal('', 'f')) === 422, true, $failures, $total);
check('decimal: negative rejected 422', rejectedCode(fn() => masterDecimal('-1', 'f')) === 422, true, $failures, $total);
check('decimal: exponent rejected 422', rejectedCode(fn() => masterDecimal('1e5', 'f')) === 422, true, $failures, $total);
check('decimal: array rejected 422', rejectedCode(fn() => masterDecimal(['1'], 'f')) === 422, true, $failures, $total);
check('decimal: bool rejected 422', rejectedCode(fn() => masterDecimal(true, 'f')) === 422, true, $failures, $total);
check('decimal: zero allowed with min 0', masterDecimal('0', 'f') === '0', true, $failures, $total);
check('decimal: below min 0.000001 rejected', rejectedCode(fn() => masterDecimal('0', 'f', '0.000001')) === 422, true, $failures, $total);
check('decimal: at min 0.000001 accepted', masterDecimal('0.000001', 'f', '0.000001') === '0.000001', true, $failures, $total);

// masterInt: bilangan bulat dengan batas.
check('int: int kept', masterInt(5, 'f') === 5, true, $failures, $total);
check('int: numeric string accepted', masterInt('12', 'f') === 12, true, $failures, $total);
check('int: negative rejected when min 0', rejectedCode(fn() => masterInt(-1, 'f', 0)) === 422, true, $failures, $total);
check('int: fraction rejected 422', rejectedCode(fn() => masterInt('1.5', 'f')) === 422, true, $failures, $total);
check('int: text rejected 422', rejectedCode(fn() => masterInt('abc', 'f')) === 422, true, $failures, $total);
check('int: bool rejected 422', rejectedCode(fn() => masterInt(true, 'f')) === 422, true, $failures, $total);
check('int: null rejected 422', rejectedCode(fn() => masterInt(null, 'f')) === 422, true, $failures, $total);
check('int: above default max rejected 422', rejectedCode(fn() => masterInt(3000000000, 'f')) === 422, true, $failures, $total);
check('int: above explicit max accepted', masterInt(3000000000, 'f', 0, PHP_INT_MAX) === 3000000000, true, $failures, $total);

echo PHP_EOL . ($total - $failures) . " passed, $failures failed" . PHP_EOL;
exit($failures === 0 ? 0 : 1);

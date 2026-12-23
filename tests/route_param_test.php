<?php
/**
 * Regression test for BE-CORE-27: module files read route segments through route_param() /
 * route_action() (helpers/route.php) instead of the implicit $parts / $action from index.php.
 *
 * Run: php tests/route_param_test.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/v2/helpers/route.php';

$failures = 0;
$passes   = 0;

$check = function (bool $ok, string $label) use (&$failures, &$passes): void {
    if ($ok) {
        $passes++;
    } else {
        $failures++;
        echo "FAIL: $label\n";
    }
};

// Same layout index.php builds for /api/v2/sales/sales-order/SO-1/items/7
Route::set(['api', 'v2', 'sales', 'sales-order', 'SO-1', 'items', '7']);

$check(route_param(2) === 'sales', 'module is segment 2');
$check(route_action() === 'sales-order', 'route_action() is segment 3');
$check(route_param(4) === 'SO-1', 'segment 4 read by route_param');
$check(route_param(5) === 'items', 'segment 5 read by route_param');
$check(route_param_or_null(6) === '7', 'route_param_or_null returns a present segment');

// Missing segments: '' for route_param, null for route_param_or_null.
Route::set(['api', 'v2', 'master']);
$check(route_action() === '', 'missing action is empty string');
$check(route_param(4) === '', 'missing sub_action is empty string');
$check(route_param_or_null(4) === null, 'missing segment is null for route_param_or_null');

// Reset does not leak old segments.
Route::set(['api', 'v2', 'auth', 'login']);
$check(route_action() === 'login' && route_param(4) === '', 'set() replaces previous segments');

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);

<?php
/**
 * Regression test for BE-CORE-26: jsonResponse(), authResponse() and errorResponse() all go
 * through respond() and share one body shape. error_code must be present on every failed response.
 *
 * Run: php tests/response_shape_test.php
 *
 * Each response helper calls exit(), so every scenario runs in a child PHP process (--probe mode).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// ---- Probe mode: runs one scenario and prints the raw response body. ----
if (($argv[1] ?? '') === '--probe') {
    $env      = $argv[2] ?? 'production';
    $scenario = $argv[3] ?? '';

    define('APP_ENV', $env);
    define('JWT_SECRET', str_repeat('t', 40));
    define('OTP_PEPPER', 'test-pepper-value');
    define('APP_ID', 'aluria-test');
    define('CORE_SCHEMA', 'movira_core_test');
    define('APP_SCHEMA', 'aluria_test');

    require dirname(__DIR__) . '/v2/helpers/error_handler.php';
    require_once dirname(__DIR__) . '/v2/helpers/auth_response.php';

    $GLOBALS['_request_id'] = 'test-request-id';

    switch ($scenario) {
        // jsonResponse() lives in general.php, which opens a DB connection on load, so the probe
        // calls respond() directly: jsonResponse() is a one-line pass-through to it.
        case 'json_ok':
            respond(200, 'OK', ['id' => 1]);
            break;
        case 'json_err':
            respond(422, 'Invalid input');
            break;
        case 'auth_err_explicit':
            authResponse(401, 'Invalid credentials', 'AUTH_001');
            break;
        case 'auth_err_default':
            authResponse(403, 'Forbidden');
            break;
        case 'auth_ok':
            authResponse(200, 'Logged in', null, ['token' => 'x']);
            break;
        case 'error_prod':
            errorResponse(500, 'Boom', ['exception' => ['message' => 'SQL secret'], 'sso_error_code' => 'ERR_SSO_005']);
            break;
        case 'error_dev':
            errorResponse(400, 'Bad', ['exception' => ['message' => 'detail']]);
            break;
    }
    exit;
}

// ---- Parent: run each scenario and check the shape. ----
$failures = 0;
$passes   = 0;

$run = function (string $env, string $scenario) use (&$failures, &$passes): ?array {
    // stdout carries only the JSON body. stderr is kept apart, because config.php can print
    // warnings there (e.g. the OTP_DEFAULT_CODE notice), and those must not break the JSON parse.
    $proc = proc_open([PHP_BINARY, __FILE__, '--probe', $env, $scenario], [
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($proc)) {
        $failures++;
        echo "FAIL [$scenario]: could not start probe process\n";
        return null;
    }
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);

    $body = json_decode((string)$out, true);
    if (!is_array($body)) {
        $failures++;
        echo "FAIL [$scenario]: not JSON: " . trim((string)$out) . "\n";
        if (trim((string)$err) !== '') {
            echo "  stderr: " . trim((string)$err) . "\n";
        }
        return null;
    }
    return $body;
};

$check = function (bool $ok, string $label) use (&$failures, &$passes): void {
    if ($ok) {
        $passes++;
    } else {
        $failures++;
        echo "FAIL: $label\n";
    }
};

$base_keys = ['status_code', 'status_message', 'data'];

// Success: no error_code, no error_id.
$b = $run('production', 'json_ok');
$check($b !== null && array_diff($base_keys, array_keys($b)) === [], 'json_ok has base keys');
$check(($b['status_code'] ?? null) === 200 && ($b['data']['id'] ?? null) === 1, 'json_ok values');
$check(!array_key_exists('error_code', $b ?? []) && !array_key_exists('error_id', $b ?? []), 'json_ok has no error fields');

// jsonResponse error: error_code is now present (was missing before BE-CORE-26).
$b = $run('production', 'json_err');
$check($b !== null && ($b['error_code'] ?? null) === 'ERR_VALIDATION', 'json_err error_code = ERR_VALIDATION (got ' . json_encode($b['error_code'] ?? null) . ')');
$check(($b['error_id'] ?? '') === 'test-request-id', 'json_err error_id equals request id');

// authResponse with explicit code keeps it.
$b = $run('production', 'auth_err_explicit');
$check($b !== null && ($b['error_code'] ?? null) === 'AUTH_001', 'auth_err_explicit keeps AUTH_001');

// authResponse without code falls back to the default code for its status.
$b = $run('production', 'auth_err_default');
$check($b !== null && ($b['error_code'] ?? null) === 'ERR_FORBIDDEN', 'auth_err_default = ERR_FORBIDDEN');

// authResponse success keeps data and has no error fields.
$b = $run('production', 'auth_ok');
$check($b !== null && ($b['data']['token'] ?? null) === 'x' && !isset($b['error_code']), 'auth_ok shape');

// errorResponse in production: data is [], only public detail keys leave the server.
$b = $run('production', 'error_prod');
$check($b !== null && $b['data'] === [], 'error_prod data is []');
$check($b !== null && ($b['error'] ?? null) === ['sso_error_code' => 'ERR_SSO_005'], 'error_prod only public detail keys');
$check($b !== null && !array_key_exists('debug', $b) && strpos((string)json_encode($b), 'SQL secret') === false, 'error_prod leaks nothing');
$check($b !== null && ($b['error_code'] ?? null) === 'ERR_INTERNAL', 'error_prod error_code = ERR_INTERNAL');

// errorResponse in development: details and debug are present.
$b = $run('development', 'error_dev');
$check($b !== null && isset($b['error'], $b['debug']), 'error_dev has error and debug');

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);

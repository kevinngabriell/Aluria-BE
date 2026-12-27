<?php
/**
 * Regression test for BE-CORE-03: exception details must not reach production clients.
 *
 * Run: php tests/error_response_test.php
 *
 * errorResponse() calls exit(), so each scenario runs in a child PHP process
 * with APP_ENV fixed (production or development) via the --probe mode below.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// ---- Probe mode: runs one scenario and prints the response body. ----
if (($argv[1] ?? '') === '--probe') {
    $env      = $argv[2] ?? 'production';
    $scenario = $argv[3] ?? '';

    // Define before config.php so the real .env cannot override the scenario.
    define('APP_ENV', $env);
    define('JWT_SECRET', str_repeat('t', 40));
    define('OTP_PEPPER', 'test-pepper-value');
    define('APP_ID', 'aluria-test');
    define('CORE_SCHEMA', 'movira_core_test');
    define('APP_SCHEMA', 'aluria_test');

    require dirname(__DIR__) . '/v2/helpers/error_handler.php';

    // initRequestLogger() is not run here (it would touch the DB on shutdown).
    $GLOBALS['_request_id'] = 'test-request-id';

    // Representative of what mysqli and the app throw in practice.
    $sql_error = new RuntimeException(
        "Duplicate entry 'someone@corp.example' for key 'uq_email' in /home/ubuntu/apps/erpAPI-v.1.0/v2/auth/login.php"
    );

    switch ($scenario) {
        case 'module':
            // Generic module catch, as used by handleModuleException() callers.
            handleModuleException($sql_error, 'auth');
            break;

        case 'sso':
            // SSO failure: FE reads sso_error_code; curl_error is internal.
            errorResponse(502, 'Identity provider failed.', [
                'sso_error_code'    => 'ERR_SSO_005',
                'sso_error_message' => 'upstream detail',
                'curl_error'        => 'Could not resolve host: internal.example',
            ]);
            break;

        case 'safe':
            // Payload used as `data` by jsonResponse()/authResponse() catch blocks.
            echo json_encode(safeErrorResponse($sql_error), JSON_UNESCAPED_SLASHES);
            exit(0);

        default:
            fwrite(STDERR, "unknown scenario: $scenario\n");
            exit(2);
    }
    exit(0);
}

// ---- Runner mode ----
function runProbe(string $env, string $scenario): array {
    $cmd = [PHP_BINARY, __FILE__, '--probe', $env, $scenario];
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException("could not start probe: $scenario/$env");
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);
    return [$stdout, $stderr, $exit];
}

$failures = 0;
$passes   = 0;

// --- default APP_ENV must be production when unset ---
if (!file_exists(dirname(__DIR__) . '/v2/.env')) {
    // config.php reads $_ENV, which CLI leaves empty unless variables_order includes E (as on the server).
    $cmd = [PHP_BINARY, '-d', 'variables_order=EGPCS', '-r', 'require $argv[1]; echo APP_ENV;', dirname(__DIR__) . '/v2/config.php'];
    $proc = proc_open(
        array_merge(['env', '-i', 'PATH=' . getenv('PATH'), 'JWT_SECRET=' . str_repeat('t', 40), 'JWT_SECRET_V2=' . str_repeat('u', 40), 'OTP_PEPPER=test-pepper-value', 'APP_ID=aluria-test', 'CORE_SCHEMA=movira_core_test', 'APP_SCHEMA=aluria_test'], $cmd),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    $default_env = is_resource($proc) ? trim(stream_get_contents($pipes[1])) : '';
    if (is_resource($proc)) { fclose($pipes[1]); fclose($pipes[2]); proc_close($proc); }
    check('default APP_ENV (unset) is production', $default_env === 'production', "got: '$default_env'");
} else {
    echo "SKIP  default APP_ENV check (v2/.env present; cannot isolate the environment)\n";
}

function check(string $name, bool $ok, string $detail = ''): void {
    global $failures, $passes;
    if ($ok) {
        $passes++;
        echo "PASS  $name\n";
    } else {
        $failures++;
        echo "FAIL  $name" . ($detail !== '' ? "\n      $detail" : '') . "\n";
    }
}

/** Strings that must never appear in a production response body. */
$leak_markers = ['uq_email', 'Duplicate entry', 'someone@corp.example', '/home/ubuntu', 'error_handler.php', 'curl_error', 'Could not resolve'];

// --- production ---
[$out, $err, $exit] = runProbe('production', 'module');
check('production module: probe exits cleanly', $exit === 0, "exit=$exit stderr=$err");
$body = json_decode($out, true);
check('production module: body is JSON', is_array($body), "raw=$out");
check('production module: has error_id', ($body['error_id'] ?? null) === 'test-request-id', $out);
check('production module: no `error` key', is_array($body) && !array_key_exists('error', $body));
check('production module: no `debug` key', is_array($body) && !array_key_exists('debug', $body));
check('production module: no `exception` key anywhere', strpos($out, '"exception"') === false);
check('production module: `data` is empty', is_array($body) && $body['data'] === []);
foreach ($leak_markers as $marker) {
    check("production module: body does not contain \"$marker\"", strpos($out, $marker) === false, $out);
}

[$out, $err, $exit] = runProbe('production', 'sso');
$body = json_decode($out, true);
check('production sso: sso_error_code is kept for FE', ($body['error']['sso_error_code'] ?? null) === 'ERR_SSO_005', $out);
check('production sso: curl_error dropped', strpos($out, 'curl_error') === false && strpos($out, 'Could not resolve') === false, $out);
check('production sso: upstream sso_error_message dropped', strpos($out, 'upstream detail') === false, $out);
check('production sso: exactly one key in `error`', is_array($body['error'] ?? null) && count($body['error']) === 1, $out);

[$out, $err, $exit] = runProbe('production', 'safe');
check('production safeErrorResponse: returns empty array', trim($out) === '[]', "raw=$out");

// --- development (guard against over-gating) ---
[$out, $err, $exit] = runProbe('development', 'module');
$body = json_decode($out, true);
check('development module: `error` present', isset($body['error']['exception']['message']), $out);
check('development module: `debug` present', isset($body['debug']['class']), $out);

[$out, $err, $exit] = runProbe('development', 'sso');
$body = json_decode($out, true);
check('development sso: curl_error visible', ($body['error']['curl_error'] ?? null) === 'Could not resolve host: internal.example', $out);

[$out, $err, $exit] = runProbe('development', 'safe');
$payload = json_decode($out, true);
check('development safeErrorResponse: exception details present', isset($payload['exception']['message']), "raw=$out");

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);

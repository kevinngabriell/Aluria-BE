<?php
// Minimal .env parser (BE-CORE-31). Supports: KEY=value, spaces around '=', an optional 'export ' prefix,
// full-line and inline comments (" # note"), and quoted values with the closing quote ignored after it.
// Lines without '=' are skipped. Double quotes accept \" and \\; single quotes are literal.
function loadEnv(string $path): void {
    if (!file_exists($path)) return;

    foreach (file($path, FILE_IGNORE_NEW_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) continue;
        if (str_starts_with($line, 'export ')) $line = ltrim(substr($line, 7));

        $eq = strpos($line, '=');
        if ($eq === false) continue;

        $key = trim(substr($line, 0, $eq));
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) continue;

        $value = parseEnvValue(substr($line, $eq + 1));
        if (!array_key_exists($key, $_ENV)) {
            $_ENV[$key] = $value;
            putenv("$key=$value");
        }
    }
}

function parseEnvValue(string $raw): string {
    $raw   = trim($raw);
    $quote = $raw[0] ?? '';

    if ($quote === '"' || $quote === "'") {
        $value = '';
        $len   = strlen($raw);
        for ($i = 1; $i < $len; $i++) {
            $ch = $raw[$i];
            if ($quote === '"' && $ch === '\\' && $i + 1 < $len && ($raw[$i + 1] === '"' || $raw[$i + 1] === '\\')) {
                $value .= $raw[++$i];
                continue;
            }
            if ($ch === $quote) return $value;
            $value .= $ch;
        }
        return $value; // unterminated quote: keep the rest as-is
    }

    // Unquoted: an inline comment starts at whitespace followed by '#'. "KEY=a#b" keeps the '#'.
    if (preg_match('/\s#/', $raw, $m, PREG_OFFSET_CAPTURE)) {
        $raw = substr($raw, 0, $m[0][1]);
    }
    return trim($raw);
}

loadEnv(__DIR__ . '/.env');

date_default_timezone_set('Asia/Jakarta');

// Fail safe: an unset APP_ENV means production (no error details, no debug output).
// Local setups opt in by setting APP_ENV=development (see v2/.env.example).
if (!defined('APP_ENV'))     define('APP_ENV',     getenv('APP_ENV') ?: ($_ENV['APP_ENV'] ?? 'production'));

// OTP_DEFAULT_CODE is ignored in production (see helpers/otp.php); warn so a leftover dev value is noticed.
if (APP_ENV === 'production' && trim((string)($_ENV['OTP_DEFAULT_CODE'] ?? getenv('OTP_DEFAULT_CODE') ?: '')) !== '') {
    error_log('WARNING: OTP_DEFAULT_CODE is set in a production environment and is ignored. Remove it from .env.');
}
// Fail fast (BE-CORE-31). These have no safe default: an empty APP_ID runs every query with app_id = ''
// and reports "user not found", and a silent 'movira_core_dev' fallback in production points at the wrong schema.
// Same pattern as JWT_SECRET_V2 below. Skipped for a name whose constant a test or caller already defined.
// DB_USER is checked in getConn() (connection/db.php), where it is used.
foreach (['APP_ID', 'CORE_SCHEMA', 'APP_SCHEMA'] as $required_env) {
    if (defined($required_env)) continue;
    if (trim((string)($_ENV[$required_env] ?? '')) === '') {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode([
            'status_code'    => 500,
            'status_message' => "$required_env must be configured in .env",
            'data'           => []
        ]);
        exit;
    }
}

if (!defined('CORE_SCHEMA')) define('CORE_SCHEMA', $_ENV['CORE_SCHEMA']);
if (!defined('APP_SCHEMA'))  define('APP_SCHEMA',  $_ENV['APP_SCHEMA']);
if (!defined('APP_ID'))      define('APP_ID',      $_ENV['APP_ID']);

// Role given to every self-registered user (register.php). Must be an explicit role name, not
// "the oldest role" and not 'Business Owner' (BE-CORE-11). Registration fails closed if it is unset.
if (!defined('REGISTRATION_DEFAULT_ROLE_NAME')) define('REGISTRATION_DEFAULT_ROLE_NAME', $_ENV['REGISTRATION_DEFAULT_ROLE_NAME'] ?? '');

// Email (SMTP), same variables as Raki. Used for email verification codes (BE-CORE-06).
if (!defined('SMTP_HOST'))       define('SMTP_HOST',       $_ENV['SMTP_HOST']       ?? '');
if (!defined('SMTP_PORT'))       define('SMTP_PORT',       (int)($_ENV['SMTP_PORT'] ?? 465));
if (!defined('SMTP_USER'))       define('SMTP_USER',       $_ENV['SMTP_USER']       ?? '');
if (!defined('SMTP_PASS'))       define('SMTP_PASS',       $_ENV['SMTP_PASS']       ?? '');
if (!defined('SMTP_FROM_EMAIL')) define('SMTP_FROM_EMAIL', $_ENV['SMTP_FROM_EMAIL'] ?? '');
if (!defined('SMTP_FROM_NAME'))  define('SMTP_FROM_NAME',  $_ENV['SMTP_FROM_NAME']  ?? 'Aluria');

// BE-TRX-24 (segregation of duties): the user who created a purchase/sales/finance document cannot
// approve it. Set SOD_MAKER_CHECKER_ENABLED=false in .env only if a deployment is a single-user
// business where the owner must approve their own documents.
if (!defined('SOD_MAKER_CHECKER_ENABLED')) define('SOD_MAKER_CHECKER_ENABLED', filter_var($_ENV['SOD_MAKER_CHECKER_ENABLED'] ?? 'true', FILTER_VALIDATE_BOOLEAN));

// v2 has its own signing secret (JWT_SECRET_V2). It is not the legacy JWT_SECRET, so a
// leak of the legacy secret cannot forge v2 tokens, and the reverse holds too.
if (!defined('JWT_SECRET')) {
    $jwt_secret = $_ENV['JWT_SECRET_V2'] ?? getenv('JWT_SECRET_V2') ?: '';
    if ($jwt_secret === '' || strlen($jwt_secret) < 32) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode([
            'status_code'    => 500,
            'status_message' => 'JWT_SECRET_V2 must be configured with a minimum 32-character secret',
            'data'           => []
        ]);
        exit;
    }
    $legacy_secret = $_ENV['JWT_SECRET'] ?? getenv('JWT_SECRET') ?: '';
    if ($legacy_secret !== '' && hash_equals($legacy_secret, $jwt_secret)) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode([
            'status_code'    => 500,
            'status_message' => 'JWT_SECRET_V2 must differ from the legacy JWT_SECRET',
            'data'           => []
        ]);
        exit;
    }
    define('JWT_SECRET', $jwt_secret);
}

if (!defined('OTP_PEPPER')) {
    $otp_pepper = $_ENV['OTP_PEPPER'] ?? '';
    if ($otp_pepper === '' || $otp_pepper === 'fallback-pepper') {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode([
            'status_code'    => 500,
            'status_message' => 'OTP_PEPPER must be configured in .env',
            'data'           => []
        ]);
        exit;
    }
    define('OTP_PEPPER', $otp_pepper);
}

if (!defined('WAHA_BASE_URL')) define('WAHA_BASE_URL', $_ENV['WAHA_BASE_URL'] ?? '');
if (!defined('WAHA_SESSION'))  define('WAHA_SESSION',  $_ENV['WAHA_SESSION']  ?? '');
if (!defined('WAHA_API_KEY'))  define('WAHA_API_KEY',  $_ENV['WAHA_API_KEY']  ?? '');

if (!defined('WS_PORT'))          define('WS_PORT',          (int)($_ENV['WS_PORT'] ?? 9502));
if (!defined('WS_PUBLISH_PORT'))  define('WS_PUBLISH_PORT',  (int)($_ENV['WS_PUBLISH_PORT'] ?? 9503));
// Shared secret every publish line must carry (BE-NIT-14). Empty = publish disabled on both sides.
if (!defined('WS_PUBLISH_SECRET')) define('WS_PUBLISH_SECRET', trim((string)($_ENV['WS_PUBLISH_SECRET'] ?? '')));
if (!defined('APPROVAL_BASE_URL')) define('APPROVAL_BASE_URL', $_ENV['APPROVAL_BASE_URL'] ?? '');

if (!defined('SUMOPOD_BASE_URL'))       define('SUMOPOD_BASE_URL',       $_ENV['SUMOPOD_BASE_URL']       ?? 'https://api-pay.sumopod.com');
if (!defined('SUMOPOD_API_KEY'))        define('SUMOPOD_API_KEY',        $_ENV['SUMOPOD_API_KEY']        ?? '');
if (!defined('SUMOPOD_WEBHOOK_SECRET')) define('SUMOPOD_WEBHOOK_SECRET', $_ENV['SUMOPOD_WEBHOOK_SECRET'] ?? '');
if (!defined('SUMOPOD_SUCCESS_URL'))    define('SUMOPOD_SUCCESS_URL',    $_ENV['SUMOPOD_SUCCESS_URL']    ?? '');
if (!defined('SUMOPOD_CANCEL_URL'))     define('SUMOPOD_CANCEL_URL',     $_ENV['SUMOPOD_CANCEL_URL']     ?? '');

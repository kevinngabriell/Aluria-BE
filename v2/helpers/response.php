<?php
// Single JSON response writer (BE-CORE-26).
//
// Every endpoint answers with this shape:
//   status_code     int
//   status_message  string
//   data            mixed (array by convention)
//   error_code      string   only when the request failed (>= 400) or a code was given explicitly
//   error_id        string   only when the request failed (>= 400); equals the X-Request-ID header
//   ...$extra       e.g. `error` / `debug` from errorResponse() (development details, see error_handler.php)
//
// jsonResponse(), authResponse() and errorResponse() are thin wrappers over respond().
// Loaded by error_handler.php, so it is available wherever a response helper is.

/**
 * @param int         $code       HTTP status code.
 * @param string      $message    Human-readable status message.
 * @param mixed       $data       Payload for `data`.
 * @param string|null $error_code Explicit error code. When null and $code >= 400, falls back to the
 *                                request's outcome code (if set), then to defaultErrorCode($code).
 * @param array       $extra      Extra top-level keys merged into the body.
 */
/**
 * BE-NTF-03: respons yang dilempar, bukan dikirim, saat modul dipanggil langsung dari
 * notification/approvals.php. Error (bukan Exception) supaya catch (Exception) di modul tidak
 * menangkapnya. catch (Throwable) di jalur approval wajib meneruskannya.
 */
final class InternalResponseSignal extends Error {
    public function __construct(public int $status, public string $responseMessage, public $payload) {
        parent::__construct($responseMessage);
    }
}

function aluriaInternalCallActive(): bool {
    return !empty($GLOBALS['aluria_internal_call']);
}

function respond(int $code, string $message, $data = [], ?string $error_code = null, array $extra = []): void {
    if (aluriaInternalCallActive()) {
        throw new InternalResponseSignal($code, $message, $data ?? []);
    }
    if ($error_code === null && $code >= 400) {
        $error_code = $GLOBALS['_request_error_code'] ?? defaultErrorCode($code);
    }
    setRequestOutcome($code, $error_code, $code >= 400 ? $message : null);

    if (!headers_sent()) {
        http_response_code($code);
        header('X-Request-ID: ' . requestId());
    }

    $data = $data ?? [];
    $body = [
        'status_code'    => $code,
        'status_message' => $message,
        'data'           => $data,
    ];

    if ($error_code !== null) {
        $body['error_code'] = $error_code;
    }

    if ($code >= 400) {
        $body['error_id'] = requestId();
    }

    $body = array_merge($body, $extra);

    completeIdempotentRequest($code, $message, is_array($data) ? $data : []);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Runs $fn after the response has been sent to the client (PHP-FPM: fastcgi_finish_request()).
 * Used for slow side work such as sending an OTP over WhatsApp or SMTP, so the response time does
 * not depend on whether the account exists or on the mail server (R2-BE-43, R2-BE-44), and for the
 * request log write (R2-BE-47). Without FPM it simply runs at shutdown.
 */
function runAfterResponse(callable $fn): void {
    register_shutdown_function(static function () use ($fn): void {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        try {
            $fn();
        } catch (Throwable $e) {
            error_log('[after-response] ' . $e->getMessage());
        }
    });
}

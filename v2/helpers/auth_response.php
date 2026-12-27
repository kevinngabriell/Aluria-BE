<?php
require_once __DIR__ . '/../helpers/error_handler.php';

/**
 * @deprecated Thin wrapper over respond() (helpers/response.php). New code: call respond() directly.
 */
function authResponse(int $code, string $message, ?string $error_code = null, $data = []): void {
    respond($code, $message, $data, $error_code);
}

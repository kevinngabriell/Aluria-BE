<?php
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/auth_response.php';
require_once __DIR__ . '/../helpers/auth_log.php';
require_once __DIR__ . '/../helpers/auth_state.php';


// POST /api/v2/account/logout
// Signs out the current device by default (R2-BE-119): only this token's session (app_session.sid) is revoked.
// Body {"all_devices": true} (or ?all=1) signs out every device, as before. A token without a sid (issued
// before device sessions existed) is revoked for all devices, because its device cannot be told apart.
// The httpOnly token cookie is cleared in both cases (D12).
try {
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method !== 'POST') {
        methodNotAllowed(['POST']);
    }

    $payload = requireAuth();
    $conn    = getConn();
    $userId  = (string)$payload['user_id'];
    $email   = (string)($payload['email'] ?? '');
    $input   = json_decode(file_get_contents('php://input'), true) ?? [];
    $all     = !empty($input['all_devices']) || (($_GET['all'] ?? '') === '1');
    $sid     = isset($payload['sid']) && $payload['sid'] !== '' ? (string)$payload['sid'] : null;

    if ($all || $sid === null) {
        revokeUserSessions($conn, $userId);
        writeAuthLog($conn, 'logout_all', $userId, $email);
        $message = 'Logged out of all sessions.';
    } else {
        revokeOwnSession($conn, $userId, $sid);
        writeAuthLog($conn, 'logout', $userId, $email);
        $message = 'Logged out of this device.';
    }
    clearAuthCookie();

    authResponse(200, $message);

} catch (Exception $e) {
    authResponse(500, 'An unexpected error occurred. Please try again. Reference ID: ' . requestId(), null,
        safeErrorResponse($e)
    );
}

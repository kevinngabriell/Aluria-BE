<?php
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/auth_response.php';
require_once __DIR__ . '/../helpers/auth_log.php';
require_once __DIR__ . '/../helpers/auth_state.php';


// POST /api/v2/account/logout
// Revokes every token issued to the caller (logout from all devices).
// Tokens are stateless, so single-device logout is not supported. The client
// should still discard its own token; this call makes the server reject it too.
try {
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method !== 'POST') {
        methodNotAllowed(['POST']);
    }

    $payload = requireAuth();
    $conn    = getConn();
    $userId  = (string)$payload['user_id'];

    revokeUserSessions($conn, $userId);
    writeAuthLog($conn, 'logout_all', $userId, (string)($payload['email'] ?? ''));

    authResponse(200, 'Logged out of all sessions.');

} catch (Exception $e) {
    authResponse(500, 'An unexpected error occurred. Please try again. Reference ID: ' . requestId(), null,
        safeErrorResponse($e)
    );
}

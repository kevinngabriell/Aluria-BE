<?php
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../helpers/auth_response.php';
require_once __DIR__ . '/../helpers/auth_log.php';
require_once __DIR__ . '/../helpers/session.php';


// GET    /api/v2/account/sessions           devices signed in as the caller
// DELETE /api/v2/account/sessions/{sid}     sign out one device (the caller's own only)
//
// Logging out everywhere is still POST /account/logout (token_version bump).
try {
    $method     = $_SERVER['REQUEST_METHOD'];
    $payload    = requireAuth();
    $conn       = getConn();
    $userId     = (string)$payload['user_id'];
    $tokenVer   = (int)($payload['tv'] ?? 0); // requireAuth() already matched it with app_user.token_version
    $currentSid = isset($payload['sid']) ? (string)$payload['sid'] : null;

    switch ($method) {
        case 'GET':
            $sessions = listActiveSessions($conn, $userId, $tokenVer, $currentSid);
            authResponse(200, 'Active sessions', null, ['sessions' => $sessions]);
            break;

        case 'DELETE':
            $sid = (string)($GLOBALS['parts'][4] ?? '');
            if (!preg_match('/^[A-Za-z0-9-]{1,64}$/', $sid)) {
                authResponse(400, 'A valid session id is required.');
                break;
            }
            if (!revokeOwnSession($conn, $userId, $sid)) {
                authResponse(404, 'Session not found.');
                break;
            }
            writeAuthLog($conn, 'session_revoked', $userId, (string)($payload['email'] ?? ''));
            $message = $sid === $currentSid
                ? 'This device was signed out. Please log in again.'
                : 'Device signed out.';
            authResponse(200, $message, null, ['session_id' => $sid, 'signed_out_current' => $sid === $currentSid]);
            break;

        default:
            methodNotAllowed(['GET', 'DELETE']);
    }

} catch (Exception $e) {
    authResponse(500, 'An unexpected error occurred. Please try again. Reference ID: ' . requestId(), null,
        safeErrorResponse($e)
    );
}

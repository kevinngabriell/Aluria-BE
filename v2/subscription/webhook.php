<?php

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/sumopod.php';
require_once __DIR__ . '/../helpers/sumopod_webhook.php';

// ── Dispatch ──────────────────────────────────────────────────────────────────
// Public on purpose: SumoPod can't send a JWT. Authenticity comes from the Svix signature instead.
// The business rules are in helpers/sumopod_webhook.php (processSumoPodWebhookEvent).

$method = $_SERVER['REQUEST_METHOD'];

try {
    $conn = getConn();

    if ($method !== 'POST') {
        methodNotAllowed(['POST']);
    }

    if (SUMOPOD_WEBHOOK_SECRET === '') {
        error_log('SumoPod webhook received but SUMOPOD_WEBHOOK_SECRET is not configured');
        jsonResponse(500, 'Webhook is not configured');
    }

    $raw_body  = file_get_contents('php://input');
    $svix_id   = $_SERVER['HTTP_SVIX_ID'] ?? '';

    $is_valid = verifySumoPodWebhookSignature(
        SUMOPOD_WEBHOOK_SECRET,
        $svix_id,
        $_SERVER['HTTP_SVIX_TIMESTAMP'] ?? '',
        $_SERVER['HTTP_SVIX_SIGNATURE'] ?? '',
        $raw_body
    );
    if (!$is_valid) {
        jsonResponse(401, 'Invalid signature');
    }

    $event = json_decode($raw_body, true);
    if (!is_array($event)) {
        jsonResponse(400, 'Invalid JSON body');
    }

    $result = processSumoPodWebhookEvent($conn, $svix_id, $event, date('Y-m-d H:i:s'));
    jsonResponse($result['code'], $result['message']);

} catch (Exception $e) {
    handleModuleException($e);
}

<?php
// Idempotency-Key handling for authenticated POST requests (BE-CORE-16 / BE-HLP-01).
// No config dependency: error_handler.php loads this file, and it must not force config.php to load.

// Opt-in: the client sends an `Idempotency-Key` header (8-128 chars). The key is reserved before the
// work runs. A retry with the same key and body gets the stored response back (header
// `Idempotent-Replayed: true`); the same key with a different body gets 422; a retry while the first
// request is still running gets 409. Keys that failed with a 5xx or crashed are released so they can
// be retried. Table: APP_SCHEMA.idempotency_key (docs/migrations/v65_idempotency_key.md).

function beginIdempotentRequest($conn, string $user_id): void {
    $key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
    if ($key === '' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return;

    if (!preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $key)) {
        jsonResponse(400, 'Idempotency-Key must be 8-128 characters: letters, digits, . _ : -');
    }

    $table     = APP_SCHEMA . '.idempotency_key';
    // The hash covers method and path too, so one key cannot replay a response across different endpoints (R2-BE-48).
    $route     = ($_SERVER['REQUEST_METHOD'] ?? '') . ' ' . (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
    $body_hash = hash('sha256', $route . "\n" . (file_get_contents('php://input') ?: ''));
    $ttl       = IDEMPOTENCY_TTL_SECONDS;

    try {
        // Expired keys can be reused. Old rows are also pruned now and then.
        $stmt = $conn->prepare("DELETE FROM $table WHERE user_id = ? AND idempotency_key = ?
                                AND created_at < DATE_SUB(NOW(), INTERVAL ? SECOND)");
        $stmt->bind_param('ssi', $user_id, $key, $ttl);
        $stmt->execute();
        $stmt->close();

        if (random_int(1, 100) === 1) {
            $conn->query("DELETE FROM $table WHERE created_at < DATE_SUB(NOW(), INTERVAL $ttl SECOND)");
        }

        // Reserve the key. The primary key (user_id, idempotency_key) makes a parallel duplicate fail.
        $stmt = $conn->prepare("INSERT INTO $table
            (user_id, idempotency_key, request_hash, response_code, response_message, response_data, created_at)
            VALUES (?, ?, ?, NULL, NULL, NULL, NOW())");
        $stmt->bind_param('sss', $user_id, $key, $body_hash);
        try {
            $stmt->execute();
            $reserved = true;
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() !== 1062) throw $e;
            $reserved = false;
        }
        $stmt->close();
    } catch (Throwable $e) {
        error_log('[idempotency] store unavailable: ' . $e->getMessage());
        jsonResponse(503, 'Service temporarily unavailable. Please retry.');
    }

    if (!$reserved) {
        $stmt = $conn->prepare("SELECT request_hash, response_code, response_message, response_data
                                FROM $table WHERE user_id = ? AND idempotency_key = ?");
        $stmt->bind_param('ss', $user_id, $key);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $in_progress = 'Request with this Idempotency-Key is still in progress. Please retry.';
        if (!$row || $row['response_code'] === null) {
            jsonResponse(409, $in_progress);
        }
        if (!hash_equals((string)$row['request_hash'], $body_hash)) {
            jsonResponse(422, 'Idempotency-Key was already used with a different request body.');
        }

        header('Idempotent-Replayed: true');
        jsonResponse((int)$row['response_code'], (string)$row['response_message'],
                     json_decode((string)$row['response_data'], true) ?? []);
    }

    $GLOBALS['_idempotency'] = ['conn' => $conn, 'user_id' => $user_id, 'key' => $key, 'done' => false];
    register_shutdown_function(static function () {
        $ctx = $GLOBALS['_idempotency'] ?? null;
        if ($ctx === null || $ctx['done']) return;
        // Not completed (5xx, uncaught error or crash): release the key so the client can retry.
        $stmt = $ctx['conn']->prepare("DELETE FROM " . APP_SCHEMA . ".idempotency_key
                                       WHERE user_id = ? AND idempotency_key = ? AND response_code IS NULL");
        if ($stmt) {
            $stmt->bind_param('ss', $ctx['user_id'], $ctx['key']);
            $stmt->execute();
            $stmt->close();
        }
    });
}

/**
 * Stores the final response of a reserved key. Called from jsonResponse() and errorResponse().
 * Server errors (5xx) are not stored, so the shutdown handler releases the key.
 */
function completeIdempotentRequest(int $code, string $message, array $data): void {
    $ctx = $GLOBALS['_idempotency'] ?? null;
    if ($ctx === null || $ctx['done'] || $code >= 500) return;

    stageIdempotentResponse($ctx['conn'], $code, $message, $data);
    $GLOBALS['_idempotency']['done'] = true;
}

/**
 * Writes the response of the reserved key on the given connection (R2-BE-48). Call it INSIDE the
 * transaction that writes the business data, just before COMMIT: then the stored response and the
 * data commit or roll back together. A crash after COMMIT leaves the key with its response, so a retry
 * replays it instead of creating the record a second time. Safe to call more than once.
 */
function stageIdempotentResponse($conn, int $code, string $message, array $data): void {
    $ctx = $GLOBALS['_idempotency'] ?? null;
    if ($ctx === null || $ctx['done'] || $code >= 500) return;

    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    $stmt = $conn->prepare("UPDATE " . APP_SCHEMA . ".idempotency_key
                            SET response_code = ?, response_message = ?, response_data = ?
                            WHERE user_id = ? AND idempotency_key = ?");
    if (!$stmt) return;
    $stmt->bind_param('issss', $code, $message, $json, $ctx['user_id'], $ctx['key']);
    $stmt->execute();
    $stmt->close();
}

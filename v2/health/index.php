<?php
// GET /api/v2/health: liveness and DB ping for the deploy health check and smoke test (R2-BE-39).
// No login, no data. Answers 503 when the database cannot be reached, so a broken deploy fails the pipeline.

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    methodNotAllowed(['GET']);
}

try {
    $ok = (bool)mysqli_query(getConn(), 'SELECT 1');
} catch (Throwable $e) {
    error_log('[health] database check failed: ' . $e->getMessage());
    $ok = false;
}

if (!$ok) {
    jsonResponse(503, 'Database unavailable');
}
jsonResponse(200, 'OK', ['status' => 'ok']);

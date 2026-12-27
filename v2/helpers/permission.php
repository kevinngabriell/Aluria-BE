<?php
require_once __DIR__ . '/../config.php';

// Loads every permission key granted to a role in ONE query. Returns null when the query fails so
// the caller does not cache a failed lookup (the check itself still denies, i.e. fails closed).
function loadRolePermissionKeys($conn, string $app_role_id): ?array {
    $stmt = $conn->prepare("SELECT p.permission_key FROM " . CORE_SCHEMA . ".app_role_permission rp
            JOIN " . CORE_SCHEMA . ".app_permission p ON p.permission_id = rp.permission_id
            WHERE rp.app_role_id = ?");
    if (!$stmt) return null;
    $stmt->bind_param('s', $app_role_id);
    if (!$stmt->execute()) {
        $stmt->close();
        return null;
    }
    $result = $stmt->get_result();
    $keys = [];
    while ($row = $result->fetch_row()) {
        $keys[$row[0]] = true;
    }
    $stmt->close();
    return $keys;
}

// BE-CORE-21: the role's permission set is loaded once per request, so a request that checks many
// keys (dashboard, applyDualApproval calling this twice) costs one query per role, not one per check.
function userHasPermission($conn, $app_role_id, $permission_key) {
    if (!$app_role_id) return false;

    static $cache = [];
    $role = (string)$app_role_id;
    if (!isset($cache[$role])) {
        $keys = loadRolePermissionKeys($conn, $role);
        if ($keys === null) return false; // not cached: a later check in this request may retry
        $cache[$role] = $keys;
    }
    return isset($cache[$role][(string)$permission_key]);
}

// BE-TRX-03: one gate for the CRUD writes of a transaction module (purchase, sales, finance,
// warehouse). Deny by default: POST needs `<module>.create`, PUT `<module>.update`, DELETE
// `<module>.delete`. GET is not gated here. PATCH is the approve/reject/revise sub-actions, which
// each module checks with its own `<module>.approve` key. Keys are listed in
// docs/migrations/v67_transaction_write_permissions.md.
function requireModuleWrite($conn, $app_role_id, string $module, string $method): void {
    $action = match ($method) {
        'POST'   => 'create',
        'PUT'    => 'update',
        'DELETE' => 'delete',
        default  => null,
    };
    if ($action === null) return;

    $key = $module . '.' . $action;
    if (!userHasPermission($conn, $app_role_id, $key)) {
        jsonResponse(403, "You do not have permission to $action $module");
    }
}

// R2-BE-24 (D2): GET of a transaction module needs `<module>.view`. The key is listed per module in
// docs/PERMISSION_RULES.md. Writes keep requireModuleWrite(). A user with `<module>.view` may read
// every field of that module, including unit_cost and payment data for warehouse staff (owner decision).
// Only the create/update/delete/approve keys change data.
function requireModuleView($conn, $app_role_id, string $module, string $method): void {
    if ($method !== 'GET' && $method !== 'HEAD') return;
    $key = $module . '.view';
    if (!userHasPermission($conn, $app_role_id, $key)) {
        jsonResponse(403, "You do not have permission to view $module");
    }
}

// BE-HR-02 follow-up: the master list and detail endpoints need `master.<entity>.view`. Transaction
// screens read the same master rows through /v2/lookup/{entity} instead, which needs no permission.
// Writes keep their own `.manage` / `.create|update|delete` checks in each module.
function requireMasterView($conn, $app_role_id, string $key, string $method): void {
    if ($method !== 'GET') return;
    if (!userHasPermission($conn, $app_role_id, $key)) {
        jsonResponse(403, 'You do not have permission to view this master data');
    }
}

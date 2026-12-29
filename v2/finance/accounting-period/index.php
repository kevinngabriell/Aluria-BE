<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/accounting_period.php';
require_once __DIR__ . '/../../helpers/audit_log.php'; // insertAuditLog() dipakai saat tutup/buka periode
require_once __DIR__ . '/../../helpers/month_end_checklist.php'; // assertPeriodCanBeClosed() dipakai saat menutup periode

// BE-TRX-21: tutup dan buka periode akuntansi. Periode 'closed' menolak posting jurnal baru
// (lihat assertAccountingPeriodOpen()). Setiap perubahan status dicatat di audit log.
//
//   GET  /accounting-period            -> daftar periode company          (general_journal.view)
//   POST /accounting-period  {period, status: "open"|"closed"}           (accounting_period.manage)

function getAllAccountingPeriods($conn, $company_id) {
    // closed_by_name: nama penutup dari app_user (pola yang sama dengan sales-sppb). Kosong jika user tidak ditemukan.
    $rows = dbAll($conn, "SELECT ap.period, ap.status, ap.closed_by, ap.closed_at,
            TRIM(CONCAT_WS(' ', cu.first_name, cu.last_name)) AS closed_by_name
        FROM " . APP_SCHEMA . ".accounting_period ap
        LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = ap.closed_by
        WHERE ap.company_id = ? AND ap.deleted_at IS NULL
        ORDER BY ap.period DESC LIMIT 120", [$company_id]);
    jsonResponse(200, 'Accounting periods found', $rows);
}

function setAccountingPeriodStatus($conn, array $input, string $username, string $company_id) {
    $period = isset($input['period']) ? trim((string)$input['period']) : '';
    $status = isset($input['status']) ? trim((string)$input['status']) : '';

    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
        jsonResponse(400, 'period must be in YYYY-MM format');
        return;
    }
    if (!in_array($status, ['open', 'closed'], true)) {
        jsonResponse(400, "status must be 'open' or 'closed'");
        return;
    }

    $now       = date('Y-m-d H:i:s');
    $is_closed = $status === 'closed';
    if ($is_closed && !isAccountingPeriodClosed($conn, $company_id, "$period-01")) {
        assertPeriodCanBeClosed($conn, $company_id, $period);
    }

    dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".accounting_period
            (id, company_id, period, status, closed_by, closed_at, created_by, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE status = VALUES(status), closed_by = VALUES(closed_by),
                closed_at = VALUES(closed_at), deleted_at = NULL, updated_by = VALUES(created_by), updated_at = VALUES(created_at)",
            [generateUUID(), $company_id, $period, $status,
             $is_closed ? $username : null, $is_closed ? $now : null, $username, $now]);

    insertAuditLog($conn, $company_id, 'accounting_period', $period, $is_closed ? 'closed' : 'reopened', $username);
    jsonResponse(200, "Accounting period $period $status", ['period' => $period, 'status' => $status]);
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

try {
    $conn     = getConn();
    $username = (string)currentActorId($authUser); // dikirim sebagai parameter, tidak di-escape manual

    if ($method === 'GET') {
        if (!userHasPermission($conn, $app_role_id, 'general_journal.view')) {
            jsonResponse(403, 'You do not have permission to view accounting periods');
            exit;
        }
        getAllAccountingPeriods($conn, $company_id);
    } elseif ($method === 'POST') {
        if (!userHasPermission($conn, $app_role_id, 'accounting_period.manage')) {
            jsonResponse(403, 'You do not have permission to close or reopen accounting periods');
            exit;
        }
        setAccountingPeriodStatus($conn, input(), $username, $company_id);
    } else {
        methodNotAllowed(['GET', 'POST']);
        exit;
    }
} catch (Exception $e) {
    handleModuleException($e);
}

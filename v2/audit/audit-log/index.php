<?php

require_once __DIR__ . '/../../general.php';

// Audit module -> the view permission of that document type (v80). Used for a single document's history.
const AUDIT_DOCUMENT_VIEW_KEYS = [
    'sales_order'         => 'sales_order.view',
    'sales_invoice'       => 'sales_invoice.view',
    'sales_delivery'      => 'sales_delivery.view',
    'sales_sppb'          => 'sales_sppb.view',
    'purchase_order'      => 'purchase_order.view',
    'purchase_receive'    => 'purchase_receive.view',
    'purchase_invoice'    => 'purchase_invoice.view',
    'finance_transaction' => 'finance_transaction.view',
    'finance_payment'     => 'finance_payment.view',
];
require_once __DIR__ . '/../../connection/db.php';

function getAllAuditLogs($conn, $company_id, $params) {
    $paging = resolveListPaging($params);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];

    $where = "al.company_id = '$company_id'";
    if (isset($params['module']) && trim($params['module']) !== '') {
        $module = mysqli_real_escape_string($conn, $params['module']);
        $where .= " AND al.module = '$module'";
    }
    if (isset($params['reference_id']) && trim($params['reference_id']) !== '') {
        $reference_id = mysqli_real_escape_string($conn, $params['reference_id']);
        $where .= " AND al.reference_id = '$reference_id'";
    }
    if (isset($params['action']) && trim($params['action']) !== '') {
        $action_filter = mysqli_real_escape_string($conn, $params['action']);
        $where .= " AND al.action = '$action_filter'";
    }

    $from = APP_SCHEMA . ".audit_log al
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = al.action_by
            LEFT JOIN " . CORE_SCHEMA . ".app_position ap ON ap.position_id = au.position_id";

    $result       = mysqli_query($conn, "SELECT al.*,
            CONCAT(au.first_name, ' ', au.last_name) AS action_by,
            ap.position_name
            FROM $from WHERE $where ORDER BY al.action_at DESC LIMIT $limit OFFSET $offset");
    // BE-AUD-01: count hanya dari audit_log. Filter di $where hanya memakai kolom al.*, jadi JOIN user tidak perlu.
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".audit_log al WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        jsonResponse(200, 'Audit logs found', [
            'data'       => mysqli_fetch_all($result, MYSQLI_ASSOC),
            'pagination' => [
                'total'       => $total,
                'truncated'   => listTruncated($paging, $total),
                'page'        => $page,
                'limit'       => $limit,
                'total_pages' => (int)ceil($total / $limit),
            ],
        ]);
    } else {
        jsonResponse(200, 'Audit logs found', [
            'data'       => [],
            'pagination' => [
                'total'       => $total,
                'truncated'   => listTruncated($paging, $total),
                'page'        => $page,
                'limit'       => $limit,
                'total_pages' => (int)ceil($total / $limit),
            ],
        ]);
    }
}

function getDetailAuditLog($conn, $audit_log_id, $company_id) {
    $audit_log_id = mysqli_real_escape_string($conn, $audit_log_id);

    $from = APP_SCHEMA . ".audit_log al
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = al.action_by
            LEFT JOIN " . CORE_SCHEMA . ".app_position ap ON ap.position_id = au.position_id";

    $result = mysqli_query($conn, "SELECT al.*,
            CONCAT(au.first_name, ' ', au.last_name) AS action_by,
            ap.position_name
            FROM $from WHERE al.id = '$audit_log_id' AND al.company_id = '$company_id' LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Audit log not found');
        return;
    }

    jsonResponse(200, 'Audit log found', mysqli_fetch_assoc($result));
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser   = requireAuth();
$method     = $_SERVER['REQUEST_METHOD'];
$company_id = $authUser['company_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$audit_log_id = !empty(route_action()) ? route_action() : null;

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);

    // BE-HR-02: the company-wide trail (who did what) needs audit.log.view. A single document's history
    // (module + reference_id, shown by HistoryTimeline on each document) stays open to users of the company.
    $is_document_history = !$audit_log_id && isset($_GET['reference_id']) && trim($_GET['reference_id']) !== '';
    if ($is_document_history) {
        // The history of one document needs that document's <modul>.view (R2-BE-108). Modules without a view key
        // keep the company-wide rule (see AUDIT_DOCUMENT_VIEW_KEYS).
        // No module given: the document's type is unknown, so the company-wide permission is required.
        $doc_module    = trim((string)($_GET['module'] ?? ''));
        $document_view = $doc_module === '' ? 'audit.log.view' : (AUDIT_DOCUMENT_VIEW_KEYS[$doc_module] ?? null);
        if ($document_view !== null && !userHasPermission($conn, $authUser['app_role_id'] ?? null, $document_view)) {
            jsonResponse(403, 'You do not have permission to view the history of this document');
        }
    } elseif (!userHasPermission($conn, $authUser['app_role_id'] ?? null, 'audit.log.view')) {
        jsonResponse(403, 'You do not have permission to view the audit log');
    }

    if ($audit_log_id) {
        switch ($method) {
            case 'GET':
                getDetailAuditLog($conn, $audit_log_id, $company_id);
                break;
            default:
                methodNotAllowed(['GET']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllAuditLogs($conn, $company_id, $_GET);
                break;
            default:
                methodNotAllowed(['GET']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}

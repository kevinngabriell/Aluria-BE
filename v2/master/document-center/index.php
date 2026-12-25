<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../helpers/master_input.php'; // BE-MST-05/06
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';

function getAllDocumentCenters($conn, $company_id, $params) {
    $paging = resolveListPaging($params, MASTER_LIST_MAX_PAGE_SIZE);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "dc.company_id = '$company_id' AND dc.deleted_at IS NULL";
    if ($search) {
        $where .= " AND dc.document_name LIKE '%$search%'";
    }

    $from = APP_SCHEMA . ".document_center dc
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = dc.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = dc.updated_by";

    $result       = mysqli_query($conn, "SELECT dc.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE $where ORDER BY dc.created_at DESC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".document_center dc WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        $data = mysqli_fetch_all($result, MYSQLI_ASSOC);
    } else {
        $data = [];
    }

    jsonResponse(200, 'Documents found', [
        'data'       => $data,
        'pagination' => [
            'total'       => $total,
            'truncated'   => listTruncated($paging, $total),
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int)ceil($total / $limit),
        ],
    ]);
}

// BE-MST-11: ukuran dibaca dari file_object yang diunggah (uploadFile di files/), bukan dari klien.
// Null bila file tidak ada, sudah dihapus, atau milik company lain.
function documentCenterUploadedSize($conn, string $file_object_id, string $company_id): ?int {
    $row = dbOne($conn, "SELECT file_size FROM " . APP_SCHEMA . ".file_object
        WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$file_object_id, $company_id]);
    return $row ? (int)$row['file_size'] : null;
}

function createDocumentCenter($conn, $input, $username, $company_id) {
    $input = requireMasterInputObject($input);
    masterTextLimits($conn, 'document_center', $input);
    if (!isset($input['document_name']) || trim((string)$input['document_name']) === '') {
        jsonResponse(400, 'document_name is required');
        return;
    }
    if (array_key_exists('document_file_size', $input)) {
        jsonResponse(400, 'document_file_size is computed by the server; upload the file and send file_object_id');
        return;
    }
    $file_object_id = isset($input['file_object_id']) ? trim((string)$input['file_object_id']) : '';
    if ($file_object_id === '') {
        jsonResponse(400, 'file_object_id is required');
        return;
    }
    $document_file_size = documentCenterUploadedSize($conn, $file_object_id, $company_id);
    if ($document_file_size === null) {
        jsonResponse(404, 'Uploaded file not found');
        return;
    }

    $document_name      = trim(mysqli_real_escape_string($conn, $input['document_name']));

    // R2-BE-113: satu file upload hanya dipakai satu dokumen aktif, dan file_object_id disimpan supaya
    // file bisa ditelusuri dan dihapus dari penyimpanan.
    $file_object_sql = "'" . mysqli_real_escape_string($conn, $file_object_id) . "'";
    $in_use = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".document_center
        WHERE file_object_id = $file_object_sql AND deleted_at IS NULL LIMIT 1");
    if ($in_use && mysqli_num_rows($in_use) > 0) {
        jsonResponse(409, 'This uploaded file is already used by another document');
        return;
    }

    $document_center_id = generateUUID();
    $now                = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".document_center (id, company_id, document_name, document_file_size, file_object_id, created_by, created_at)
            VALUES ('$document_center_id', '$company_id', '$document_name', $document_file_size, $file_object_sql, '$username', '$now')";

    mysqli_query($conn, $sql);
    jsonResponse(201, 'Document created successfully', ['document_center_id' => $document_center_id]);
}

function getDetailDocumentCenter($conn, $document_center_id, $company_id) {
    $document_center_id = mysqli_real_escape_string($conn, $document_center_id);

    $from   = APP_SCHEMA . ".document_center dc
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = dc.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = dc.updated_by";
    $result = mysqli_query($conn, "SELECT dc.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE dc.id = '$document_center_id' AND dc.company_id = '$company_id' AND dc.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Document not found');
        return;
    }

    jsonResponse(200, 'Document found', mysqli_fetch_assoc($result));
}

function updateDocumentCenter($conn, $document_center_id, $input, $username, $company_id) {
    $input = requireMasterInputObject($input);
    masterTextLimits($conn, 'document_center', $input);
    $document_center_id = mysqli_real_escape_string($conn, $document_center_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".document_center WHERE id = '$document_center_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Document not found');
        return;
    }

    $updates = [];

    if (isset($input['document_name'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['document_name']));
        if ($val === '') { jsonResponse(400, 'document_name cannot be empty'); return; }
        $updates[] = "document_name = '$val'";
    }

    // BE-MST-11: ukuran file tidak bisa diubah dari klien. Dokumen lain tetap memakai ukuran dari upload aslinya.
    if (array_key_exists('document_file_size', $input)) {
        jsonResponse(400, 'document_file_size cannot be changed');
        return;
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".document_center SET " . implode(', ', $updates) . " WHERE id = '$document_center_id' AND company_id = '$company_id'");
    jsonResponse(200, 'Document updated successfully');
}

function deleteDocumentCenter($conn, $document_center_id, $username, $company_id) {
    $document_center_id = mysqli_real_escape_string($conn, $document_center_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".document_center WHERE id = '$document_center_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Document not found');
        return;
    }

    $now = date('Y-m-d H:i:s');

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".document_center SET deleted_at = '$now', updated_by = '$username', updated_at = '$now' WHERE id = '$document_center_id' AND company_id = '$company_id'");
    jsonResponse(200, 'Document deleted successfully');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
requireMasterView(getConn(), $authUser['app_role_id'] ?? null, 'master.document_center.view', $_SERVER['REQUEST_METHOD']);
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$username    = currentActorId($authUser);
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$document_center_id = !empty(route_action()) ? route_action() : null;

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($document_center_id) {
        switch ($method) {
            case 'GET':
                getDetailDocumentCenter($conn, $document_center_id, $company_id);
                break;
            case 'PUT':
                if (!userHasPermission($conn, $app_role_id, 'master.document_center.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateDocumentCenter($conn, $document_center_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                if (!userHasPermission($conn, $app_role_id, 'master.document_center.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                deleteDocumentCenter($conn, $document_center_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllDocumentCenters($conn, $company_id, $_GET);
                break;
            case 'POST':
                if (!userHasPermission($conn, $app_role_id, 'master.document_center.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createDocumentCenter($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}

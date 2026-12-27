<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../helpers/master_input.php'; // BE-MST-05/06
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/sales_revenue.php'; // omset bersih, sumber yang sama dengan laporan omset

// FE-68: pencapaian tiap tahun ikut di baris, supaya halaman tidak memanggil analitik penjualan per tahun.
// Omset bersih yang sama dengan buildSalesSummary (analytics/sales.php) dan laporan omset.
// Tahun sebelum tahun ini: 1 Jan s.d. 31 Des. Tahun lain: 1 Jan s.d. tanggal hari ini di tahun itu.
function salesTargetAchievedByYear($conn, $company_id, array $years): array {
    if (!$years) return [];
    $years = array_map('intval', $years);
    $current_year = (int)date('Y');
    $today_md     = date('m-d');
    $rows = dbAll($conn, "SELECT YEAR(x.date) AS y, SUM(x.revenue) AS revenue
        FROM " . salesRevenueLinesSql((string)$company_id, sprintf('%04d-01-01', min($years)), sprintf('%04d-12-31', max($years))) . " x
        WHERE YEAR(x.date) < $current_year OR DATE_FORMAT(x.date, '%m-%d') <= '$today_md'
        GROUP BY y");
    $achieved = [];
    foreach ($rows as $row) $achieved[(int)$row['y']] = bcadd((string)$row['revenue'], '0', 2);
    return $achieved;
}

function getAllSalesTargets($conn, $company_id, $params) {
    $where = "st.company_id = '$company_id' AND st.deleted_at IS NULL";
    if (isset($params['target_year']) && trim($params['target_year']) !== '') {
        $target_year = (int)$params['target_year'];
        $where .= " AND st.target_year = $target_year";
    }

    // years_only=1: every target year for the company as a plain int array, no pagination.
    // Lets the UI check for duplicate years without pulling full rows.
    if (!empty($params['years_only'])) {
        $years_result = mysqli_query($conn, "SELECT st.target_year FROM " . APP_SCHEMA . ".sales_target st
            WHERE $where ORDER BY st.target_year DESC");
        $years = $years_result ? array_map('intval', array_column(mysqli_fetch_all($years_result, MYSQLI_ASSOC), 'target_year')) : [];
        jsonResponse(200, 'Sales target years found', $years);
        return;
    }

    $paging = resolveListPaging($params, MASTER_LIST_MAX_PAGE_SIZE);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];

    $from = APP_SCHEMA . ".sales_target st
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = st.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = st.updated_by";

    $result       = mysqli_query($conn, "SELECT st.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE $where ORDER BY st.created_at DESC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".sales_target st WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        $data = mysqli_fetch_all($result, MYSQLI_ASSOC);
        $achieved = salesTargetAchievedByYear($conn, $company_id, array_column($data, 'target_year'));
        foreach ($data as &$row) $row['achieved'] = $achieved[(int)$row['target_year']] ?? '0.00';
        unset($row);
    } else {
        $data = [];
    }

    jsonResponse(200, 'Sales targets found', [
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

function createSalesTarget($conn, $input, $username, $company_id) {
    $input    = requireMasterInputObject($input);
    $required = ['target_year', 'target_value'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || is_string($input[$field]) && trim($input[$field]) === '') {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    if (!preg_match('/^\d{4}$/', (string)$input['target_year'])) {
        jsonResponse(400, 'target_year must be a 4-digit year');
        return;
    }

    $target_year  = (int)$input['target_year'];
    $target_value = masterDecimal($input['target_value'], 'target_value'); // BE-MST-06: string desimal, bukan float

    $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".sales_target WHERE company_id = '$company_id' AND target_year = $target_year AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($dup) > 0) {
        jsonResponse(409, 'Sales target already exists for this year');
        return;
    }

    $sales_target_id = generateUUID();
    $now              = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".sales_target (id, company_id, target_year, target_value, created_by, created_at)
            VALUES ('$sales_target_id', '$company_id', $target_year, $target_value, '$username', '$now')";

    mysqli_query($conn, $sql);
    jsonResponse(201, 'Sales target created successfully', ['sales_target_id' => $sales_target_id]);
}

function getDetailSalesTarget($conn, $sales_target_id, $company_id) {
    $sales_target_id = mysqli_real_escape_string($conn, $sales_target_id);

    $from   = APP_SCHEMA . ".sales_target st
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = st.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = st.updated_by";
    $result = mysqli_query($conn, "SELECT st.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE st.id = '$sales_target_id' AND st.company_id = '$company_id' AND st.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Sales target not found');
        return;
    }

    jsonResponse(200, 'Sales target found', mysqli_fetch_assoc($result));
}

function updateSalesTarget($conn, $sales_target_id, $input, $username, $company_id) {
    $input = requireMasterInputObject($input);
    masterTextLimits($conn, 'sales_target', $input);
    $sales_target_id = mysqli_real_escape_string($conn, $sales_target_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".sales_target WHERE id = '$sales_target_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Sales target not found');
        return;
    }

    $updates = [];

    if (isset($input['target_year'])) {
        if (!preg_match('/^\d{4}$/', (string)$input['target_year'])) {
            jsonResponse(400, 'target_year must be a 4-digit year');
            return;
        }
        $target_year = (int)$input['target_year'];
        $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".sales_target WHERE company_id = '$company_id' AND target_year = $target_year AND id != '$sales_target_id' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($dup) > 0) {
            jsonResponse(409, 'Sales target already exists for this year');
            return;
        }
        $updates[] = "target_year = $target_year";
    }

    if (isset($input['target_value'])) {
        $target_value = masterDecimal($input['target_value'], 'target_value');
        $updates[] = "target_value = $target_value";
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_target SET " . implode(', ', $updates) . " WHERE id = '$sales_target_id' AND company_id = '$company_id'");
    jsonResponse(200, 'Sales target updated successfully');
}

function deleteSalesTarget($conn, $sales_target_id, $username, $company_id) {
    $sales_target_id = mysqli_real_escape_string($conn, $sales_target_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".sales_target WHERE id = '$sales_target_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Sales target not found');
        return;
    }

    $now = date('Y-m-d H:i:s');

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_target SET deleted_at = '$now', updated_by = '$username', updated_at = '$now' WHERE id = '$sales_target_id' AND company_id = '$company_id'");
    jsonResponse(200, 'Sales target deleted successfully');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
requireMasterView(getConn(), $authUser['app_role_id'] ?? null, 'master.sales_target.view', $_SERVER['REQUEST_METHOD']);
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$username    = currentActorId($authUser);
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$sales_target_id = !empty(route_action()) ? route_action() : null;

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($sales_target_id) {
        switch ($method) {
            case 'GET':
                getDetailSalesTarget($conn, $sales_target_id, $company_id);
                break;
            case 'PUT':
                if (!userHasPermission($conn, $app_role_id, 'master.sales_target.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateSalesTarget($conn, $sales_target_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                if (!userHasPermission($conn, $app_role_id, 'master.sales_target.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                deleteSalesTarget($conn, $sales_target_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllSalesTargets($conn, $company_id, $_GET);
                break;
            case 'POST':
                if (!userHasPermission($conn, $app_role_id, 'master.sales_target.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createSalesTarget($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}

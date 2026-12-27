<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/audit_log.php';
require_once __DIR__ . '/../../helpers/notification.php';
require_once __DIR__ . '/../../helpers/plan_limits.php'; // R2-BE-50

const EMPLOYEE_ACCOUNT_STATUSES = ['pending', 'waiting_payment', 'verified', 'suspended', 'disabled', 'rejected'];

// The employee directory is CORE_SCHEMA.app_user for this app + company. Role
// ("peran") comes from app_role, position ("jabatan") from app_position, and
// the ERP-only HR fields from APP_SCHEMA.employee_profile (see v37).
function employeeFrom() {
    return CORE_SCHEMA . ".app_user u
        LEFT JOIN " . CORE_SCHEMA . ".app_role r ON r.app_role_id = u.app_role_id
        LEFT JOIN " . CORE_SCHEMA . ".app_position p ON p.position_id = u.position_id
        LEFT JOIN " . APP_SCHEMA . ".employee_profile ep ON u.user_id COLLATE utf8mb4_general_ci = ep.app_user_id AND ep.deleted_at IS NULL";
}

function employeeColumns() {
    return "u.user_id, u.username, u.first_name, u.last_name,
        TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS full_name,
        u.email, u.phone_number, u.account_status, u.app_role_id, r.role_name,
        u.position_id, p.position_name, ep.employee_code, ep.department, ep.employment_type, ep.join_date,
        u.last_login_at, u.created_at";
}

function getAllEmployees($conn, $company_id, $params) {
    $paging = resolveListPaging($params);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];
    $app_id = mysqli_real_escape_string($conn, APP_ID);

    $base_where = "u.company_id = '$company_id' AND u.app_id = '$app_id'";
    $where      = $base_where;

    if (isset($params['search']) && trim($params['search']) !== '') {
        // BE-HR-03: % dan _ di input adalah wildcard LIKE. Di-escape dulu dengan addcslashes, lalu escape SQL.
        $search = mysqli_real_escape_string($conn, addcslashes(trim($params['search']), '%_\\'));
        $where .= " AND (u.first_name LIKE '%$search%' OR u.last_name LIKE '%$search%'
            OR CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')) LIKE '%$search%'
            OR u.email LIKE '%$search%' OR u.username LIKE '%$search%'
            OR r.role_name LIKE '%$search%' OR p.position_name LIKE '%$search%'
            OR ep.employee_code LIKE '%$search%' OR ep.department LIKE '%$search%')";
    }
    if (isset($params['app_role_id']) && trim($params['app_role_id']) !== '') {
        $app_role_id = mysqli_real_escape_string($conn, $params['app_role_id']);
        $where .= " AND u.app_role_id = '$app_role_id'";
    }
    if (isset($params['account_status']) && in_array($params['account_status'], EMPLOYEE_ACCOUNT_STATUSES, true)) {
        $account_status = mysqli_real_escape_string($conn, $params['account_status']);
        $where .= " AND u.account_status = '$account_status'";
    }

    $from = employeeFrom();

    $result = mysqli_query($conn, "SELECT " . employeeColumns() . " FROM $from WHERE $where
        ORDER BY u.first_name ASC, u.last_name ASC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM $from WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    $status_result = mysqli_query($conn, "SELECT u.account_status, COUNT(*) AS total FROM " . CORE_SCHEMA . ".app_user u
        WHERE $base_where GROUP BY u.account_status");
    $by_status = array_fill_keys(EMPLOYEE_ACCOUNT_STATUSES, 0);
    $employee_total = 0;
    while ($row = mysqli_fetch_assoc($status_result)) {
        $by_status[$row['account_status']] = (int)$row['total'];
        $employee_total += (int)$row['total'];
    }

    $role_result = mysqli_query($conn, "SELECT u.app_role_id, r.role_name, COUNT(*) AS total
        FROM " . CORE_SCHEMA . ".app_user u
        LEFT JOIN " . CORE_SCHEMA . ".app_role r ON r.app_role_id = u.app_role_id
        WHERE $base_where GROUP BY u.app_role_id, r.role_name ORDER BY r.role_name ASC");
    $by_role = [];
    while ($row = mysqli_fetch_assoc($role_result)) {
        $by_role[] = ['app_role_id' => $row['app_role_id'], 'role_name' => $row['role_name'], 'total' => (int)$row['total']];
    }

    jsonResponse(200, 'Employees found', [
        'data'       => $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [],
        'pagination' => [
            'total'       => $total,
            'truncated'   => listTruncated($paging, $total),
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int)ceil($total / $limit),
        ],
        'summary'    => [
            'total'     => $employee_total,
            'by_status' => $by_status,
            'by_role'   => $by_role,
            // K7: batas user aktif paket dan jumlah user terverifikasi (null = tidak dibatasi).
            'user_limit'   => planUserLimit($conn, $company_id),
            'active_users' => (int)$by_status['verified'],
        ],
    ]);
}

function getDetailEmployee($conn, $user_id, $company_id) {
    $user_id = mysqli_real_escape_string($conn, $user_id);
    $app_id  = mysqli_real_escape_string($conn, APP_ID);

    $result = mysqli_query($conn, "SELECT " . employeeColumns() . ",
            ep.gender, ep.work_location, ep.supervisor_id,
            TRIM(CONCAT(COALESCE(su.first_name, ''), ' ', COALESCE(su.last_name, ''))) AS supervisor_name
        FROM " . employeeFrom() . "
        LEFT JOIN " . CORE_SCHEMA . ".app_user su ON su.user_id COLLATE utf8mb4_general_ci = ep.supervisor_id
        WHERE u.user_id = '$user_id' AND u.company_id = '$company_id' AND u.app_id = '$app_id' LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Employee not found');
        return;
    }

    $employee = mysqli_fetch_assoc($result);
    if ($employee['supervisor_name'] === '') $employee['supervisor_name'] = null;

    jsonResponse(200, 'Employee found', $employee);
}

// A pending employee is one who self-registered with the company_code but
// hasn't been let in yet (see auth/register.php: second+ user in a company
// always lands here). Approve flips them to 'verified' so they can log in;
// reject closes the request out. Either way it's a one-time decision — only
// 'pending' accounts are eligible, so this can't be used to re-approve
// someone an owner has since suspended/disabled.
function approveEmployee($conn, $user_id, $username, $company_id) {
    $user_id = mysqli_real_escape_string($conn, $user_id);
    $app_id  = mysqli_real_escape_string($conn, APP_ID);

    $check = mysqli_query($conn, "SELECT account_status FROM " . CORE_SCHEMA . ".app_user
        WHERE user_id = '$user_id' AND company_id = '$company_id' AND app_id = '$app_id' LIMIT 1");
    if (!$check || mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Employee not found');
        return;
    }
    if (mysqli_fetch_assoc($check)['account_status'] !== 'pending') {
        jsonResponse(409, 'Only pending accounts can be approved');
        return;
    }

    $now = date('Y-m-d H:i:s');
    // approved_by_user_id tidak diisi: FK-nya ke movira_core `user` (admin Movira), bukan app_user.
    // Penyetuju tenant tercatat di updated_by dan audit log.
    // R2-BE-50: menyetujui karyawan menambah satu pengguna aktif. Batas paket dicek di transaksi yang sama.
    $conn->begin_transaction();
    try {
        assertUserLimitAvailable($conn, $company_id); // 409 bila batas paket sudah penuh (TBD, lihat helpers/plan_limits.php)
        mysqli_query($conn, "UPDATE " . CORE_SCHEMA . ".app_user
                SET account_status = 'verified', approved_at = '$now',
                    updated_by = '$username', updated_at = '$now'
                WHERE user_id = '$user_id' AND company_id = '$company_id'");
        insertAuditLog($conn, $company_id, 'employee', $user_id, 'approved', $username);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    $approver_name = resolveDisplayName($conn, $username);
    notify($conn, [
        'company_id'         => $company_id,
        'type'               => 'approval_approved',
        'source_module'      => 'employee',
        'source_document_id' => $user_id,
        'title'              => 'Akun Kamu Disetujui',
        'body'               => "Akun kamu telah disetujui oleh $approver_name. Kamu sekarang bisa login dan mulai menggunakan Aluria.",
        'created_by'         => $username,
        'recipients'         => [$user_id],
    ]);

    jsonResponse(200, 'Employee approved successfully');
}

function rejectEmployee($conn, $user_id, $input, $username, $company_id) {
    $user_id = mysqli_real_escape_string($conn, $user_id);
    $app_id  = mysqli_real_escape_string($conn, APP_ID);

    $check = mysqli_query($conn, "SELECT account_status FROM " . CORE_SCHEMA . ".app_user
        WHERE user_id = '$user_id' AND company_id = '$company_id' AND app_id = '$app_id' LIMIT 1");
    if (!$check || mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Employee not found');
        return;
    }
    if (mysqli_fetch_assoc($check)['account_status'] !== 'pending') {
        jsonResponse(409, 'Only pending accounts can be rejected');
        return;
    }

    $now   = date('Y-m-d H:i:s');
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;

    mysqli_query($conn, "UPDATE " . CORE_SCHEMA . ".app_user
            SET account_status = 'rejected', updated_by = '$username', updated_at = '$now'
            WHERE user_id = '$user_id' AND company_id = '$company_id'");
    insertAuditLog($conn, $company_id, 'employee', $user_id, 'rejected', $username, $notes);

    $rejector_name = resolveDisplayName($conn, $username);
    $reason_text   = $notes ? " Alasan: $notes." : '';
    notify($conn, [
        'company_id'         => $company_id,
        'type'               => 'approval_rejected',
        'source_module'      => 'employee',
        'source_document_id' => $user_id,
        'title'              => 'Pendaftaran Akun Ditolak',
        'body'               => "Pendaftaran akun kamu ditolak oleh $rejector_name.$reason_text",
        'created_by'         => $username,
        'recipients'         => [$user_id],
    ]);

    jsonResponse(200, 'Employee rejected successfully');
}

// R2-BE-25: suspend, reactivate, and change the role of an employee. One transaction does the
// status or role change, bumps token_version (every access token stops at the next request), and
// revokes every app_session row of that user. Rules:
//   - an actor cannot change their own account;
//   - the last verified Business Owner of a company cannot be suspended or moved to another role;
//   - only a Business Owner can grant the Business Owner role;
//   - suspend needs 'verified', reactivate needs 'suspended', role change needs 'verified' or 'suspended'.
const EMPLOYEE_OWNER_ROLE_NAME = 'Business Owner';

function isBusinessOwnerRole($conn, string $app_role_id): bool {
    $stmt = $conn->prepare("SELECT role_name FROM " . CORE_SCHEMA . ".app_role WHERE app_role_id = ? AND app_id = ? LIMIT 1");
    $app_id = APP_ID;
    $stmt->bind_param('ss', $app_role_id, $app_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row !== null && $row['role_name'] === EMPLOYEE_OWNER_ROLE_NAME;
}

function changeEmployeeAccess($conn, string $target_id, string $company_id, string $actor_id, string $action, array $input): void {
    $app_id = APP_ID;
    $now    = date('Y-m-d H:i:s');
    $notes  = isset($input['notes']) && trim((string)$input['notes']) !== '' ? trim((string)$input['notes']) : null;
    $new_role_id = null;

    if ($action === 'role') {
        $new_role_id = trim((string)($input['app_role_id'] ?? ''));
        if ($new_role_id === '') {
            jsonResponse(400, 'app_role_id is required');
            return;
        }
    }

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("SELECT user_id, account_status, app_role_id FROM " . CORE_SCHEMA . ".app_user
            WHERE user_id = ? AND company_id = ? AND app_id = ? LIMIT 1 FOR UPDATE");
        $stmt->bind_param('sss', $target_id, $company_id, $app_id);
        $stmt->execute();
        $target = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$target) {
            $conn->rollback();
            jsonResponse(404, 'Employee not found');
            return;
        }
        if ($target_id === $actor_id) {
            $conn->rollback();
            jsonResponse(409, 'You cannot change your own account');
            return;
        }

        $status = $target['account_status'];
        $allowed_status = match ($action) {
            'suspend'  => ['verified'],
            'activate' => ['suspended'],
            'role'     => ['verified', 'suspended'],
        };
        if (!in_array($status, $allowed_status, true)) {
            $conn->rollback();
            jsonResponse(409, "Employee status '$status' cannot be changed with action '$action'");
            return;
        }

        $target_is_owner = $target['app_role_id'] !== null && isBusinessOwnerRole($conn, (string)$target['app_role_id']);
        $stmt = $conn->prepare("SELECT app_role_id FROM " . CORE_SCHEMA . ".app_user WHERE user_id = ? AND app_id = ? LIMIT 1");
        $stmt->bind_param('ss', $actor_id, $app_id);
        $stmt->execute();
        $actor_row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $actor_is_owner = $actor_row !== null && $actor_row['app_role_id'] !== null && isBusinessOwnerRole($conn, (string)$actor_row['app_role_id']);

        $new_is_owner = false;
        if ($action === 'role') {
            $stmt = $conn->prepare("SELECT app_role_id FROM " . CORE_SCHEMA . ".app_role WHERE app_role_id = ? AND app_id = ? LIMIT 1");
            $stmt->bind_param('ss', $new_role_id, $app_id);
            $stmt->execute();
            $role_exists = $stmt->get_result()->fetch_assoc() !== null;
            $stmt->close();
            if (!$role_exists) {
                $conn->rollback();
                jsonResponse(400, 'Role not found for this application');
                return;
            }
            $new_is_owner = isBusinessOwnerRole($conn, $new_role_id);
            if ($new_is_owner && !$actor_is_owner) {
                $conn->rollback();
                jsonResponse(403, 'Only a Business Owner can grant the Business Owner role');
                return;
            }
        }

        // Last-owner guard: lock the other verified owners, and refuse if none would remain.
        $losing_owner = $target_is_owner && $status === 'verified'
            && ($action === 'suspend' || ($action === 'role' && !$new_is_owner));
        if ($losing_owner) {
            $stmt = $conn->prepare("SELECT u.user_id FROM " . CORE_SCHEMA . ".app_user u
                JOIN " . CORE_SCHEMA . ".app_role r ON r.app_role_id = u.app_role_id
                WHERE u.company_id = ? AND u.app_id = ? AND u.account_status = 'verified'
                  AND r.role_name = ? AND u.user_id <> ? FOR UPDATE");
            $owner_role = EMPLOYEE_OWNER_ROLE_NAME;
            $stmt->bind_param('ssss', $company_id, $app_id, $owner_role, $target_id);
            $stmt->execute();
            $others = $stmt->get_result()->num_rows;
            $stmt->close();
            if ($others === 0) {
                $conn->rollback();
                jsonResponse(409, 'The last Business Owner of the company cannot be suspended or moved to another role');
                return;
            }
        }

        if ($action === 'suspend') {
            $stmt = $conn->prepare("UPDATE " . CORE_SCHEMA . ".app_user SET account_status = 'suspended', updated_by = ?, updated_at = ? WHERE user_id = ? AND app_id = ?");
            $stmt->bind_param('ssss', $actor_id, $now, $target_id, $app_id);
        } elseif ($action === 'activate') {
            // R2-BE-50: an activated (re-enabled) user is an active user again, so the plan limit applies.
            assertUserLimitAvailable($conn, $company_id);
            $stmt = $conn->prepare("UPDATE " . CORE_SCHEMA . ".app_user SET account_status = 'verified', updated_by = ?, updated_at = ? WHERE user_id = ? AND app_id = ?");
            $stmt->bind_param('ssss', $actor_id, $now, $target_id, $app_id);
        } else {
            $stmt = $conn->prepare("UPDATE " . CORE_SCHEMA . ".app_user SET app_role_id = ?, updated_by = ?, updated_at = ? WHERE user_id = ? AND app_id = ?");
            $stmt->bind_param('sssss', $new_role_id, $actor_id, $now, $target_id, $app_id);
        }
        $stmt->execute();
        $stmt->close();

        // Every token of this user stops at the next request, and every device session is closed.
        revokeUserSessions($conn, $target_id);
        $stmt = $conn->prepare("UPDATE " . CORE_SCHEMA . ".app_session SET revoked_at = ?
            WHERE user_id = ? AND app_id = ? AND revoked_at IS NULL");
        $stmt->bind_param('sss', $now, $target_id, $app_id);
        $stmt->execute();
        $stmt->close();

        $audit_action = match ($action) {
            'suspend'  => 'suspended',
            'activate' => 'reactivated',
            'role'     => 'role_changed',
        };
        $changes = $action === 'role'
            ? json_encode(['from' => $target['app_role_id'], 'to' => $new_role_id])
            : json_encode(['from' => $status, 'to' => $action === 'suspend' ? 'suspended' : 'verified']);
        insertAuditLog($conn, $company_id, 'employee', $target_id, $audit_action, $actor_id, $notes, $changes);

        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    jsonResponse(200, 'Employee access updated', ['user_id' => $target_id, 'action' => $action]);
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$username    = currentActorId($authUser);
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$user_id    = !empty(route_action()) ? route_action() : null;
$sub_action = route_param(4);

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username   = mysqli_real_escape_string($conn, $username);

    if ($user_id && $sub_action !== '') {
        $input = in_array($method, ['POST', 'PUT', 'PATCH'])
            ? (json_decode(file_get_contents('php://input'), true) ?? [])
            : [];

        switch ($sub_action) {
            case 'approve':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $app_role_id, 'settings.users.set_status')) {
                    jsonResponse(403, 'You do not have permission to approve employees');
                }
                approveEmployee($conn, $user_id, $username, $company_id);
                break;
            case 'reject':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $app_role_id, 'settings.users.set_status')) {
                    jsonResponse(403, 'You do not have permission to reject employees');
                }
                rejectEmployee($conn, $user_id, $input, $username, $company_id);
                break;
            case 'suspend':
            case 'activate':
                // R2-BE-25: PATCH /hr/employee/{id}/suspend and /activate.
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $app_role_id, 'settings.users.set_status')) {
                    jsonResponse(403, 'You do not have permission to change employee status');
                }
                changeEmployeeAccess($conn, $user_id, (string)$authUser['company_id'], currentActorId($authUser), $sub_action, $input);
                break;
            case 'role':
                // R2-BE-25: PATCH /hr/employee/{id}/role with body { app_role_id }.
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $app_role_id, 'settings.users.assign_role')) {
                    jsonResponse(403, 'You do not have permission to assign employee roles');
                }
                changeEmployeeAccess($conn, $user_id, (string)$authUser['company_id'], currentActorId($authUser), 'role', $input);
                break;
            default:
                jsonResponse(404, 'Route not found');
        }
        return;
    }

    if ($method !== 'GET') {
        methodNotAllowed(['GET']);
        return;
    }

    // BE-HR-02: employee rows hold personal data (contact, employment). Reading them needs hr.employee.view.
    if (!userHasPermission($conn, $app_role_id, 'hr.employee.view')) {
        jsonResponse(403, 'You do not have permission to view employees');
    }

    if ($user_id) {
        getDetailEmployee($conn, $user_id, $company_id);
    } else {
        getAllEmployees($conn, $company_id, $_GET);
    }
} catch (Exception $e) {
    handleModuleException($e);
}

<?php

function assertFinanceTransactionBelongsToCompany($conn, $finance_transaction_id, $company_id): string {
    $finance_transaction_id = requireSafeIdOrNotFound($finance_transaction_id, 'Finance transaction not found');
    $escaped_id = mysqli_real_escape_string($conn, $finance_transaction_id);
    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".finance_transaction WHERE id = '$escaped_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Finance transaction not found');
    }
    return $finance_transaction_id;
}

function getAllFinanceTransactionDetails($conn, $finance_transaction_id, $company_id) {
    $finance_transaction_id = assertFinanceTransactionBelongsToCompany($conn, $finance_transaction_id, $company_id);

    $from   = APP_SCHEMA . ".finance_transaction_detail ftd
            LEFT JOIN " . APP_SCHEMA . ".account_code ac ON ac.id = ftd.account_code_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = ftd.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = ftd.updated_by";
    $result = mysqli_query($conn, "SELECT ftd.*, ac.account_code, ac.account_code_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE ftd.finance_transaction_id = '$finance_transaction_id' AND ftd.deleted_at IS NULL ORDER BY ftd.created_at ASC");

    if ($result && mysqli_num_rows($result) > 0) {
        jsonResponse(200, 'Finance transaction details found', ['data' => mysqli_fetch_all($result, MYSQLI_ASSOC)]);
    } else {
        jsonResponse(200, 'Finance transaction details found', ['data' => []]);
    }
}

function createFinanceTransactionDetail($conn, $finance_transaction_id, $input, $username, $company_id) {
    $finance_transaction_id = assertFinanceTransactionBelongsToCompany($conn, $finance_transaction_id, $company_id);

    $required = ['account_code_id', 'amount'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || (is_string($input[$field]) && trim($input[$field]) === '')) {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    $account_code_id = mysqli_real_escape_string($conn, $input['account_code_id']);
    $amount          = sqlPositiveDecimal($input['amount'], 'amount');

    $account_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".account_code WHERE id = '$account_code_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($account_check) === 0) {
        jsonResponse(404, 'Account code not found');
        return;
    }

    $memo_sql = isset($input['memo']) && trim($input['memo']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['memo']) . "'" : 'NULL';

    $finance_transaction_detail_id = generateUUID();
    $now                           = date('Y-m-d H:i:s');

    withDocumentLock($conn, APP_SCHEMA . '.finance_transaction', null, $finance_transaction_id, $company_id, ['draft', 'partially_approved'], 'Finance transaction', 'change details of',
        function ($status) use ($conn, $finance_transaction_id, $company_id, $username, $account_code_id, $amount, $memo_sql, $finance_transaction_detail_id, $now) {
            $ft_sql   = mysqli_real_escape_string($conn, $finance_transaction_id);
            $user_sql = mysqli_real_escape_string($conn, $username);

            $sql = "INSERT INTO " . APP_SCHEMA . ".finance_transaction_detail
                    (id, finance_transaction_id, account_code_id, amount, memo, created_by, created_at)
                    VALUES ('$finance_transaction_detail_id', '$ft_sql', '$account_code_id', $amount, $memo_sql, '$user_sql', '$now')";
            if (!mysqli_query($conn, $sql)) {
                throw new Exception(mysqli_error($conn));
            }

            if ($status === 'partially_approved') {
                resetFinanceApprovalSignatures($conn, APP_SCHEMA . '.finance_transaction', $finance_transaction_id, $company_id, $username, $now);
            }
            return ['code' => 201, 'message' => 'Finance transaction detail created successfully', 'data' => ['finance_transaction_detail_id' => $finance_transaction_detail_id]];
        });
}

function getDetailFinanceTransactionDetail($conn, $finance_transaction_id, $finance_transaction_detail_id, $company_id) {
    $finance_transaction_id = assertFinanceTransactionBelongsToCompany($conn, $finance_transaction_id, $company_id);

    $finance_transaction_detail_id = mysqli_real_escape_string($conn, $finance_transaction_detail_id);

    $from   = APP_SCHEMA . ".finance_transaction_detail ftd
            LEFT JOIN " . APP_SCHEMA . ".account_code ac ON ac.id = ftd.account_code_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = ftd.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = ftd.updated_by";
    $result = mysqli_query($conn, "SELECT ftd.*, ac.account_code, ac.account_code_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE ftd.id = '$finance_transaction_detail_id' AND ftd.finance_transaction_id = '$finance_transaction_id' AND ftd.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Finance transaction detail not found');
        return;
    }

    jsonResponse(200, 'Finance transaction detail found', mysqli_fetch_assoc($result));
}

function updateFinanceTransactionDetail($conn, $finance_transaction_id, $finance_transaction_detail_id, $input, $username, $company_id) {
    $finance_transaction_id = assertFinanceTransactionBelongsToCompany($conn, $finance_transaction_id, $company_id);

    $updates = [];

    if (isset($input['account_code_id'])) {
        $account_code_id = trim(mysqli_real_escape_string($conn, $input['account_code_id']));
        if ($account_code_id === '') { jsonResponse(400, 'account_code_id cannot be empty'); return; }

        $account_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".account_code WHERE id = '$account_code_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($account_check) === 0) {
            jsonResponse(404, 'Account code not found');
            return;
        }
        $updates[] = "account_code_id = '$account_code_id'";
    }

    if (isset($input['amount']) && $input['amount'] !== '') {
        $val = sqlPositiveDecimal($input['amount'], 'amount');
        $updates[] = "amount = $val";
    }

    if (array_key_exists('memo', $input)) {
        $val = trim(mysqli_real_escape_string($conn, $input['memo'] ?? ''));
        $updates[] = "memo = " . ($val === '' ? 'NULL' : "'$val'");
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '" . mysqli_real_escape_string($conn, $username) . "'";
    $updates[] = "updated_at = '$now'";

    withDocumentLock($conn, APP_SCHEMA . '.finance_transaction', null, $finance_transaction_id, $company_id, ['draft', 'partially_approved'], 'Finance transaction', 'change details of',
        function ($status) use ($conn, $finance_transaction_id, $finance_transaction_detail_id, $company_id, $username, $updates, $now) {
            $detail_sql = mysqli_real_escape_string($conn, $finance_transaction_detail_id);
            $ft_sql     = mysqli_real_escape_string($conn, $finance_transaction_id);

            $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".finance_transaction_detail WHERE id = '$detail_sql' AND finance_transaction_id = '$ft_sql' AND deleted_at IS NULL LIMIT 1");
            if (!$check || mysqli_num_rows($check) === 0) {
                return ['code' => 404, 'message' => 'Finance transaction detail not found'];
            }

            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".finance_transaction_detail SET " . implode(', ', $updates) . " WHERE id = '$detail_sql' AND finance_transaction_id = '$ft_sql'")) {
                throw new Exception(mysqli_error($conn));
            }

            if ($status === 'partially_approved') {
                resetFinanceApprovalSignatures($conn, APP_SCHEMA . '.finance_transaction', $finance_transaction_id, $company_id, $username, $now);
            }
            return ['code' => 200, 'message' => 'Finance transaction detail updated successfully'];
        });
}

function deleteFinanceTransactionDetail($conn, $finance_transaction_id, $finance_transaction_detail_id, $username, $company_id) {
    $finance_transaction_id = assertFinanceTransactionBelongsToCompany($conn, $finance_transaction_id, $company_id);

    $now = date('Y-m-d H:i:s');

    withDocumentLock($conn, APP_SCHEMA . '.finance_transaction', null, $finance_transaction_id, $company_id, ['draft', 'partially_approved'], 'Finance transaction', 'change details of',
        function ($status) use ($conn, $finance_transaction_id, $finance_transaction_detail_id, $company_id, $username, $now) {
            $detail_sql = mysqli_real_escape_string($conn, $finance_transaction_detail_id);
            $ft_sql     = mysqli_real_escape_string($conn, $finance_transaction_id);
            $user_sql   = mysqli_real_escape_string($conn, $username);

            $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".finance_transaction_detail WHERE id = '$detail_sql' AND finance_transaction_id = '$ft_sql' AND deleted_at IS NULL LIMIT 1");
            if (!$check || mysqli_num_rows($check) === 0) {
                return ['code' => 404, 'message' => 'Finance transaction detail not found'];
            }

            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".finance_transaction_detail SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now' WHERE id = '$detail_sql' AND finance_transaction_id = '$ft_sql'")) {
                throw new Exception(mysqli_error($conn));
            }

            if ($status === 'partially_approved') {
                resetFinanceApprovalSignatures($conn, APP_SCHEMA . '.finance_transaction', $finance_transaction_id, $company_id, $username, $now);
            }
            return ['code' => 200, 'message' => 'Finance transaction detail deleted successfully'];
        });
}

$finance_transaction_detail_id = route_param_or_null(5);

if ($finance_transaction_detail_id) {
    switch ($method) {
        case 'GET':
            getDetailFinanceTransactionDetail($conn, $finance_transaction_id, $finance_transaction_detail_id, $company_id);
            break;
        case 'PUT':
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            updateFinanceTransactionDetail($conn, $finance_transaction_id, $finance_transaction_detail_id, $input, $username, $company_id);
            break;
        case 'DELETE':
            deleteFinanceTransactionDetail($conn, $finance_transaction_id, $finance_transaction_detail_id, $username, $company_id);
            break;
        default:
            methodNotAllowed(['GET', 'PUT', 'DELETE']);
    }
} else {
    switch ($method) {
        case 'GET':
            getAllFinanceTransactionDetails($conn, $finance_transaction_id, $company_id);
            break;
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            createFinanceTransactionDetail($conn, $finance_transaction_id, $input, $username, $company_id);
            break;
        default:
            methodNotAllowed(['GET', 'POST']);
    }
}

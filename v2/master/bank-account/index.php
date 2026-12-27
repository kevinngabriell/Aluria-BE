<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../helpers/master_input.php'; // BE-MST-05: input array/objek ditolak 422
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/db.php'; // dbOne (BE-MST-02)
require_once __DIR__ . '/../../helpers/audit_log.php'; // BE-MST-07: audit before/after
require_once __DIR__ . '/../../helpers/general_journal.php'; // txBegin/txCommit/txRollback (BE-NIT-09)
require_once __DIR__ . '/../../helpers/cash_balance_snapshot.php'; // R2-BE-94

function getAllBankAccounts($conn, $company_id, $params) {
    $paging = resolveListPaging($params, MASTER_LIST_MAX_PAGE_SIZE);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "ba.company_id = '$company_id' AND ba.deleted_at IS NULL";
    if ($search) {
        $where .= " AND (ba.bank_number LIKE '%$search%' OR ba.bank_name LIKE '%$search%')";
    }
    if (isset($params['currency_id']) && trim($params['currency_id']) !== '') {
        $currency_id = mysqli_real_escape_string($conn, $params['currency_id']);
        $where .= " AND ba.currency_id = '$currency_id'";
    }

    $from = APP_SCHEMA . ".bank_account ba
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = ba.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = ba.updated_by";

    $result       = mysqli_query($conn, "SELECT ba.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE $where ORDER BY ba.created_at DESC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".bank_account ba WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        $data = mysqli_fetch_all($result, MYSQLI_ASSOC);
        foreach ($data as &$bank_account) {
            $bank_account['is_primary'] = (bool)(int)$bank_account['is_primary'];
            $bank_account['is_active']  = (bool)(int)$bank_account['is_active'];
        }
    } else {
        $data = [];
    }

    jsonResponse(200, 'Bank accounts found', [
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

// IBAN maksimal 34 karakter (ISO 13616). Batas ini lebih ketat daripada kolom DB (VARCHAR(50)).
const BANK_NUMBER_MAX_CHARS = 34;

function createBankAccount($conn, $input, $username, $company_id) {
    $input = requireMasterInputObject($input);
    masterTextLimits($conn, 'bank_account', $input);
    $required = ['bank_number', 'bank_name', 'currency_id'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || is_string($input[$field]) && trim($input[$field]) === '') {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    if (mb_strlen(trim($input['bank_number']), 'UTF-8') > BANK_NUMBER_MAX_CHARS) {
        jsonResponse(422, 'bank_number must be at most ' . BANK_NUMBER_MAX_CHARS . ' characters');
        return;
    }
    $bank_number = trim(mysqli_real_escape_string($conn, $input['bank_number']));
    $bank_name   = trim(mysqli_real_escape_string($conn, $input['bank_name']));
    $currency_id = mysqli_real_escape_string($conn, $input['currency_id']);

    $bank_branch_sql = isset($input['bank_branch']) && trim($input['bank_branch']) !== ''
        ? "'" . mysqli_real_escape_string($conn, trim($input['bank_branch'])) . "'"
        : 'NULL';

    $currency_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".currency WHERE id = '$currency_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($currency_check) === 0) {
        jsonResponse(404, 'Currency not found');
        return;
    }

    $account_code_id_sql = 'NULL';
    if (isset($input['account_code_id']) && trim($input['account_code_id']) !== '') {
        $account_code_id = mysqli_real_escape_string($conn, $input['account_code_id']);
        $account_check   = mysqli_query($conn, "SELECT account_type FROM " . APP_SCHEMA . ".account_code WHERE id = '$account_code_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($account_check) === 0) {
            jsonResponse(404, 'Account code not found');
            return;
        }
        if (mysqli_fetch_assoc($account_check)['account_type'] !== 'asset') {
            jsonResponse(400, 'account_code_id must reference an account_type=asset account');
            return;
        }
        $account_code_id_sql = "'$account_code_id'";
    }

    $is_primary = !empty($input['is_primary']) ? 1 : 0;

    $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".bank_account WHERE company_id = '$company_id' AND bank_number = '$bank_number' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($dup) > 0) {
        jsonResponse(409, 'Bank account already exists');
        return;
    }

    $bank_account_id = generateUUID();
    $now             = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".bank_account
            (id, company_id, bank_number, bank_name, bank_branch, currency_id, account_code_id, is_primary, created_by, created_at)
            VALUES ('$bank_account_id', '$company_id', '$bank_number', '$bank_name', $bank_branch_sql, '$currency_id', $account_code_id_sql, $is_primary, '$username', '$now')";

    // BE-NIT-09: rekening primary hanya satu per company, jadi flag rekening lain direset dalam transaksi yang sama.
    txBegin($conn);
    try {
        if ($is_primary === 1) {
            clearOtherPrimaryBankAccounts($conn, $company_id, $username, null);
        }
        mysqli_query($conn, $sql);
        txCommit($conn);
    } catch (Throwable $e) {
        txRollback($conn);
        throw $e;
    }
    insertAuditLog($conn, $company_id, 'bank_account', $bank_account_id, 'created', $username);
    jsonResponse(201, 'Bank account created successfully', ['bank_account_id' => $bank_account_id]);
}

function getDetailBankAccount($conn, $bank_account_id, $company_id) {
    $bank_account_id = mysqli_real_escape_string($conn, $bank_account_id);

    $from   = APP_SCHEMA . ".bank_account ba
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = ba.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = ba.updated_by";
    $result = mysqli_query($conn, "SELECT ba.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE ba.id = '$bank_account_id' AND ba.company_id = '$company_id' AND ba.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Bank account not found');
        return;
    }

    $bank_account = mysqli_fetch_assoc($result);
    $bank_account['is_primary'] = (bool)(int)$bank_account['is_primary'];
    $bank_account['is_active']  = (bool)(int)$bank_account['is_active'];

    jsonResponse(200, 'Bank account found', $bank_account);
}

function updateBankAccount($conn, $bank_account_id, $input, $username, $company_id) {
    $input = requireMasterInputObject($input);
    masterTextLimits($conn, 'bank_account', $input);
    $raw_bank_account_id = (string)$bank_account_id; // parameter query memakai nilai mentah, bukan hasil escape
    $bank_account_id = mysqli_real_escape_string($conn, $bank_account_id);

    $check = mysqli_query($conn, "SELECT currency_id FROM " . APP_SCHEMA . ".bank_account WHERE id = '$bank_account_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (!$check || mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Bank account not found');
        return;
    }
    $current_currency_id = (string)mysqli_fetch_assoc($check)['currency_id'];

    $updates = [];

    if (isset($input['bank_number'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['bank_number']));
        if ($val === '') { jsonResponse(400, 'bank_number cannot be empty'); return; }
        if (mb_strlen($val, 'UTF-8') > BANK_NUMBER_MAX_CHARS) {
            jsonResponse(422, 'bank_number must be at most ' . BANK_NUMBER_MAX_CHARS . ' characters');
            return;
        }
        $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".bank_account WHERE company_id = '$company_id' AND bank_number = '$val' AND id != '$bank_account_id' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($dup) > 0) {
            jsonResponse(409, 'Bank account already exists');
            return;
        }
        $updates[] = "bank_number = '$val'";
    }

    if (isset($input['bank_name'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['bank_name']));
        if ($val === '') { jsonResponse(400, 'bank_name cannot be empty'); return; }
        $updates[] = "bank_name = '$val'";
    }

    if (array_key_exists('bank_branch', $input)) {
        $val = isset($input['bank_branch']) && trim($input['bank_branch']) !== ''
            ? "'" . mysqli_real_escape_string($conn, trim($input['bank_branch'])) . "'"
            : 'NULL';
        $updates[] = "bank_branch = $val";
    }

    if (isset($input['currency_id'])) {
        $currency_id = mysqli_real_escape_string($conn, $input['currency_id']);
        $currency_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".currency WHERE id = '$currency_id' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($currency_check) === 0) {
            jsonResponse(404, 'Currency not found');
            return;
        }
        // BE-MST-09: kirim ulang mata uang yang sama tetap boleh. Hanya perubahan yang dikunci.
        if ((string)$input['currency_id'] !== $current_currency_id) {
            $usage = bankAccountUsage($conn, $raw_bank_account_id);
            if ($usage) {
                jsonResponse(409, 'Mata uang rekening tidak bisa diubah karena rekening sudah dipakai: '
                    . implode(', ', $usage) . '. Buat rekening baru untuk mata uang lain.',
                    ['usage' => $usage, 'suggestion' => 'create a new bank account in the new currency']);
                return;
            }
        }
        $updates[] = "currency_id = '$currency_id'";
    }

    $makes_primary = false;
    if (isset($input['is_primary'])) {
        $is_primary = !empty($input['is_primary']) ? 1 : 0;
        $updates[] = "is_primary = $is_primary";
        $makes_primary = $is_primary === 1;
    }

    // BE-MST-02: arsip rekening (nonaktif) sebagai pengganti hapus kalau rekening sudah punya transaksi.
    // Rekening nonaktif tetap tampil di laporan kas dan saldo, tapi tidak dipakai untuk voucher/pelunasan baru.
    if (array_key_exists('is_active', $input)) {
        $is_active = filter_var($input['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($is_active === null) {
            jsonResponse(400, 'is_active must be a boolean');
            return;
        }
        $updates[] = 'is_active = ' . ($is_active ? 1 : 0);
    }

    if (array_key_exists('account_code_id', $input)) {
        if ($input['account_code_id'] === null || trim((string)$input['account_code_id']) === '') {
            $updates[] = "account_code_id = NULL";
        } else {
            $new_account_code_id = mysqli_real_escape_string($conn, $input['account_code_id']);
            $account_check = mysqli_query($conn, "SELECT account_type FROM " . APP_SCHEMA . ".account_code WHERE id = '$new_account_code_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
            if (mysqli_num_rows($account_check) === 0) {
                jsonResponse(404, 'Account code not found');
                return;
            }
            if (mysqli_fetch_assoc($account_check)['account_type'] !== 'asset') {
                jsonResponse(400, 'account_code_id must reference an account_type=asset account');
                return;
            }
            $updates[] = "account_code_id = '$new_account_code_id'";
        }
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '$username'";
    $updates[] = "updated_at = '$now'";

    // BE-MST-07: rekening bank tujuan transfer adalah vektor fraud klasik, jadi perubahannya dicatat before/after.
    $audit_fields = ['bank_number', 'bank_name', 'bank_branch', 'currency_id', 'account_code_id', 'is_primary', 'is_active'];
    $before = readAuditFields($conn, 'bank_account', $raw_bank_account_id, $company_id, $audit_fields);
    // BE-NIT-09: lihat createBankAccount. Reset rekening primary lain dan update rekening ini harus satu transaksi.
    txBegin($conn);
    try {
        if ($makes_primary) {
            clearOtherPrimaryBankAccounts($conn, $company_id, $username, $raw_bank_account_id);
        }
        mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".bank_account SET " . implode(', ', $updates) . " WHERE id = '$bank_account_id' AND company_id = '$company_id'");
        // R2-BE-94: perubahan mata uang rekening mengubah kurs seluruh voucher rekening ini, jadi snapshot dibangun ulang.
        cashBalanceRebuildIfBuilt($conn, $company_id);
        txCommit($conn);
    } catch (Throwable $e) {
        txRollback($conn);
        throw $e;
    }
    $after = readAuditFields($conn, 'bank_account', $raw_bank_account_id, $company_id, $audit_fields);
    insertAuditLog($conn, $company_id, 'bank_account', $raw_bank_account_id, 'updated', $username, null, auditFieldDiff($before, $after));
    jsonResponse(200, 'Bank account updated successfully');
}

// BE-NIT-09: rekening default dokumen harus satu per company. Mengosongkan flag primary rekening lain
// dan mencatat tiap perubahannya di audit log. Dipanggil di dalam transaksi penulisan rekening primary.
function clearOtherPrimaryBankAccounts($conn, $company_id, string $username, ?string $except_id): void {
    $params = [(string)$company_id];
    $where  = "company_id = ? AND is_primary = 1 AND deleted_at IS NULL";
    if ($except_id !== null) {
        $where    .= " AND id <> ?";
        $params[]  = $except_id;
    }

    $others = dbAll($conn, "SELECT id FROM " . APP_SCHEMA . ".bank_account WHERE $where", $params);
    if (!$others) {
        return;
    }
    dbExec($conn, "UPDATE " . APP_SCHEMA . ".bank_account SET is_primary = 0, updated_by = ?, updated_at = ? WHERE $where",
        array_merge([$username, date('Y-m-d H:i:s')], $params));
    foreach ($others as $other) {
        insertAuditLog($conn, $company_id, 'bank_account', $other['id'], 'updated', $username, null,
            auditFieldDiff(['is_primary' => 1], ['is_primary' => 0]));
    }
}

// BE-MST-02 / BE-MST-09: daftar pemakaian rekening (voucher kas/bank dan pelunasan). Rekening yang
// sudah dipakai tidak boleh dihapus, dan mata uangnya tidak boleh diganti: semua mutasi historisnya
// akan ditafsirkan ulang dan saldo buku kas berubah nilai.
function bankAccountUsage($conn, string $raw_bank_account_id): array {
    $usage = [];
    $voucher_count = dbOne($conn, "SELECT COUNT(*) AS n FROM " . APP_SCHEMA . ".finance_transaction
        WHERE bank_account_id = ? AND deleted_at IS NULL", [$raw_bank_account_id]);
    if ((int)($voucher_count['n'] ?? 0) > 0) $usage[] = 'voucher kas/bank (' . (int)$voucher_count['n'] . ')';
    $payment_count = dbOne($conn, "SELECT COUNT(*) AS n FROM " . APP_SCHEMA . ".finance_payment
        WHERE bank_account_id = ? AND deleted_at IS NULL", [$raw_bank_account_id]);
    if ((int)($payment_count['n'] ?? 0) > 0) $usage[] = 'pelunasan (' . (int)$payment_count['n'] . ')';
    return $usage;
}

function deleteBankAccount($conn, $bank_account_id, $username, $company_id) {
    $raw_bank_account_id = (string)$bank_account_id; // parameter query memakai nilai mentah, bukan hasil escape
    $bank_account_id = mysqli_real_escape_string($conn, $bank_account_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".bank_account WHERE id = '$bank_account_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Bank account not found');
        return;
    }

    // BE-MST-02: rekening yang sudah punya transaksi tidak boleh dihapus. Transaksi di buku kas
    // dan pelunasan akan kehilangan rekening induknya dan keluar dari laporan kas.
    $usage = bankAccountUsage($conn, $raw_bank_account_id);
    if ($usage) {
        jsonResponse(409, 'Rekening bank tidak bisa dihapus karena sudah dipakai: ' . implode(', ', $usage)
            . '. Rekening dengan transaksi tidak bisa dihapus. Nonaktifkan rekening (is_active = false) sebagai gantinya.',
            ['usage' => $usage, 'suggestion' => 'set is_active = false']);
        return;
    }

    $now = date('Y-m-d H:i:s');

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".bank_account SET deleted_at = '$now', updated_by = '$username', updated_at = '$now' WHERE id = '$bank_account_id' AND company_id = '$company_id'");
    insertAuditLog($conn, $company_id, 'bank_account', $raw_bank_account_id, 'deleted', $username);
    jsonResponse(200, 'Bank account deleted successfully');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
requireMasterView(getConn(), $authUser['app_role_id'] ?? null, 'master.bank_account.view', $_SERVER['REQUEST_METHOD']);
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$username    = currentActorId($authUser);
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$bank_account_id = !empty(route_action()) ? route_action() : null;

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($bank_account_id) {
        switch ($method) {
            case 'GET':
                getDetailBankAccount($conn, $bank_account_id, $company_id);
                break;
            case 'PUT':
                if (!userHasPermission($conn, $app_role_id, 'master.bank_account.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateBankAccount($conn, $bank_account_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                if (!userHasPermission($conn, $app_role_id, 'master.bank_account.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                deleteBankAccount($conn, $bank_account_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllBankAccounts($conn, $company_id, $_GET);
                break;
            case 'POST':
                if (!userHasPermission($conn, $app_role_id, 'master.bank_account.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createBankAccount($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}

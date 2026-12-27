<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../helpers/master_input.php'; // BE-MST-05: input array/objek ditolak 422
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/general_journal.php'; // DEFAULT_ACCOUNT_FLAG_COLUMNS, dbOne, txBegin/txCommit/txRollback (BE-MST-02, BE-MST-04)
require_once __DIR__ . '/../../helpers/audit_log.php';   // BE-MST-07: audit before/after
require_once __DIR__ . '/../../helpers/master_import.php'; // BE-GAP-03: POST /account-code/import

function getAllAccountCodes($conn, $company_id, $params) {
    $paging = resolveListPaging($params, MASTER_LIST_MAX_PAGE_SIZE);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "ac.company_id = '$company_id' AND ac.deleted_at IS NULL";
    if ($search) {
        $where .= " AND (ac.account_code LIKE '%$search%' OR ac.account_code_name LIKE '%$search%')";
    }
    if (isset($params['account_type']) && in_array($params['account_type'], ['asset', 'liability', 'equity', 'revenue', 'expense'], true)) {
        $account_type = mysqli_real_escape_string($conn, $params['account_type']);
        $where .= " AND ac.account_type = '$account_type'";
    }

    $from = APP_SCHEMA . ".account_code ac
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = ac.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = ac.updated_by";

    $result       = mysqli_query($conn, "SELECT ac.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE $where ORDER BY ac.created_at DESC, ac.account_code ASC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".account_code ac WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        $data = mysqli_fetch_all($result, MYSQLI_ASSOC);
        foreach ($data as &$account_code) {
            $account_code['is_active'] = (bool)(int)$account_code['is_active'];
            foreach (DEFAULT_ACCOUNT_FLAGS as $flag) {
                $account_code[$flag] = (bool)(int)$account_code[$flag];
            }
        }
    } else {
        $data = [];
    }

    jsonResponse(200, 'Account codes found', [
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

// R2-BE-96: flag diskon pelunasan, PPh, dan biaya bank juga bisa diatur di sini (sebelumnya hanya lewat DB).
// Selisih kurs boleh akun revenue atau expense (satu akun dipakai untuk laba dan rugi kurs).
const DEFAULT_ACCOUNT_FLAGS = ['is_default_receivable', 'is_default_payable', 'is_default_sales_revenue', 'is_default_purchase_expense',
    'is_default_payment_discount', 'is_default_withholding_receivable', 'is_default_withholding_payable', 'is_default_bank_fee', 'is_default_customer_advance', 'is_default_exchange_difference'];
const DEFAULT_ACCOUNT_FLAG_TYPES = [
    'is_default_receivable'              => 'asset',
    'is_default_payable'                 => 'liability',
    'is_default_sales_revenue'           => 'revenue',
    'is_default_purchase_expense'        => 'expense',
    'is_default_payment_discount'        => 'expense', // hanya diskon supplier; diskon pelanggan: role 'sales_discount'
    'is_default_withholding_receivable'  => 'asset',
    'is_default_withholding_payable'     => 'liability',
    'is_default_bank_fee'                => 'expense',
    'is_default_customer_advance'        => 'liability',
    'is_default_exchange_difference'     => ['revenue', 'expense'],
];

// Only one account per company can hold a given default-account flag (e.g. one
// "default receivable" account) — clears the flag off every other account first.
// BE-MST-04: wajib dipanggil di dalam txBegin() setelah lockCompanyAccountCodes().
function setSingleDefaultAccountFlag($conn, $company_id, $flag_column, $account_code_id) {
    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".account_code SET $flag_column = 0
            WHERE company_id = '$company_id' AND id != '$account_code_id'");
}

// BE-MST-04: penulisan akun berjalan dalam satu transaksi dengan kunci semua baris akun perusahaan.
// Tanpa kunci ini, dua request paralel bisa sama-sama mereset lalu memasang default flag, sehingga
// hasilnya dua default atau nol default. Kunci per perusahaan juga menjaga pengecekan parent tetap konsisten.
function lockCompanyAccountCodes($conn, $company_id): void {
    dbAll($conn, "SELECT id FROM " . APP_SCHEMA . ".account_code WHERE company_id = ? FOR UPDATE", [$company_id]);
}

// BE-MST-04: jumlah posting (kas/bank dan jurnal umum) yang memakai akun ini. Dipakai untuk menolak ganti tipe.
function accountCodePostingCount($conn, string $account_code_id): int {
    $row = dbOne($conn, "SELECT
            (SELECT COUNT(*) FROM " . APP_SCHEMA . ".finance_transaction_detail ftd
                JOIN " . APP_SCHEMA . ".finance_transaction ft ON ft.id = ftd.finance_transaction_id
                WHERE ftd.account_code_id = ? AND ftd.deleted_at IS NULL AND ft.deleted_at IS NULL)
          + (SELECT COUNT(*) FROM " . APP_SCHEMA . ".general_journal_detail gjd
                JOIN " . APP_SCHEMA . ".general_journal gj ON gj.id = gjd.general_journal_id
                WHERE gjd.account_code_id = ? AND gjd.deleted_at IS NULL AND gj.deleted_at IS NULL) AS n",
        [$account_code_id, $account_code_id]);
    return (int)($row['n'] ?? 0);
}

// BE-MST-04: parent tidak boleh akun itu sendiri atau salah satu keturunannya. Telusuri ancestor parent
// sampai root. Batas kedalaman mencegah loop kalau data lama sudah terlanjur membentuk siklus.
function isAccountCodeParentCycle($conn, string $company_id, string $account_code_id, string $parent_id): bool {
    if ($parent_id === $account_code_id) return true;
    $current = $parent_id;
    for ($depth = 0; $depth < 100; $depth++) {
        $row = dbOne($conn, "SELECT parent_account_code_id FROM " . APP_SCHEMA . ".account_code
            WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$current, $company_id]);
        if (!$row || $row['parent_account_code_id'] === null) return false;
        if ($row['parent_account_code_id'] === $account_code_id) return true;
        $current = $row['parent_account_code_id'];
    }
    return true; // kedalaman tidak wajar: anggap siklus
}

// Kesalahan aturan akun. Ditangkap di fungsi pemanggil supaya transaksi bisa di-rollback dulu.
class AccountCodeRuleException extends Exception {
    public function __construct(public int $status, string $message) {
        parent::__construct($message);
    }
}

function createAccountCode($conn, $input, $username, $company_id) {
    $input = requireMasterInputObject($input);
    masterTextLimits($conn, 'account_code', $input);
    $required = ['account_code', 'account_code_name', 'account_type'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || is_string($input[$field]) && trim($input[$field]) === '') {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    if (!in_array($input['account_type'], ['asset', 'liability', 'equity', 'revenue', 'expense'], true)) {
        jsonResponse(400, 'account_type must be asset, liability, equity, revenue, or expense');
        return;
    }

    $account_code      = trim(mysqli_real_escape_string($conn, $input['account_code']));
    $account_code_name = trim(mysqli_real_escape_string($conn, $input['account_code_name']));
    $account_type      = mysqli_real_escape_string($conn, $input['account_type']);

    $account_code_name_alias_sql = isset($input['account_code_name_alias']) && trim($input['account_code_name_alias']) !== ''
        ? "'" . mysqli_real_escape_string($conn, trim($input['account_code_name_alias'])) . "'"
        : 'NULL';

    $is_active = isset($input['is_active']) ? (!empty($input['is_active']) ? 1 : 0) : 1;

    $default_flag_values = [];
    foreach (DEFAULT_ACCOUNT_FLAGS as $flag) {
        $default_flag_values[$flag] = isset($input[$flag]) && !empty($input[$flag]) ? 1 : 0;
        if ($default_flag_values[$flag] === 1 && !in_array($input['account_type'], (array)DEFAULT_ACCOUNT_FLAG_TYPES[$flag], true)) {
            jsonResponse(400, "$flag can only be set on an account_type=" . implode('/', (array)DEFAULT_ACCOUNT_FLAG_TYPES[$flag]) . ' account');
            return;
        }
    }

    $account_code_id = generateUUID();
    $now             = date('Y-m-d H:i:s');

    txBegin($conn);
    try {
        lockCompanyAccountCodes($conn, $company_id);

        $parent_account_code_id_sql = 'NULL';
        if (isset($input['parent_account_code_id']) && trim($input['parent_account_code_id']) !== '') {
            $parent_account_code_id = mysqli_real_escape_string($conn, $input['parent_account_code_id']);
            $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".account_code WHERE id = '$parent_account_code_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
            if (mysqli_num_rows($check) === 0) {
                throw new AccountCodeRuleException(404, 'Parent account code not found');
            }
            $parent_account_code_id_sql = "'$parent_account_code_id'";
        }

        $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".account_code WHERE company_id = '$company_id' AND account_code = '$account_code' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($dup) > 0) {
            throw new AccountCodeRuleException(409, 'Account code already exists');
        }

        $flag_columns = implode(', ', DEFAULT_ACCOUNT_FLAGS);
        $flag_values  = implode(', ', $default_flag_values);

        $sql = "INSERT INTO " . APP_SCHEMA . ".account_code
                (id, company_id, account_code, account_code_name, account_code_name_alias, account_type, parent_account_code_id, is_active, $flag_columns, created_by, created_at)
                VALUES ('$account_code_id', '$company_id', '$account_code', '$account_code_name', $account_code_name_alias_sql, '$account_type', $parent_account_code_id_sql, $is_active, $flag_values, '$username', '$now')";

        mysqli_query($conn, $sql);
        foreach (DEFAULT_ACCOUNT_FLAGS as $flag) {
            if ($default_flag_values[$flag] === 1) {
                setSingleDefaultAccountFlag($conn, $company_id, $flag, $account_code_id);
            }
        }
        // BE-MST-07: pembuatan akun dicatat dalam transaksi yang sama.
        insertAuditLog($conn, $company_id, 'account_code', $account_code_id, 'created', $username);
        txCommit($conn);
    } catch (AccountCodeRuleException $e) {
        txRollback($conn);
        jsonResponse($e->status, $e->getMessage());
        return;
    } catch (Throwable $e) {
        txRollback($conn);
        throw $e;
    }
    jsonResponse(201, 'Account code created successfully', ['account_code_id' => $account_code_id]);
}

function getDetailAccountCode($conn, $account_code_id, $company_id) {
    $account_code_id = mysqli_real_escape_string($conn, $account_code_id);

    $from   = APP_SCHEMA . ".account_code ac
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = ac.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = ac.updated_by";
    $result = mysqli_query($conn, "SELECT ac.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $from WHERE ac.id = '$account_code_id' AND ac.company_id = '$company_id' AND ac.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Account code not found');
        return;
    }

    $account_code = mysqli_fetch_assoc($result);
    $account_code['is_active'] = (bool)(int)$account_code['is_active'];
    foreach (DEFAULT_ACCOUNT_FLAGS as $flag) {
        $account_code[$flag] = (bool)(int)$account_code[$flag];
    }

    jsonResponse(200, 'Account code found', $account_code);
}

function updateAccountCode($conn, $account_code_id, $input, $username, $company_id) {
    $input = requireMasterInputObject($input);
    masterTextLimits($conn, 'account_code', $input);
    $raw_account_code_id = (string)$account_code_id; // readAuditFields memakai prepared statement
    $account_code_id = mysqli_real_escape_string($conn, $account_code_id);

    txBegin($conn);
    try {
        lockCompanyAccountCodes($conn, $company_id);

        $check = mysqli_query($conn, "SELECT account_type FROM " . APP_SCHEMA . ".account_code WHERE id = '$account_code_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($check) === 0) {
            throw new AccountCodeRuleException(404, 'Account code not found');
        }
        $existing_account_type = mysqli_fetch_assoc($check)['account_type'];

        $updates = [];

        if (isset($input['account_code'])) {
            $val = trim(mysqli_real_escape_string($conn, $input['account_code']));
            if ($val === '') throw new AccountCodeRuleException(400, 'account_code cannot be empty');
            $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".account_code WHERE company_id = '$company_id' AND account_code = '$val' AND id != '$account_code_id' AND deleted_at IS NULL LIMIT 1");
            if (mysqli_num_rows($dup) > 0) {
                throw new AccountCodeRuleException(409, 'Account code already exists');
            }
            $updates[] = "account_code = '$val'";
        }

        if (isset($input['account_code_name'])) {
            $val = trim(mysqli_real_escape_string($conn, $input['account_code_name']));
            if ($val === '') throw new AccountCodeRuleException(400, 'account_code_name cannot be empty');
            $updates[] = "account_code_name = '$val'";
        }

        if (array_key_exists('account_code_name_alias', $input)) {
            $val = isset($input['account_code_name_alias']) && trim($input['account_code_name_alias']) !== ''
                ? "'" . mysqli_real_escape_string($conn, trim($input['account_code_name_alias'])) . "'"
                : 'NULL';
            $updates[] = "account_code_name_alias = $val";
        }

        // BE-MST-04: tipe tidak boleh berubah kalau akun sudah punya posting. Saldo historis
        // akan ikut berpindah kelas (misal expense menjadi asset) dan laporan lama tidak cocok lagi.
        $resulting_account_type = $existing_account_type;
        $type_changed           = false;
        if (isset($input['account_type'])) {
            if (!in_array($input['account_type'], ['asset', 'liability', 'equity', 'revenue', 'expense'], true)) {
                throw new AccountCodeRuleException(400, 'account_type must be asset, liability, equity, revenue, or expense');
            }
            $type_changed = $input['account_type'] !== $existing_account_type;
            if ($type_changed && accountCodePostingCount($conn, $account_code_id) > 0) {
                throw new AccountCodeRuleException(409, 'Tipe akun tidak bisa diubah karena akun sudah punya transaksi. Buat akun baru sebagai gantinya.');
            }
            $resulting_account_type = $input['account_type'];
            $account_type = mysqli_real_escape_string($conn, $input['account_type']);
            $updates[] = "account_type = '$account_type'";
        }

        if (array_key_exists('parent_account_code_id', $input)) {
            if ($input['parent_account_code_id'] === null || trim((string)$input['parent_account_code_id']) === '') {
                $updates[] = "parent_account_code_id = NULL";
            } else {
                $parent_account_code_id = mysqli_real_escape_string($conn, $input['parent_account_code_id']);
                $parent_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".account_code WHERE id = '$parent_account_code_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
                if (mysqli_num_rows($parent_check) === 0) {
                    throw new AccountCodeRuleException(404, 'Parent account code not found');
                }
                // BE-MST-04: parent tidak boleh diri sendiri atau membentuk siklus di tree akun.
                if (isAccountCodeParentCycle($conn, $company_id, $account_code_id, (string)$input['parent_account_code_id'])) {
                    throw new AccountCodeRuleException(400, 'Parent tidak boleh akun itu sendiri atau turunannya');
                }
                $updates[] = "parent_account_code_id = '$parent_account_code_id'";
            }
        }

        if (isset($input['is_active'])) {
            $is_active = !empty($input['is_active']) ? 1 : 0;
            $updates[] = "is_active = $is_active";
        }

        $flags_to_set_exclusive = [];
        foreach (DEFAULT_ACCOUNT_FLAGS as $flag) {
            if (isset($input[$flag])) {
                $value = !empty($input[$flag]) ? 1 : 0;
                if ($value === 1 && !in_array($resulting_account_type, (array)DEFAULT_ACCOUNT_FLAG_TYPES[$flag], true)) {
                    throw new AccountCodeRuleException(400, "$flag can only be set on an account_type=" . implode('/', (array)DEFAULT_ACCOUNT_FLAG_TYPES[$flag]) . ' account');
                }
                $updates[] = "$flag = $value";
                if ($value === 1) {
                    $flags_to_set_exclusive[] = $flag;
                }
            }
        }

        // BE-MST-04: saat tipe berubah, default flag yang tidak cocok dengan tipe baru dilepas.
        if ($type_changed) {
            foreach (DEFAULT_ACCOUNT_FLAG_TYPES as $flag => $required_type) {
                if (!isset($input[$flag]) && !in_array($resulting_account_type, (array)$required_type, true)) {
                    $updates[] = "$flag = 0";
                }
            }
        }

        if (empty($updates)) {
            throw new AccountCodeRuleException(400, 'No fields provided for update');
        }

        $now = date('Y-m-d H:i:s');
        $updates[] = "updated_by = '$username'";
        $updates[] = "updated_at = '$now'";

        // BE-MST-07: perubahan akun (kode, tipe, parent, status, flag default) dicatat before/after.
        $audit_fields = array_merge(['account_code', 'account_code_name', 'account_code_name_alias', 'account_type',
            'parent_account_code_id', 'is_active'], DEFAULT_ACCOUNT_FLAGS);
        $before = readAuditFields($conn, 'account_code', $raw_account_code_id, $company_id, $audit_fields);
        mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".account_code SET " . implode(', ', $updates) . " WHERE id = '$account_code_id' AND company_id = '$company_id'");
        foreach ($flags_to_set_exclusive as $flag) {
            setSingleDefaultAccountFlag($conn, $company_id, $flag, $account_code_id);
        }
        $after = readAuditFields($conn, 'account_code', $raw_account_code_id, $company_id, $audit_fields);
        insertAuditLog($conn, $company_id, 'account_code', $raw_account_code_id, 'updated', $username, null, auditFieldDiff($before, $after));
        txCommit($conn);
    } catch (AccountCodeRuleException $e) {
        txRollback($conn);
        jsonResponse($e->status, $e->getMessage());
        return;
    } catch (Throwable $e) {
        txRollback($conn);
        throw $e;
    }
    jsonResponse(200, 'Account code updated successfully');
}

// BE-MST-02: alasan kenapa akun tidak boleh dihapus. Kosong berarti aman dihapus.
// Hapus lunak akan membuat saldonya hilang dari neraca, laba rugi, dan buku besar tanpa jejak.
// Akun yang sudah dipakai cukup dinonaktifkan (is_active = 0). Akun nonaktif tetap tampil di laporan.
function accountCodeDeleteBlockers($conn, $company_id, string $account_code_id): array {
    $blockers = [];
    $counts = [
        'transaksi kas/bank'  => "SELECT COUNT(*) AS n FROM " . APP_SCHEMA . ".finance_transaction_detail ftd
            JOIN " . APP_SCHEMA . ".finance_transaction ft ON ft.id = ftd.finance_transaction_id
            WHERE ftd.account_code_id = ? AND ftd.deleted_at IS NULL AND ft.deleted_at IS NULL",
        'jurnal umum'         => "SELECT COUNT(*) AS n FROM " . APP_SCHEMA . ".general_journal_detail gjd
            JOIN " . APP_SCHEMA . ".general_journal gj ON gj.id = gjd.general_journal_id
            WHERE gjd.account_code_id = ? AND gjd.deleted_at IS NULL AND gj.deleted_at IS NULL",
        'sub-akun'            => "SELECT COUNT(*) AS n FROM " . APP_SCHEMA . ".account_code
            WHERE parent_account_code_id = ? AND deleted_at IS NULL",
        'rekening bank'       => "SELECT COUNT(*) AS n FROM " . APP_SCHEMA . ".bank_account
            WHERE account_code_id = ? AND deleted_at IS NULL",
        // Sisi bank voucher dihitung dari rekening, termasuk rekening yang sudah dihapus (reports/balance-sheet).
        'voucher lewat rekening bank' => "SELECT COUNT(*) AS n FROM " . APP_SCHEMA . ".finance_transaction ft
            JOIN " . APP_SCHEMA . ".bank_account ba ON ba.id = ft.bank_account_id
            WHERE ba.account_code_id = ? AND ft.deleted_at IS NULL",
    ];
    foreach ($counts as $label => $sql) {
        $n = (int)(dbOne($conn, $sql, [$account_code_id])['n'] ?? 0);
        if ($n > 0) $blockers[] = "$label ($n)";
    }

    $flag_row = dbOne($conn, "SELECT " . implode(', ', DEFAULT_ACCOUNT_FLAG_COLUMNS) . "
        FROM " . APP_SCHEMA . ".account_code WHERE id = ? AND company_id = ? LIMIT 1", [$account_code_id, $company_id]);
    foreach (DEFAULT_ACCOUNT_FLAG_COLUMNS as $flag) {
        if ($flag_row && (int)$flag_row[$flag] === 1) $blockers[] = "akun default ($flag)";
    }
    return $blockers;
}

function deleteAccountCode($conn, $account_code_id, $username, $company_id) {
    $raw_account_code_id = (string)$account_code_id; // parameter query memakai nilai mentah, bukan hasil escape
    $account_code_id = mysqli_real_escape_string($conn, $account_code_id);

    $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".account_code WHERE id = '$account_code_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($check) === 0) {
        jsonResponse(404, 'Account code not found');
        return;
    }

    $blockers = accountCodeDeleteBlockers($conn, $company_id, $raw_account_code_id);
    if ($blockers) {
        jsonResponse(409, 'Akun tidak bisa dihapus karena sudah dipakai: ' . implode(', ', $blockers)
            . '. Nonaktifkan akun (is_active = 0) sebagai gantinya.', ['blockers' => $blockers]);
        return;
    }

    $now = date('Y-m-d H:i:s');

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".account_code SET deleted_at = '$now', updated_by = '$username', updated_at = '$now' WHERE id = '$account_code_id' AND company_id = '$company_id'");
    insertAuditLog($conn, $company_id, 'account_code', $raw_account_code_id, 'deleted', $username);
    jsonResponse(200, 'Account code deleted successfully');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
requireMasterView(getConn(), $authUser['app_role_id'] ?? null, 'master.account_code.view', $_SERVER['REQUEST_METHOD']);
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$username    = currentActorId($authUser);
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$account_code_id = !empty(route_action()) ? route_action() : null;

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    // BE-GAP-03: import CSV akun (dry-run dulu, commit hanya bila seluruh baris valid).
    if ($method === 'POST' && $account_code_id === 'import') {
        if (!userHasPermission($conn, $app_role_id, 'master.account_code.manage')) {
            jsonResponse(403, 'You do not have permission to manage this master data');
        }
        handleMasterCsvImport($conn, 'account_code', json_decode(file_get_contents('php://input'), true) ?? [], $company_id, $username);
    } elseif ($account_code_id) {
        switch ($method) {
            case 'GET':
                getDetailAccountCode($conn, $account_code_id, $company_id);
                break;
            case 'PUT':
                if (!userHasPermission($conn, $app_role_id, 'master.account_code.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateAccountCode($conn, $account_code_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                if (!userHasPermission($conn, $app_role_id, 'master.account_code.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                deleteAccountCode($conn, $account_code_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllAccountCodes($conn, $company_id, $_GET);
                break;
            case 'POST':
                if (!userHasPermission($conn, $app_role_id, 'master.account_code.manage')) {
                    jsonResponse(403, 'You do not have permission to manage this master data');
                }
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createAccountCode($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}

<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../helpers/pagination.php';
require_once __DIR__ . '/../../helpers/document_state.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/audit_log.php';
require_once __DIR__ . '/../../helpers/dual_approval.php';
require_once __DIR__ . '/../../helpers/notification.php';
require_once __DIR__ . '/../../helpers/approval_step_up.php';
require_once __DIR__ . '/../../helpers/finance_transaction_journal.php';
require_once __DIR__ . '/../../helpers/finance_void.php';
require_once __DIR__ . '/../../helpers/cash_balance_snapshot.php'; // R2-BE-94: snapshot saldo kas per bulan
require_once __DIR__ . '/../../helpers/document_common.php'; // getCompanyCode, romanMonthLabel (R2-BE-96)
require_once __DIR__ . '/../../helpers/document_number.php'; // nomor voucher otomatis (R2-BE-96)
require_once __DIR__ . '/../../helpers/customer_advance.php'; // uang muka pelanggan (R2-BE-96)

function getAllFinanceTransactions($conn, $company_id, $params) {
    // BE-TRX-28: paging seragam lewat resolveListPaging (maks 15 per halaman; limit=all dibatasi LIST_ALL_MAX_ROWS).
    $paging = resolveListPaging($params);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "ft.company_id = '$company_id' AND ft.deleted_at IS NULL";
    if ($search !== '') {
        $where .= " AND (ft.voucher_number LIKE '$search%' OR ft.payee LIKE '%$search%')";
    }
    if (isset($params['bank_account_id']) && trim($params['bank_account_id']) !== '') {
        $bank_account_id = mysqli_real_escape_string($conn, $params['bank_account_id']);
        $where .= " AND ft.bank_account_id = '$bank_account_id'";
    }
    if (isset($params['finance_category_id']) && trim($params['finance_category_id']) !== '') {
        $finance_category_id = mysqli_real_escape_string($conn, $params['finance_category_id']);
        $where .= " AND ft.finance_category_id = '$finance_category_id'";
    }
    if (isset($params['transaction_status']) && trim($params['transaction_status']) !== '') {
        $transaction_status = mysqli_real_escape_string($conn, $params['transaction_status']);
        $where .= " AND ft.transaction_status = '$transaction_status'";
    }

    $from = APP_SCHEMA . ".finance_transaction ft
            LEFT JOIN " . APP_SCHEMA . ".bank_account ba ON ba.id = ft.bank_account_id
            LEFT JOIN " . APP_SCHEMA . ".finance_category fc ON fc.id = ft.finance_category_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = ft.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = ft.updated_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user ow ON ow.user_id COLLATE utf8mb4_general_ci = ft.approved_by_owner_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user tr ON tr.user_id COLLATE utf8mb4_general_ci = ft.approved_by_treasury_id";

    $result       = mysqli_query($conn, "SELECT ft.id, ft.voucher_number, ft.transaction_date, ft.memo, ft.amount,
            ft.cheque_number, ft.payee, ft.transaction_status, ft.approved_by_owner_at, ft.approved_by_treasury_at,
            ft.created_at, ft.updated_at, ft.deleted_at,
            ba.bank_name, ba.bank_number, fc.category_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by,
            CONCAT(ow.first_name, ' ', ow.last_name) AS approved_by_owner,
            CONCAT(tr.first_name, ' ', tr.last_name) AS approved_by_treasury
            FROM $from WHERE $where ORDER BY ft.created_at DESC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".finance_transaction ft WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        $finance_transactions = mysqli_fetch_all($result, MYSQLI_ASSOC);

        $transaction_ids = array_map(fn($row) => "'" . mysqli_real_escape_string($conn, $row['id']) . "'", $finance_transactions);
        $details_from    = APP_SCHEMA . ".finance_transaction_detail ftd
                LEFT JOIN " . APP_SCHEMA . ".account_code ac ON ac.id = ftd.account_code_id";
        $details_result  = mysqli_query($conn, "SELECT ftd.finance_transaction_id, ac.account_code, ac.account_code_name, ftd.amount
                FROM $details_from
                WHERE ftd.finance_transaction_id IN (" . implode(',', $transaction_ids) . ") AND ftd.deleted_at IS NULL
                ORDER BY ftd.created_at ASC");

        $accounts_by_transaction = [];
        while ($details_result && ($row = mysqli_fetch_assoc($details_result))) {
            $accounts_by_transaction[$row['finance_transaction_id']][] = [
                'account_code'      => $row['account_code'],
                'account_code_name' => $row['account_code_name'],
                'amount'            => $row['amount'],
            ];
        }

        foreach ($finance_transactions as &$finance_transaction) {
            $finance_transaction['accounts'] = $accounts_by_transaction[$finance_transaction['id']] ?? [];
        }
        unset($finance_transaction);

        jsonResponse(200, 'Finance transactions found', [
            'data'       => $finance_transactions,
            'pagination' => [
                'total'       => $total,
                'truncated'   => listTruncated($paging, $total),
                'page'        => $page,
                'limit'       => $limit,
                'total_pages' => (int)ceil($total / $limit),
            ],
        ]);
    } else {
        jsonResponse(200, 'Finance transactions found', [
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

// R2-BE-96: nomor voucher otomatis. Template: {seq}/{KODE}-BB/{BULAN_ROMAWI}/{TAHUN}, 4 digit per periode.
// BB = bukti bank (satu seri untuk semua voucher kas/bank, termasuk transfer dan biaya bank).
const FINANCE_VOUCHER_NUMBER_DIGITS = 4;

function financeVoucherNumberTemplate(string $company_code): string {
    return "{seq}/$company_code-BB/" . romanMonthLabel((int)date('n')) . '/' . date('Y');
}

// Pratinjau nomor voucher berikutnya. Tidak menaikkan counter; nomor final dialokasikan saat create.
function generateFinanceVoucherNumber($conn, $company_id) {
    $company_code = getCompanyCode($conn, $company_id);
    if (!$company_code) {
        jsonResponse(404, 'Company not found');
        return;
    }
    $voucher_number = previewDocumentNumber($conn, (string)$company_id, 'finance_transaction', DOCUMENT_NUMBER_NO_TYPE,
        financeVoucherNumberTemplate((string)$company_code), FINANCE_VOUCHER_NUMBER_DIGITS);
    jsonResponse(200, 'Finance voucher number generated successfully', ['voucher_number' => $voucher_number]);
}

// R2-BE-96: daftar uang muka posted milik satu pelanggan, dengan sisa dalam IDR.
function listCustomerAdvances($conn, $company_id, $params) {
    $customer_id = trim((string)($params['customer_id'] ?? ''));
    if ($customer_id === '') {
        jsonResponse(400, 'customer_id is required');
        return;
    }
    $rows = dbAll($conn, "SELECT ft.id, ft.voucher_number, ft.transaction_date, ft.amount, ft.exchange_rate, ft.memo
        FROM " . APP_SCHEMA . ".finance_transaction ft
        JOIN " . APP_SCHEMA . ".finance_category fc ON fc.id = ft.finance_category_id AND fc.voucher_kind = 'customer_advance'
        WHERE ft.company_id = ? AND ft.customer_id = ? AND ft.transaction_status = 'posted' AND ft.deleted_at IS NULL
        ORDER BY ft.transaction_date ASC, ft.created_at ASC", [(string)$company_id, $customer_id]);
    $total_remaining = '0.00';
    foreach ($rows as &$row) {
        $row['remaining'] = customerAdvanceRemainingFor($conn, (string)$company_id, $row['id']);
        $total_remaining  = bcadd($total_remaining, $row['remaining'], 2);
    }
    unset($row);
    jsonResponse(200, 'Customer advances found', ['data' => $rows, 'total_remaining' => $total_remaining]);
}

function createFinanceTransaction($conn, $input, $username, $company_id) {
    // R2-BE-82: nilai skalar yang dikirim sebagai array/objek (JSON bentuk salah) harus 400. Tanpa ini,
    // (string) dan mysqli_real_escape_string() memicu warning/TypeError dan berakhir sebagai 500.
    foreach (['bank_account_id', 'transaction_date', 'amount', 'finance_category_id', 'transfer_to_bank_account_id',
              'exchange_rate', 'voucher_number', 'memo', 'cheque_number', 'payee'] as $field) {
        if (isset($input[$field]) && !is_scalar($input[$field])) {
            jsonResponse(400, "$field must be a string or number");
            return;
        }
    }

    // BE-96: kategori transfer tidak punya rincian akun; kakinya adalah rekening tujuan.
    $kind        = financeVoucherKindOf($conn, isset($input['finance_category_id']) ? (string)$input['finance_category_id'] : null);
    $is_transfer = $kind === 'transfer';

    $required = $is_transfer
        ? ['bank_account_id', 'transaction_date', 'amount', 'finance_category_id', 'transfer_to_bank_account_id']
        : ['bank_account_id', 'transaction_date', 'amount', 'details', 'finance_category_id'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || (is_string($input[$field]) && trim($input[$field]) === '')) {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    if ($is_transfer) {
        if (!empty($input['details'])) {
            jsonResponse(400, 'Voucher transfer tidak boleh punya rincian akun (details)');
            return;
        }
        if (trim((string)$input['transfer_to_bank_account_id']) === (string)$input['bank_account_id']) {
            jsonResponse(400, 'Rekening tujuan transfer harus berbeda dengan rekening asal');
            return;
        }
        $input['details'] = [];
    } elseif (isset($input['transfer_to_bank_account_id']) && trim((string)$input['transfer_to_bank_account_id']) !== '') {
        jsonResponse(400, 'transfer_to_bank_account_id hanya boleh diisi untuk kategori transfer');
        return;
    }

    if (!is_array($input['details']) || (count($input['details']) === 0 && !$is_transfer)) {
        jsonResponse(400, 'details must be a non-empty array');
        return;
    }

    $detail_sum = '0';
    foreach ($input['details'] as $detail) {
        if (!is_array($detail)) {
            jsonResponse(400, 'details must be objects');
            return;
        }
        foreach (['account_code_id', 'amount', 'memo'] as $field) {
            if (isset($detail[$field]) && !is_scalar($detail[$field])) {
                jsonResponse(400, "details.$field must be a string or number");
                return;
            }
        }
        $detail_required = ['account_code_id', 'amount'];
        foreach ($detail_required as $field) {
            if (!isset($detail[$field]) || (is_string($detail[$field]) && trim($detail[$field]) === '')) {
                jsonResponse(400, "details.$field is required");
                return;
            }
        }
        $detail_sum = bcadd($detail_sum, sqlPositiveDecimal($detail['amount'], 'amount'), 2);
    }

    $bank_account_id     = mysqli_real_escape_string($conn, $input['bank_account_id']);
    $transaction_date    = mysqli_real_escape_string($conn, sqlDate($input['transaction_date'], 'transaction_date'));
    $amount              = sqlPositiveDecimal($input['amount'], 'amount');
    $finance_category_id = mysqli_real_escape_string($conn, $input['finance_category_id']);

    if (!$is_transfer && bccomp($detail_sum, $amount, 2) !== 0) {
        jsonResponse(400, 'Sum of details.amount must equal amount');
        return;
    }

    // D: nilai voucher dalam mata uang rekening. Rekening valas wajib punya kurs ke IDR.
    $bank_info = dbOne($conn, "SELECT ba.is_active, cur.currency_name FROM " . APP_SCHEMA . ".bank_account ba
            LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = ba.currency_id
            WHERE ba.id = ? AND ba.company_id = ? AND ba.deleted_at IS NULL LIMIT 1", [(string)$input['bank_account_id'], (string)$company_id]);
    if (!$bank_info) {
        jsonResponse(404, 'Bank account not found');
        return;
    }
    // B: rekening yang diarsipkan tidak boleh dipakai untuk voucher baru.
    if ((int)$bank_info['is_active'] !== 1) {
        jsonResponse(409, 'Rekening bank nonaktif (diarsipkan) tidak bisa dipakai untuk voucher baru');
        return;
    }
    $exchange_rate_sql = financeTransactionRateSql($bank_info['currency_name'], $input['exchange_rate'] ?? null);
    if ($exchange_rate_sql === null) {
        jsonResponse(400, 'exchange_rate wajib diisi untuk voucher rekening valas dan harus lebih besar dari 0');
        return;
    }

    // BE-96: rekening tujuan transfer harus milik perusahaan, aktif, dan bermata uang sama dengan rekening asal.
    if ($is_transfer) {
        $to_id   = trim((string)$input['transfer_to_bank_account_id']);
        $to_info = dbOne($conn, "SELECT ba.is_active, cur.currency_name FROM " . APP_SCHEMA . ".bank_account ba
                LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = ba.currency_id
                WHERE ba.id = ? AND ba.company_id = ? AND ba.deleted_at IS NULL LIMIT 1", [$to_id, (string)$company_id]);
        if (!$to_info) {
            jsonResponse(404, 'Rekening tujuan transfer tidak ditemukan');
            return;
        }
        if ((int)$to_info['is_active'] !== 1) {
            jsonResponse(409, 'Rekening tujuan transfer nonaktif (diarsipkan)');
            return;
        }
        if (strtoupper((string)($to_info['currency_name'] ?? 'IDR')) !== strtoupper((string)($bank_info['currency_name'] ?? 'IDR'))) {
            jsonResponse(400, 'Transfer hanya boleh antar rekening dengan mata uang yang sama');
            return;
        }
    }

    $detail_types = [];
    foreach ($input['details'] as $detail) {
        $account_code_id = mysqli_real_escape_string($conn, $detail['account_code_id']);
        $account_check   = mysqli_query($conn, "SELECT account_type FROM " . APP_SCHEMA . ".account_code WHERE id = '$account_code_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
        $account_row     = $account_check ? mysqli_fetch_assoc($account_check) : null;
        if (!$account_row) {
            jsonResponse(404, 'Account code not found');
            return;
        }
        $detail_types[] = (string)$account_row['account_type'];
    }
    try {
        assertVoucherKindDetailTypes($kind, $detail_types);
    } catch (BusinessRuleException $e) {
        jsonResponse($e->getCode(), $e->getMessage());
        return;
    }

    // R2-BE-96: voucher_number boleh kosong. Kalau kosong, nomor dialokasikan server di dalam transaksi create.
    $voucher_number_input = isset($input['voucher_number']) && trim($input['voucher_number']) !== '' ? trim($input['voucher_number']) : null;
    $memo_sql           = isset($input['memo']) && trim($input['memo']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['memo']) . "'" : 'NULL';
    $cheque_number_sql  = isset($input['cheque_number']) && trim($input['cheque_number']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['cheque_number']) . "'" : 'NULL';
    $payee_sql          = isset($input['payee']) && trim($input['payee']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['payee']) . "'" : 'NULL';
    $transfer_sql       = $is_transfer ? "'" . mysqli_real_escape_string($conn, trim((string)$input['transfer_to_bank_account_id'])) . "'" : 'NULL';

    // R2-BE-96: uang muka pelanggan wajib punya pelanggan, dan semua baris memakai akun uang muka default.
    $customer_sql = 'NULL';
    if ($kind === 'customer_advance') {
        $customer_value = isset($input['customer_id']) ? trim((string)$input['customer_id']) : '';
        if ($customer_value === '') {
            jsonResponse(400, 'customer_id wajib diisi untuk uang muka pelanggan');
            return;
        }
        $customer_exists = dbOne($conn, "SELECT 1 FROM " . APP_SCHEMA . ".customer WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$customer_value, (string)$company_id]);
        if (!$customer_exists) {
            jsonResponse(404, 'Customer not found');
            return;
        }
        $advance_account = getCustomerAdvanceAccount($conn, (string)$company_id);
        if (!$advance_account) {
            jsonResponse(409, 'Akun default uang muka pelanggan (is_default_customer_advance) belum diatur');
            return;
        }
        foreach ($input['details'] as $detail) {
            if ((string)$detail['account_code_id'] !== (string)$advance_account['id']) {
                jsonResponse(400, 'Uang muka pelanggan hanya boleh memakai akun default uang muka pelanggan');
                return;
            }
        }
        $customer_sql = "'" . mysqli_real_escape_string($conn, $customer_value) . "'";
    }

    $finance_transaction_id = generateUUID();
    $now                    = date('Y-m-d H:i:s');

    $company_code = null;
    if ($voucher_number_input === null) {
        $company_code = getCompanyCode($conn, $company_id);
        if (!$company_code) {
            jsonResponse(404, 'Company not found');
            return;
        }
    }

    txBegin($conn);
    try {
        $voucher_number = $voucher_number_input ?? allocateDocumentNumber($conn, (string)$company_id, 'finance_transaction', DOCUMENT_NUMBER_NO_TYPE,
            financeVoucherNumberTemplate((string)$company_code), FINANCE_VOUCHER_NUMBER_DIGITS, $username);
        $voucher_number_sql = "'" . mysqli_real_escape_string($conn, $voucher_number) . "'";

        $sql = "INSERT INTO " . APP_SCHEMA . ".finance_transaction
                (id, company_id, voucher_number, bank_account_id, transaction_date, memo, amount, exchange_rate, finance_category_id,
                 transfer_to_bank_account_id, customer_id, created_by, created_at)
                VALUES ('$finance_transaction_id', '$company_id', $voucher_number_sql, '$bank_account_id', '$transaction_date', $memo_sql, $amount, '$exchange_rate_sql', '$finance_category_id',
                        $transfer_sql, $customer_sql, '$username', '$now')";

        if (!mysqli_query($conn, $sql)) {
            throw new Exception(mysqli_error($conn));
        }

        foreach ($input['details'] as $detail) {
            $detail_id       = generateUUID();
            $account_code_id = mysqli_real_escape_string($conn, $detail['account_code_id']);
            $detail_amount   = sqlPositiveDecimal($detail['amount'], 'amount');
            $detail_memo_sql = isset($detail['memo']) && trim($detail['memo']) !== '' ? "'" . mysqli_real_escape_string($conn, $detail['memo']) . "'" : 'NULL';

            $detail_sql = "INSERT INTO " . APP_SCHEMA . ".finance_transaction_detail
                    (id, finance_transaction_id, account_code_id, amount, memo, created_by, created_at)
                    VALUES ('$detail_id', '$finance_transaction_id', '$account_code_id', $detail_amount, $detail_memo_sql, '$username', '$now')";

            if (!mysqli_query($conn, $detail_sql)) {
                throw new Exception(mysqli_error($conn));
            }
        }

        cashBalanceSyncRow($conn, $company_id, $finance_transaction_id); // R2-BE-94
        insertAuditLog($conn, $company_id, 'finance_transaction', $finance_transaction_id, 'created', $username);
        txCommit($conn);
    } catch (Exception $e) {
        txRollback($conn);
        jsonResponse(500, 'Failed to create finance transaction', safeErrorResponse($e));
        return;
    }

    // R2-BE-82: notifikasi dikirim sesudah commit. Voucher sudah tersimpan, jadi kegagalan notifikasi hanya
    // dicatat dan tidak membalas 500 (sebelumnya klien menerima 500 untuk voucher yang sebenarnya berhasil).
    $voucher_display = $voucher_number ?? $finance_transaction_id;
    try {
        notify($conn, [
            'company_id'         => $company_id,
            'type'               => 'approval_pending',
            'source_module'      => 'finance_transaction',
            'source_document_id' => $finance_transaction_id,
            'title'              => 'Finance Transaction Menunggu Approval',
            'body'               => "Dokumen Finance Transaction *$voucher_display* membutuhkan persetujuan Bapak/Ibu (memerlukan 2 tahap persetujuan). Silakan klik link di bawah untuk meninjau dan menyetujui:",
            'created_by'         => $username,
            'recipients'         => resolveApprovalRecipients($conn, $company_id, 'finance_transaction'),
        ]);
    } catch (Exception $e) {
        error_log('Finance transaction approval notification failed: ' . $e->getMessage());
    }

    jsonResponse(201, 'Finance transaction created successfully', ['finance_transaction_id' => $finance_transaction_id]);
}

function getDetailFinanceTransaction($conn, $finance_transaction_id, $company_id) {
    $finance_transaction_id = mysqli_real_escape_string($conn, $finance_transaction_id);

    $from   = APP_SCHEMA . ".finance_transaction ft
            LEFT JOIN " . APP_SCHEMA . ".bank_account ba ON ba.id = ft.bank_account_id
            LEFT JOIN " . APP_SCHEMA . ".currency bcur ON bcur.id = ba.currency_id
            LEFT JOIN " . APP_SCHEMA . ".finance_category fc ON fc.id = ft.finance_category_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = ft.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = ft.updated_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user ow ON ow.user_id COLLATE utf8mb4_general_ci = ft.approved_by_owner_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user tr ON tr.user_id COLLATE utf8mb4_general_ci = ft.approved_by_treasury_id";
    $result = mysqli_query($conn, "SELECT ft.*, ba.bank_name, ba.bank_number, fc.category_name,
            COALESCE(bcur.currency_name, 'IDR') AS currency_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by,
            CONCAT(ow.first_name, ' ', ow.last_name) AS approved_by_owner,
            CONCAT(tr.first_name, ' ', tr.last_name) AS approved_by_treasury
            FROM $from WHERE ft.id = '$finance_transaction_id' AND ft.company_id = '$company_id' AND ft.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Finance transaction not found');
        return;
    }

    $finance_transaction = mysqli_fetch_assoc($result);

    $details_from   = APP_SCHEMA . ".finance_transaction_detail ftd
            LEFT JOIN " . APP_SCHEMA . ".account_code ac ON ac.id = ftd.account_code_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = ftd.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = ftd.updated_by";
    $details_result = mysqli_query($conn, "SELECT ftd.*, ac.account_code, ac.account_code_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $details_from WHERE ftd.finance_transaction_id = '$finance_transaction_id' AND ftd.deleted_at IS NULL ORDER BY ftd.created_at ASC");
    $finance_transaction['details'] = $details_result ? mysqli_fetch_all($details_result, MYSQLI_ASSOC) : [];

    jsonResponse(200, 'Finance transaction found', $finance_transaction);
}

function updateFinanceTransaction($conn, $finance_transaction_id, $input, $username, $company_id) {
    $updates = [];

    // BE-96: voucher transfer hanya boleh diubah keterangannya. Kaki dan nilainya dibuat ulang lewat voucher baru.
    $current_kind = dbOne($conn, "SELECT ft.transfer_to_bank_account_id, fc.voucher_kind FROM " . APP_SCHEMA . ".finance_transaction ft
        LEFT JOIN " . APP_SCHEMA . ".finance_category fc ON fc.id = ft.finance_category_id
        WHERE ft.id = ? AND ft.company_id = ? AND ft.deleted_at IS NULL LIMIT 1", [$finance_transaction_id, $company_id]);
    if ($current_kind && !empty($current_kind['transfer_to_bank_account_id'])) {
        $locked_fields = ['details', 'bank_account_id', 'finance_category_id', 'transfer_to_bank_account_id', 'amount', 'exchange_rate', 'transaction_date'];
        foreach ($locked_fields as $field) {
            if (isset($input[$field])) {
                jsonResponse(409, 'Voucher transfer tidak bisa diubah nilainya. Hapus lalu buat ulang');
                return;
            }
        }
    }
    if (isset($input['finance_category_id']) && financeVoucherKindOf($conn, (string)$input['finance_category_id']) === 'transfer') {
        jsonResponse(400, 'Kategori transfer hanya bisa dipakai saat membuat voucher baru');
        return;
    }

    // R2-FE-56: nomor voucher tidak pernah disimpan NULL. Kalau dikosongkan, server memberi nomor baru
    // (sama seperti create, R2-BE-96). Nomor dialokasikan di dalam kunci dokumen di bawah.
    $voucher_clear    = isset($input['voucher_number']) && trim((string)$input['voucher_number']) === '';
    $voucher_template = null;
    if ($voucher_clear) {
        $voucher_company_code = getCompanyCode($conn, $company_id);
        if (!$voucher_company_code) {
            jsonResponse(404, 'Company not found');
            return;
        }
        $voucher_template = financeVoucherNumberTemplate((string)$voucher_company_code);
    } elseif (isset($input['voucher_number'])) {
        $voucher_val = trim(mysqli_real_escape_string($conn, $input['voucher_number']));
        $updates[] = "voucher_number = '$voucher_val'";
    }

    $string_fields = ['memo', 'cheque_number', 'payee'];
    foreach ($string_fields as $field) {
        if (isset($input[$field])) {
            $val = trim(mysqli_real_escape_string($conn, $input[$field]));
            $updates[] = "$field = " . ($val === '' ? 'NULL' : "'$val'");
        }
    }

    // BE-TRX-15: rekening bank baru harus milik company ini.
    if (isset($input['bank_account_id']) && !isTenantRefValid($conn, 'bank_account', $input['bank_account_id'], $company_id)) {
        jsonResponse(404, 'Bank account not found');
        return;
    }

    // D/B: kurs mengikuti mata uang rekening. Rekening yang diarsipkan tidak boleh dipasang lagi.
    if (isset($input['bank_account_id']) || isset($input['exchange_rate'])) {
        $current_voucher = dbOne($conn, "SELECT bank_account_id FROM " . APP_SCHEMA . ".finance_transaction WHERE id = ? AND company_id = ? LIMIT 1", [$finance_transaction_id, $company_id]);
        $bank_id = isset($input['bank_account_id'])
            ? (string)$input['bank_account_id']
            : (string)($current_voucher['bank_account_id'] ?? '');
        $bank_info = dbOne($conn, "SELECT ba.is_active, cur.currency_name FROM " . APP_SCHEMA . ".bank_account ba
                LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = ba.currency_id
                WHERE ba.id = ? AND ba.company_id = ? AND ba.deleted_at IS NULL LIMIT 1", [$bank_id, (string)$company_id]);
        if (!$bank_info) {
            jsonResponse(404, 'Bank account not found');
            return;
        }
        if (isset($input['bank_account_id']) && (int)$bank_info['is_active'] !== 1) {
            jsonResponse(409, 'Rekening bank nonaktif (diarsipkan) tidak bisa dipakai untuk voucher');
            return;
        }
        if (isset($input['exchange_rate']) || isset($input['bank_account_id'])) {
            $rate_input = $input['exchange_rate'] ?? null;
            $rate_sql = financeTransactionRateSql($bank_info['currency_name'], $rate_input);
            if ($rate_sql === null) {
                jsonResponse(400, 'exchange_rate wajib diisi untuk voucher rekening valas dan harus lebih besar dari 0');
                return;
            }
            $updates[] = "exchange_rate = '$rate_sql'";
        }
    }

    $fk_fields = ['bank_account_id', 'finance_category_id'];
    foreach ($fk_fields as $field) {
        if (isset($input[$field])) {
            $val = trim(mysqli_real_escape_string($conn, $input[$field]));
            if ($val === '') { jsonResponse(400, "$field cannot be empty"); return; }
            $updates[] = "$field = '$val'";
        }
    }

    if (isset($input['transaction_date'])) {
        $updates[] = "transaction_date = '" . mysqli_real_escape_string($conn, sqlDate($input['transaction_date'], 'transaction_date')) . "'";
    }
    if (isset($input['amount']) && $input['amount'] !== '') {
        $val = sqlPositiveDecimal($input['amount'], 'amount');
        $updates[] = "amount = $val";
    }

    if (empty($updates) && !$voucher_clear) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '" . mysqli_real_escape_string($conn, $username) . "'";
    $updates[] = "updated_at = '$now'";

    // Dokumen yang sudah posted tidak boleh diubah (BE-TRX-04). Dokumen partially_approved
    // boleh diubah, tapi tanda tangan approval-nya direset supaya approver menandatangani isi terbaru.
    // R2-FE-60: voucher ditolak boleh diperbaiki headernya. Setelah diubah, statusnya kembali ke draft dan
    // tanda tangan (kalau ada) direset, jadi harus disetujui ulang seperti dokumen baru.
    withDocumentLock($conn, APP_SCHEMA . '.finance_transaction', null, $finance_transaction_id, $company_id, ['draft', 'partially_approved', 'rejected'], 'Finance transaction', 'update',
        function ($status) use ($conn, $finance_transaction_id, $company_id, $username, $updates, $now, $voucher_template) {
            $id_sql = mysqli_real_escape_string($conn, $finance_transaction_id);
            $cid_sql = mysqli_real_escape_string($conn, $company_id);

            $sql_updates = $updates;
            if ($voucher_template !== null) {
                $new_voucher = allocateDocumentNumber($conn, (string)$company_id, 'finance_transaction', DOCUMENT_NUMBER_NO_TYPE,
                    $voucher_template, FINANCE_VOUCHER_NUMBER_DIGITS, $username);
                array_unshift($sql_updates, "voucher_number = '" . mysqli_real_escape_string($conn, $new_voucher) . "'");
            }

            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".finance_transaction SET " . implode(', ', $sql_updates) . " WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                throw new Exception(mysqli_error($conn));
            }
            cashBalanceSyncRow($conn, $company_id, $finance_transaction_id); // R2-BE-94: rekening, tanggal, atau jumlah bisa berubah

            $was_partially_approved = $status === 'partially_approved';
            $was_rejected           = $status === 'rejected';
            $needs_reset            = $was_partially_approved || $was_rejected;
            if ($needs_reset) {
                resetFinanceApprovalSignatures($conn, APP_SCHEMA . '.finance_transaction', $finance_transaction_id, $company_id, $username, $now,
                    ['partially_approved', 'rejected']);
            }

            insertAuditLog($conn, $company_id, 'finance_transaction', $finance_transaction_id, $needs_reset ? 'updated_approval_reset' : 'updated', $username);

            return [
                'code'    => 200,
                'message' => $needs_reset
                    ? 'Finance transaction updated; existing approvals were reset and it must be approved again'
                    : 'Finance transaction updated successfully',
                'after_commit' => function () use ($conn, $finance_transaction_id, $needs_reset) {
                    if ($needs_reset) {
                        invalidateApprovalTokens($conn, 'finance_transaction', $finance_transaction_id);
                    }
                },
            ];
        });
}

function deleteFinanceTransaction($conn, $finance_transaction_id, $username, $company_id) {
    // Hanya draft atau rejected yang boleh dihapus; dokumen dengan tanda tangan parsial tidak (BE-TRX-04).
    withDocumentLock($conn, APP_SCHEMA . '.finance_transaction', null, $finance_transaction_id, $company_id, ['draft', 'rejected'], 'Finance transaction', 'delete',
        function () use ($conn, $finance_transaction_id, $company_id, $username) {
            $id_sql   = mysqli_real_escape_string($conn, $finance_transaction_id);
            $cid_sql  = mysqli_real_escape_string($conn, $company_id);
            $user_sql = mysqli_real_escape_string($conn, $username);
            $now      = date('Y-m-d H:i:s');

            mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".finance_transaction_detail SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now' WHERE finance_transaction_id = '$id_sql' AND deleted_at IS NULL");

            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".finance_transaction SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now' WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                throw new Exception(mysqli_error($conn));
            }

            cashBalanceSyncRow($conn, $company_id, $finance_transaction_id); // R2-BE-94: baris terhapus keluar dari snapshot
            insertAuditLog($conn, $company_id, 'finance_transaction', $finance_transaction_id, 'deleted', $username);
            return ['code' => 200, 'message' => 'Finance transaction deleted successfully'];
        });
}

function approveFinanceTransaction($conn, $finance_transaction_id, $input, $username, $app_role_id, $company_id) {
    $finance_transaction_id = mysqli_real_escape_string($conn, $finance_transaction_id);

    $doc_check = mysqli_query($conn, "SELECT voucher_number, created_by FROM " . APP_SCHEMA . ".finance_transaction WHERE id = '$finance_transaction_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    $doc       = $doc_check ? mysqli_fetch_assoc($doc_check) : null;
    $voucher_display = ($doc && $doc['voucher_number']) ? $doc['voucher_number'] : $finance_transaction_id;

    // MFA step-up (BE-CORE-24): the approver confirms with a one-time code before anything is signed.
    $gate = requireApprovalStepUp($conn, $username, $app_role_id, APP_SCHEMA . '.finance_transaction', $finance_transaction_id, $input, getUserIP());
    if ($gate !== null) {
        jsonResponse($gate['code'], $gate['message'], ['error' => $gate['error'], 'channel' => $gate['channel'] ?? null]);
        return;
    }

    // BE-05: txBegin/txCommit/txRollback, bukan begin_transaction() mentah. Jurnal di dalam memakai
    // savepoint, jadi kegagalan posting ikut membatalkan tanda tangan (tidak ada commit implisit).
    txBegin($conn);
    try {
        $result = applyDualApproval($conn, APP_SCHEMA . '.finance_transaction', $finance_transaction_id, $company_id, $username, $app_role_id);

        if ($result['code'] !== 200) {
            txRollback($conn);
            jsonResponse($result['code'], $result['message'], isset($result['error']) ? ['error' => $result['error']] : []);
            return;
        }

        // Total detail harus sama dengan amount sebelum dokumen ditandatangani/diposting.
        // Create memvalidasi ini, tapi edit detail dan amount dilakukan bertahap di draft,
        // jadi dicek ulang di sini (BE-TRX-04). Rollback membatalkan tanda tangan yang baru.
        $sum_row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT ft.amount, ft.transfer_to_bank_account_id,
                COALESCE((SELECT SUM(ftd.amount) FROM " . APP_SCHEMA . ".finance_transaction_detail ftd
                          WHERE ftd.finance_transaction_id = ft.id AND ftd.deleted_at IS NULL), 0) AS detail_total
                FROM " . APP_SCHEMA . ".finance_transaction ft
                WHERE ft.id = '$finance_transaction_id' LIMIT 1"));
        // BE-96: voucher transfer tidak punya detail; kakinya rekening asal dan tujuan.
        if (!$sum_row || (empty($sum_row['transfer_to_bank_account_id'])
                && bccomp((string)$sum_row['detail_total'], (string)$sum_row['amount'], 2) !== 0)) {
            txRollback($conn);
            jsonResponse(400, 'Sum of details.amount must equal amount before approval');
            return;
        }

        // D/C: voucher yang sudah posted membentuk jurnal GL dalam IDR, di transaksi yang sama.
        // Gagal posting = approval dibatalkan, supaya voucher tidak posted tanpa efek ke laporan.
        if ($result['transaction_status'] === 'posted') {
            try {
                postFinanceTransactionJournal($conn, $company_id, $finance_transaction_id, $username);
            } catch (Exception $e) {
                // Pesan dari helper jurnal (periode tertutup, akun tidak ada, tidak seimbang, kurs kosong).
                txRollback($conn);
                jsonResponse(422, 'Voucher tidak bisa diposting: ' . $e->getMessage());
                return;
            }
        }

        $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
        insertAuditLog($conn, $company_id, 'finance_transaction', $finance_transaction_id, "approved_{$result['slot']}", $username, $notes);

        if ($result['transaction_status'] === 'posted') {
            invalidateApprovalTokens($conn, 'finance_transaction', $finance_transaction_id);
        }

        txCommit($conn);
    } catch (Exception $e) {
        txRollback($conn);
        error_log('Finance transaction approval failed: ' . $e->getMessage());
        jsonResponse(500, 'Failed to process approval');
        return;
    }

    $approver_name = resolveDisplayName($conn, $username);

    if ($result['transaction_status'] === 'posted') {
        notify($conn, [
            'company_id'         => $company_id,
            'type'               => 'approval_approved',
            'source_module'      => 'finance_transaction',
            'source_document_id' => $finance_transaction_id,
            'title'              => 'Finance Transaction Fully Approved',
            'body'               => "Dokumen Finance Transaction *$voucher_display* telah *disetujui sepenuhnya* (fully approved).",
            'created_by'         => $username,
            'recipients'         => $doc ? [$doc['created_by']] : [],
        ]);
    } else {
        $other_recipients = array_values(array_diff(resolveApprovalRecipients($conn, $company_id, 'finance_transaction'), [$username]));
        notify($conn, [
            'company_id'         => $company_id,
            'type'               => 'approval_pending',
            'source_module'      => 'finance_transaction',
            'source_document_id' => $finance_transaction_id,
            'title'              => 'Finance Transaction — Menunggu Approval Ke-2',
            'body'               => "Dokumen Finance Transaction *$voucher_display* telah disetujui oleh $approver_name. Diperlukan persetujuan Bapak/Ibu untuk menyelesaikan proses ini. Silakan klik link di bawah untuk meninjau dan menyetujui:",
            'created_by'         => $username,
            'recipients'         => $other_recipients,
        ]);

        if ($doc) {
            notify($conn, [
                'company_id'         => $company_id,
                'type'               => 'approval_approved',
                'source_module'      => 'finance_transaction',
                'source_document_id' => $finance_transaction_id,
                'title'              => 'Finance Transaction — Progress Approval',
                'body'               => "Dokumen Finance Transaction *$voucher_display* telah disetujui oleh $approver_name. Menunggu persetujuan tahap ke-2.",
                'created_by'         => $username,
                'recipients'         => [$doc['created_by']],
            ]);
        }
    }

    jsonResponse(200, 'Finance transaction approved successfully', [
        'approved_slot'      => $result['slot'],
        'transaction_status' => $result['transaction_status'],
    ]);
}

function rejectFinanceTransaction($conn, $finance_transaction_id, $input, $username, $app_role_id, $company_id) {
    $finance_transaction_id = mysqli_real_escape_string($conn, $finance_transaction_id);

    $doc_check = mysqli_query($conn, "SELECT voucher_number, created_by FROM " . APP_SCHEMA . ".finance_transaction WHERE id = '$finance_transaction_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    $doc       = $doc_check ? mysqli_fetch_assoc($doc_check) : null;
    $voucher_display = ($doc && $doc['voucher_number']) ? $doc['voucher_number'] : $finance_transaction_id;

    $result = rejectDualApproval($conn, APP_SCHEMA . '.finance_transaction', $finance_transaction_id, $company_id, $username, $app_role_id);

    if ($result['code'] !== 200) {
        jsonResponse($result['code'], $result['message'], isset($result['error']) ? ['error' => $result['error']] : []);
        return;
    }

    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    insertAuditLog($conn, $company_id, 'finance_transaction', $finance_transaction_id, 'rejected', $username, $notes);
    invalidateApprovalTokens($conn, 'finance_transaction', $finance_transaction_id);

    $rejector_name = resolveDisplayName($conn, $username);
    $reason_text   = $notes ? " Alasan: $notes." : '';
    notify($conn, [
        'company_id'         => $company_id,
        'type'               => 'approval_rejected',
        'source_module'      => 'finance_transaction',
        'source_document_id' => $finance_transaction_id,
        'title'              => 'Finance Transaction Ditolak',
        'body'               => "Dokumen Finance Transaction *$voucher_display* *ditolak* oleh $rejector_name.$reason_text",
        'created_by'         => $username,
        'recipients'         => $doc ? [$doc['created_by']] : [],
    ]);

    jsonResponse(200, 'Finance transaction rejected successfully');
}

// ── Pembatalan voucher posted (D16 / BE-33) ───────────────────────────────────
// Alasan wajib, dua tanda tangan, jurnal pembalik. Helper bersama: helpers/finance_void.php.

function requestVoidFinanceTransaction($conn, $finance_transaction_id, $input, $username, $company_id) {
    try {
        $reason = financeVoidReason(is_array($input) ? $input : []);
    } catch (BusinessRuleException $e) {
        jsonResponse($e->getCode(), $e->getMessage());
        return;
    }

    txBegin($conn);
    try {
        $result = requestFinanceVoid($conn, APP_SCHEMA . '.finance_transaction', $finance_transaction_id, $company_id, $username, $reason);
        if ($result !== null) {
            txRollback($conn);
            jsonResponse($result['code'], $result['message']);
            return;
        }
        insertAuditLog($conn, $company_id, 'finance_transaction', $finance_transaction_id, 'void_requested', $username, $reason);
        txCommit($conn);
    } catch (Exception $e) {
        txRollback($conn);
        error_log('Finance transaction void request failed: ' . $e->getMessage());
        jsonResponse(500, 'Failed to request void', safeErrorResponse($e));
        return;
    }

    $doc_check       = mysqli_query($conn, "SELECT voucher_number, created_by FROM " . APP_SCHEMA . ".finance_transaction WHERE id = '" . mysqli_real_escape_string($conn, $finance_transaction_id) . "' LIMIT 1");
    $doc             = $doc_check ? mysqli_fetch_assoc($doc_check) : null;
    $voucher_display = ($doc && $doc['voucher_number']) ? $doc['voucher_number'] : $finance_transaction_id;
    notify($conn, [
        'company_id'         => $company_id,
        'type'               => 'approval_pending',
        'source_module'      => 'finance_transaction',
        'source_document_id' => $finance_transaction_id,
        'title'              => 'Finance Transaction — Permintaan Pembatalan',
        'body'               => "Dokumen Finance Transaction *$voucher_display* diajukan untuk dibatalkan. Alasan: $reason. Diperlukan persetujuan Bapak/Ibu.",
        'created_by'         => $username,
        'recipients'         => resolveApprovalRecipients($conn, $company_id, 'finance_transaction'),
    ]);

    jsonResponse(200, 'Void request submitted; waiting for approval', ['void_status' => 'requested']);
}

function approveVoidFinanceTransaction($conn, $finance_transaction_id, $input, $username, $app_role_id, $company_id) {
    // MFA step-up dengan identifier terpisah dari approval biasa, supaya kode untuk satu aksi tidak dipakai untuk yang lain.
    $gate = requireApprovalStepUp($conn, $username, $app_role_id, APP_SCHEMA . '.finance_transaction:void', $finance_transaction_id, $input, getUserIP());
    if ($gate !== null) {
        jsonResponse($gate['code'], $gate['message'], ['error' => $gate['error'], 'channel' => $gate['channel'] ?? null]);
        return;
    }

    txBegin($conn);
    try {
        $result = approveFinanceVoid($conn, APP_SCHEMA . '.finance_transaction', 'finance_transaction', $finance_transaction_id, $company_id, $username, $app_role_id);
        if ($result['code'] !== 200) {
            txRollback($conn);
            jsonResponse($result['code'], $result['message']);
            return;
        }
        $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
        insertAuditLog($conn, $company_id, 'finance_transaction', $finance_transaction_id,
            $result['void_status'] === 'voided' ? 'voided' : "void_approved_{$result['slot']}", $username, $notes);
        txCommit($conn);
    } catch (BusinessRuleException $e) {
        txRollback($conn);
        jsonResponse($e->getCode(), $e->getMessage());
        return;
    } catch (Exception $e) {
        txRollback($conn);
        error_log('Finance transaction void approval failed: ' . $e->getMessage());
        jsonResponse(500, 'Failed to process void approval');
        return;
    }

    if ($result['void_status'] === 'voided') {
        $doc_check       = mysqli_query($conn, "SELECT voucher_number, created_by FROM " . APP_SCHEMA . ".finance_transaction WHERE id = '" . mysqli_real_escape_string($conn, $finance_transaction_id) . "' LIMIT 1");
        $doc             = $doc_check ? mysqli_fetch_assoc($doc_check) : null;
        $voucher_display = ($doc && $doc['voucher_number']) ? $doc['voucher_number'] : $finance_transaction_id;
        notify($conn, [
            'company_id'         => $company_id,
            'type'               => 'approval_approved',
            'source_module'      => 'finance_transaction',
            'source_document_id' => $finance_transaction_id,
            'title'              => 'Finance Transaction Dibatalkan',
            'body'               => "Dokumen Finance Transaction *$voucher_display* telah *dibatalkan* dan jurnal pembaliknya sudah dibuat.",
            'created_by'         => $username,
            'recipients'         => $doc ? [$doc['created_by']] : [],
        ]);
    }

    jsonResponse(200, $result['message'], ['void_status' => $result['void_status'], 'approved_slot' => $result['slot'] ?? null]);
}

function rejectVoidFinanceTransaction($conn, $finance_transaction_id, $input, $username, $app_role_id, $company_id) {
    txBegin($conn);
    try {
        $result = rejectFinanceVoid($conn, APP_SCHEMA . '.finance_transaction', $finance_transaction_id, $company_id, $username, $app_role_id);
        if ($result['code'] !== 200) {
            txRollback($conn);
            jsonResponse($result['code'], $result['message']);
            return;
        }
        $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
        insertAuditLog($conn, $company_id, 'finance_transaction', $finance_transaction_id, 'void_rejected', $username, $notes);
        txCommit($conn);
    } catch (Exception $e) {
        txRollback($conn);
        error_log('Finance transaction void reject failed: ' . $e->getMessage());
        jsonResponse(500, 'Failed to reject void');
        return;
    }
    jsonResponse(200, $result['message'], ['void_status' => null]);
}

// BE-NTF-03: notification/approvals.php memuat file ini hanya untuk fungsi approve/reject.
// Router di bawah tidak boleh jalan dalam mode itu.
if (aluriaInternalCallActive()) {
    return;
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$username    = currentActorId($authUser);
requireModuleWrite($conn, $authUser['app_role_id'] ?? null, 'finance_transaction', $method);
requireModuleView($conn, $authUser['app_role_id'] ?? null, 'finance_transaction', $method); // R2-BE-24
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$finance_transaction_id = !empty(route_action()) ? route_action() : null;
$sub_action             = route_param(4);

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($finance_transaction_id === 'generate-number' && $sub_action === '') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); }
        generateFinanceVoucherNumber($conn, $company_id);

    } elseif ($finance_transaction_id === 'customer-advance' && $sub_action === '') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); }
        listCustomerAdvances($conn, $company_id, $_GET);

    } elseif ($finance_transaction_id && $sub_action === 'details') {
        require __DIR__ . '/details.php';

    } elseif ($finance_transaction_id && $sub_action !== '') {
        $input = in_array($method, ['POST', 'PUT', 'PATCH'])
            ? (json_decode(file_get_contents('php://input'), true) ?? [])
            : [];

        switch ($sub_action) {
            case 'approve':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                approveFinanceTransaction($conn, $finance_transaction_id, $input, $username, $app_role_id, $company_id);
                break;
            case 'reject':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                rejectFinanceTransaction($conn, $finance_transaction_id, $input, $username, $app_role_id, $company_id);
                break;
            case 'void-request':
                if ($method !== 'POST') { methodNotAllowed(['POST']); }
                requestVoidFinanceTransaction($conn, $finance_transaction_id, $input, $username, $company_id);
                break;
            case 'void-approve':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                approveVoidFinanceTransaction($conn, $finance_transaction_id, $input, $username, $app_role_id, $company_id);
                break;
            case 'void-reject':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                rejectVoidFinanceTransaction($conn, $finance_transaction_id, $input, $username, $app_role_id, $company_id);
                break;
            default:
                jsonResponse(404, 'Route not found');
        }

    } elseif ($finance_transaction_id) {
        switch ($method) {
            case 'GET':
                getDetailFinanceTransaction($conn, $finance_transaction_id, $company_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateFinanceTransaction($conn, $finance_transaction_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                deleteFinanceTransaction($conn, $finance_transaction_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllFinanceTransactions($conn, $company_id, $_GET);
                break;
            case 'POST':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createFinanceTransaction($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}

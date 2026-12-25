<?php
require_once __DIR__ . '/permission.php';
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/cash_balance_snapshot.php'; // R2-BE-94: sinkron saat status berubah

const DUAL_APPROVAL_ALLOWED_TABLES = [
    APP_SCHEMA . '.finance_transaction',
    APP_SCHEMA . '.finance_payment',
];

function validateDualApprovalTable($table): void {
    if (!in_array($table, DUAL_APPROVAL_ALLOWED_TABLES, true)) {
        throw new Exception("Invalid table: $table");
    }
}

/**
 * Wajib dipanggil di dalam transaksi milik caller (txBegin() / begin_transaction()).
 * FOR UPDATE mengunci baris sampai caller commit/rollback, sehingga dua approval
 * paralel untuk record yang sama berjalan berurutan dan saling melihat state final.
 */
function applyDualApproval($conn, $table, $entity_id, $company_id, $username, $app_role_id) {
    validateDualApprovalTable($table);
    // $username mentah dipakai untuk perbandingan PHP (self-approval check).
    // Versi escape hanya untuk SQL, supaya nama dengan apostrof tidak lolos cek.
    $username_sql = mysqli_real_escape_string($conn, $username);
    $entity_id    = mysqli_real_escape_string($conn, $entity_id);
    $company_id   = mysqli_real_escape_string($conn, $company_id);

    $check = mysqli_query($conn, "SELECT transaction_status, approved_by_owner_id, approved_by_treasury_id, created_by
            FROM $table WHERE id = '$entity_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1 FOR UPDATE");
    if (!$check || mysqli_num_rows($check) === 0) {
        return ['code' => 404, 'message' => 'Record not found'];
    }
    $row = mysqli_fetch_assoc($check);

    if (in_array($row['transaction_status'], ['posted', 'rejected'], true)) {
        return ['code' => 409, 'message' => "Record is already {$row['transaction_status']}"];
    }

    // BE-TRX-24: maker-checker. The creator of a voucher cannot sign it, whatever role they hold.
    if (SOD_MAKER_CHECKER_ENABLED && ($row['created_by'] ?? null) === $username) {
        return ['code' => 403, 'message' => 'Maker cannot approve their own record'];
    }

    $is_owner_open          = $row['approved_by_owner_id'] === null;
    $is_treasury_open        = $row['approved_by_treasury_id'] === null;
    $has_owner_permission    = userHasPermission($conn, $app_role_id, 'keuangan.approve_owner');
    $has_treasury_permission = userHasPermission($conn, $app_role_id, 'keuangan.approve_treasury');

    if ($is_owner_open && $has_owner_permission && $row['approved_by_treasury_id'] !== $username) {
        $slot = 'owner';
    } elseif ($is_treasury_open && $has_treasury_permission && $row['approved_by_owner_id'] !== $username) {
        $slot = 'treasury';
    } elseif ((!$is_owner_open && $row['approved_by_owner_id'] === $username)
           || (!$is_treasury_open && $row['approved_by_treasury_id'] === $username)) {
        return ['code' => 409, 'message' => 'You have already signed this record'];
    } else {
        return ['code' => 403, 'message' => 'You do not have permission to approve this record'];
    }

    $now                = date('Y-m-d H:i:s');
    $other_slot_signed  = $slot === 'owner' ? !$is_treasury_open : !$is_owner_open;
    $transaction_status = $other_slot_signed ? 'posted' : 'partially_approved';
    $column_id          = $slot === 'owner' ? 'approved_by_owner_id' : 'approved_by_treasury_id';
    $column_at          = $slot === 'owner' ? 'approved_by_owner_at' : 'approved_by_treasury_at';
    $slot_open_clause   = $slot === 'owner' ? 'approved_by_owner_id IS NULL' : 'approved_by_treasury_id IS NULL';

    // Guard kondisional: slot harus masih kosong dan record belum final.
    // Lapisan kedua di atas FOR UPDATE, jadi tetap aman kalau caller lupa transaksi.
    $updated = mysqli_query($conn, "UPDATE $table
            SET $column_id = '$username_sql', $column_at = '$now',
                transaction_status = '$transaction_status', updated_by = '$username_sql', updated_at = '$now'
            WHERE id = '$entity_id' AND company_id = '$company_id'
              AND $slot_open_clause
              AND transaction_status NOT IN ('posted', 'rejected')");

    if (!$updated) {
        error_log('Dual approval failed: ' . mysqli_error($conn));
        return ['code' => 500, 'message' => 'Failed to approve record'];
    }
    if (mysqli_affected_rows($conn) !== 1) {
        return ['code' => 409, 'message' => 'Record was changed by another approval, please reload and try again'];
    }
    // R2-BE-94: approval terakhir mengubah transaction_status menjadi posted, yang menentukan masuk buku kas.
    cashBalanceSyncTable($conn, $table, $company_id, $entity_id);

    return ['code' => 200, 'message' => 'Approved successfully', 'slot' => $slot, 'transaction_status' => $transaction_status];
}

function rejectDualApproval($conn, $table, $entity_id, $company_id, $username, $app_role_id) {
    validateDualApprovalTable($table);
    $entity_id   = mysqli_real_escape_string($conn, $entity_id);
    $company_id  = mysqli_real_escape_string($conn, $company_id);
    $username_sql = mysqli_real_escape_string($conn, $username);

    $check = mysqli_query($conn, "SELECT transaction_status FROM $table WHERE id = '$entity_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (!$check || mysqli_num_rows($check) === 0) {
        return ['code' => 404, 'message' => 'Record not found'];
    }
    $row = mysqli_fetch_assoc($check);

    if (in_array($row['transaction_status'], ['posted', 'rejected'], true)) {
        return ['code' => 409, 'message' => "Record is already {$row['transaction_status']}"];
    }

    if (!userHasPermission($conn, $app_role_id, 'keuangan.approve_owner') && !userHasPermission($conn, $app_role_id, 'keuangan.approve_treasury')) {
        return ['code' => 403, 'message' => 'You do not have permission to reject this record'];
    }

    // Guard kondisional: jangan menimpa 'posted' yang baru di-commit oleh approval paralel.
    $now     = date('Y-m-d H:i:s');
    $updated = mysqli_query($conn, "UPDATE $table
            SET transaction_status = 'rejected', updated_by = '$username_sql', updated_at = '$now'
            WHERE id = '$entity_id' AND company_id = '$company_id'
              AND transaction_status NOT IN ('posted', 'rejected')");

    if (!$updated) {
        error_log('Dual approval reject failed: ' . mysqli_error($conn));
        return ['code' => 500, 'message' => 'Failed to reject record'];
    }
    if (mysqli_affected_rows($conn) !== 1) {
        return ['code' => 409, 'message' => 'Record was already posted or rejected'];
    }
    cashBalanceSyncTable($conn, $table, $company_id, $entity_id); // R2-BE-94

    return ['code' => 200, 'message' => 'Rejected successfully'];
}

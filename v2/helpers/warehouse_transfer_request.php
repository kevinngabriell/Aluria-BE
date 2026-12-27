<?php
// BE-103 (sisa): approval transfer gudang. Bila warehouse_company_setting.transfer_approval_enabled = 1,
// transfer manual tidak langsung mengubah saldo lot. Transfer disimpan sebagai warehouse_transfer_request
// (status pending) dan baru dijalankan lewat createWarehouseStockMovement saat disetujui.
// Saat dibuat, item divalidasi dulu (lot, produk, QC, dan saldo) supaya penolakan terjadi di depan user.
// Saat disetujui, validasi dijalankan ulang di dalam transaksi, karena saldo bisa berubah sejak diajukan.

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/business_rule.php';
require_once __DIR__ . '/audit_log.php';
require_once __DIR__ . '/accounting_period.php';
require_once __DIR__ . '/warehouse_stock.php';

/** Item transfer yang disimpan di items_json: hanya kolom yang dipakai createWarehouseStockMovement. */
function transferRequestItems(array $items): array {
    $out = [];
    foreach ($items as $item) {
        $out[] = [
            'warehouse_lot_id'  => (string)$item['warehouse_lot_id'],
            'product_id'        => (string)$item['product_id'],
            'quantity'          => (string)$item['quantity'],
            'uom_id'            => $item['uom_id'] ?? null,
            'conversion_factor' => $item['conversion_factor'] ?? null,
            'expired_at'        => $item['expired_at'] ?? null,
            'notes'             => $item['notes'] ?? null,
        ];
    }
    return $out;
}

/**
 * Mengajukan transfer untuk disetujui. Pemanggil memegang transaksi (txBegin/txCommit).
 * Item tidak boleh membuka lot baru (new_lot), karena lot tujuan harus sudah ada saat transfer.
 * Mengembalikan id permintaan.
 */
function createWarehouseTransferRequest($conn, string $company_id, string $username, string $transaction_date, array $items, ?string $notes): string {
    foreach ($items as $item) {
        if (!empty($item['new_lot'])) {
            throw new BusinessRuleException('Transfer tidak bisa membuka lot baru. Pilih lot tujuan yang sudah ada', 400);
        }
    }
    $normalized = transferRequestItems($items);
    // Validasi dulu: aturan yang sama dengan transfer langsung (QC, saldo, lokasi, jumlah nol).
    validateWarehouseMovementItems($conn, $company_id, 'transfer', $normalized);

    $request_id = generateUUID();
    $now        = date('Y-m-d H:i:s');
    dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".warehouse_transfer_request
            (id, company_id, transaction_date, notes, items_json, status, requested_by, requested_at)
        VALUES (?, ?, ?, ?, ?, 'pending', ?, ?)",
        [$request_id, $company_id, substr($transaction_date, 0, 10), $notes, json_encode($normalized, JSON_UNESCAPED_UNICODE), $username, $now]);
    insertAuditLog($conn, $company_id, 'warehouse_transfer_request', $request_id, 'requested', $username, $notes);
    return $request_id;
}

/**
 * Menyetujui permintaan transfer dan menjalankannya. Pemanggil memegang transaksi.
 * Mengembalikan id warehouse_transaction yang dibuat. Melempar BusinessRuleException bila status bukan pending.
 */
function approveWarehouseTransferRequest($conn, string $company_id, string $username, string $request_id, ?string $note): string {
    $request = dbOne($conn, "SELECT id, status, transaction_date, notes, items_json FROM " . APP_SCHEMA . ".warehouse_transfer_request
        WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE", [$request_id, $company_id]);
    if (!$request) {
        throw new BusinessRuleException('Permintaan transfer tidak ditemukan', 404);
    }
    if ($request['status'] !== 'pending') {
        throw new BusinessRuleException("Permintaan transfer sudah {$request['status']}", 409);
    }
    $transaction_date = substr((string)$request['transaction_date'], 0, 10);
    assertAccountingPeriodOpen($conn, $company_id, $transaction_date);

    $items = json_decode((string)$request['items_json'], true);
    if (!is_array($items) || count($items) === 0) {
        throw new BusinessRuleException('Isi permintaan transfer rusak. Ajukan ulang', 409);
    }

    $warehouse_transaction_id = createWarehouseStockMovement($conn, $company_id, $username, $transaction_date, 'transfer',
        $items, 'transfer_request', $request_id, $request['notes'] ?? null);

    $now = date('Y-m-d H:i:s');
    dbExec($conn, "UPDATE " . APP_SCHEMA . ".warehouse_transfer_request
        SET status = 'approved', warehouse_transaction_id = ?, decision_note = ?, decided_by = ?, decided_at = ?
        WHERE id = ? AND company_id = ?", [$warehouse_transaction_id, $note, $username, $now, $request_id, $company_id]);
    insertAuditLog($conn, $company_id, 'warehouse_transfer_request', $request_id, 'approved', $username, $note);
    return (string)$warehouse_transaction_id;
}

/** Menolak permintaan transfer. Saldo tidak berubah. Pemanggil memegang transaksi. */
function rejectWarehouseTransferRequest($conn, string $company_id, string $username, string $request_id, string $reason): void {
    $request = dbOne($conn, "SELECT status FROM " . APP_SCHEMA . ".warehouse_transfer_request
        WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE", [$request_id, $company_id]);
    if (!$request) {
        throw new BusinessRuleException('Permintaan transfer tidak ditemukan', 404);
    }
    if ($request['status'] !== 'pending') {
        throw new BusinessRuleException("Permintaan transfer sudah {$request['status']}", 409);
    }
    $now = date('Y-m-d H:i:s');
    dbExec($conn, "UPDATE " . APP_SCHEMA . ".warehouse_transfer_request
        SET status = 'rejected', decision_note = ?, decided_by = ?, decided_at = ?
        WHERE id = ? AND company_id = ?", [$reason, $username, $now, $request_id, $company_id]);
    insertAuditLog($conn, $company_id, 'warehouse_transfer_request', $request_id, 'rejected', $username, $reason);
}

<?php
// BE-103 (sisa): stok opname sederhana. Dokumen menyimpan hasil hitung fisik per lot.
//   - Saat dibuat: system_qty diambil dari saldo lot sekarang (snapshot), counted_qty dari input user.
//   - Saat disetujui: saldo lot harus masih sama dengan system_qty (kalau berubah, dokumen harus dihitung ulang).
//     Selisih (counted - system) dijadikan satu penyesuaian stok lewat createWarehouseStockMovement('adjustment'),
//     sehingga jurnal, saldo nilai, dan audit berjalan seperti penyesuaian manual.
// Pemanggil endpoint wajib membungkus pembuatan dan persetujuan dengan txBegin/txCommit.

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/business_rule.php';
require_once __DIR__ . '/sql_numeric.php';
require_once __DIR__ . '/audit_log.php';
require_once __DIR__ . '/accounting_period.php';
require_once __DIR__ . '/warehouse_stock.php';

/**
 * Membuat dokumen opname (draft). $items: [['warehouse_lot_id' => ..., 'counted_qty' => ...], ...].
 * Mengembalikan id dokumen. Melempar BusinessRuleException 400/404/409 untuk input yang salah.
 */
function createWarehouseStockOpname($conn, string $company_id, string $username, string $opname_date, ?string $location_id, ?string $notes, array $items): string {
    if (count($items) === 0) {
        throw new BusinessRuleException('items harus berisi minimal satu lot', 400);
    }
    $seen = [];
    $rows = [];
    foreach ($items as $i => $item) {
        $lot_id = trim((string)($item['warehouse_lot_id'] ?? ''));
        if ($lot_id === '') {
            throw new BusinessRuleException("items[$i].warehouse_lot_id wajib diisi", 400);
        }
        if (isset($seen[$lot_id])) {
            throw new BusinessRuleException("Lot $lot_id muncul lebih dari sekali", 400);
        }
        $seen[$lot_id] = true;
        $raw = $item['counted_qty'] ?? null;
        if (!isSqlDecimal($raw, false)) {
            throw new BusinessRuleException("items[$i].counted_qty harus angka tanpa minus", 400);
        }
        $lot = dbOne($conn, "SELECT id, product_id, location_id, end_balance FROM " . APP_SCHEMA . ".warehouse_lot
            WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$lot_id, $company_id]);
        if (!$lot) {
            throw new BusinessRuleException("Lot $lot_id tidak ditemukan", 404);
        }
        if ($location_id !== null && (string)($lot['location_id'] ?? '') !== $location_id) {
            throw new BusinessRuleException("Lot $lot_id tidak berada di lokasi opname ini", 400);
        }
        $rows[] = [
            'warehouse_lot_id' => $lot_id,
            'product_id'       => (string)$lot['product_id'],
            'system_qty'       => bcadd((string)$lot['end_balance'], '0', QTY_SCALE),
            'counted_qty'      => bcadd(trim((string)$raw), '0', QTY_SCALE),
        ];
    }

    $opname_id = generateUUID();
    $now       = date('Y-m-d H:i:s');
    dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".warehouse_stock_opname
            (id, company_id, location_id, opname_date, status, notes, created_by, created_at)
        VALUES (?, ?, ?, ?, 'draft', ?, ?, ?)",
        [$opname_id, $company_id, $location_id, substr($opname_date, 0, 10), $notes, $username, $now]);
    foreach ($rows as $row) {
        dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".warehouse_stock_opname_item
                (id, stock_opname_id, warehouse_lot_id, product_id, system_qty, counted_qty, created_by, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
            [generateUUID(), $opname_id, $row['warehouse_lot_id'], $row['product_id'], $row['system_qty'], $row['counted_qty'], $username, $now]);
    }
    insertAuditLog($conn, $company_id, 'warehouse_stock_opname', $opname_id, 'created', $username, $notes);
    return $opname_id;
}

/**
 * Menyetujui opname dan memposting selisihnya. Mengembalikan ['warehouse_transaction_id' => ?string, 'adjusted' => int].
 * Melempar BusinessRuleException 409 bila status bukan draft atau saldo lot sudah berubah sejak dihitung.
 */
function approveWarehouseStockOpname($conn, string $company_id, string $username, string $opname_id): array {
    $opname = dbOne($conn, "SELECT id, status, opname_date, notes FROM " . APP_SCHEMA . ".warehouse_stock_opname
        WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE", [$opname_id, $company_id]);
    if (!$opname) {
        throw new BusinessRuleException('Dokumen opname tidak ditemukan', 404);
    }
    if ($opname['status'] !== 'draft') {
        throw new BusinessRuleException('Dokumen opname sudah disetujui', 409);
    }
    $opname_date = substr((string)$opname['opname_date'], 0, 10);
    assertAccountingPeriodOpen($conn, $company_id, $opname_date);

    $items = dbAll($conn, "SELECT i.id, i.warehouse_lot_id, i.product_id, i.system_qty, i.counted_qty, l.end_balance, l.deleted_at AS lot_deleted_at
        FROM " . APP_SCHEMA . ".warehouse_stock_opname_item i
        LEFT JOIN " . APP_SCHEMA . ".warehouse_lot l ON l.id = i.warehouse_lot_id AND l.company_id = ?
        WHERE i.stock_opname_id = ? AND i.deleted_at IS NULL
        FOR UPDATE", [$company_id, $opname_id]);

    $adjustments = [];
    foreach ($items as $item) {
        if ($item['lot_deleted_at'] !== null || $item['end_balance'] === null) {
            throw new BusinessRuleException("Lot {$item['warehouse_lot_id']} sudah tidak aktif. Buat dokumen opname baru", 409);
        }
        // Lot dikunci dulu (FOR UPDATE) supaya saldonya tidak berubah antara cek dan posting.
        dbOne($conn, "SELECT id FROM " . APP_SCHEMA . ".warehouse_lot WHERE id = ? AND company_id = ? FOR UPDATE", [$item['warehouse_lot_id'], $company_id]);
        $current = bcadd((string)$item['end_balance'], '0', QTY_SCALE);
        if (bccomp($current, (string)$item['system_qty'], QTY_SCALE) !== 0) {
            throw new BusinessRuleException("Saldo lot {$item['warehouse_lot_id']} berubah sejak dihitung ({$item['system_qty']} menjadi $current). Buat dokumen opname baru", 409);
        }
        $diff = bcsub((string)$item['counted_qty'], $current, QTY_SCALE);
        if (bccomp($diff, '0', QTY_SCALE) !== 0) {
            $adjustments[] = ['warehouse_lot_id' => $item['warehouse_lot_id'], 'product_id' => $item['product_id'], 'quantity' => $diff, 'item_id' => $item['id']];
        }
    }

    $warehouse_transaction_id = null;
    if (count($adjustments) > 0) {
        $note = 'Stok opname ' . $opname_id . (trim((string)($opname['notes'] ?? '')) !== '' ? ': ' . trim((string)$opname['notes']) : '');
        $warehouse_transaction_id = createWarehouseStockMovement($conn, $company_id, $username, $opname_date, 'adjustment',
            array_map(fn($a) => ['warehouse_lot_id' => $a['warehouse_lot_id'], 'product_id' => $a['product_id'], 'quantity' => $a['quantity']], $adjustments),
            null, null, $note);
        foreach ($adjustments as $adj) {
            dbExec($conn, "UPDATE " . APP_SCHEMA . ".warehouse_stock_opname_item SET adjustment_transaction_id = ? WHERE id = ?",
                [$warehouse_transaction_id, $adj['item_id']]);
        }
    }

    $now = date('Y-m-d H:i:s');
    dbExec($conn, "UPDATE " . APP_SCHEMA . ".warehouse_stock_opname SET status = 'approved', approved_by = ?, approved_at = ?, updated_by = ?, updated_at = ?
        WHERE id = ? AND company_id = ?", [$username, $now, $username, $now, $opname_id, $company_id]);
    insertAuditLog($conn, $company_id, 'warehouse_stock_opname', $opname_id, 'approved', $username,
        $warehouse_transaction_id !== null ? "Penyesuaian: $warehouse_transaction_id" : 'Tanpa selisih');
    return ['warehouse_transaction_id' => $warehouse_transaction_id, 'adjusted' => count($adjustments)];
}

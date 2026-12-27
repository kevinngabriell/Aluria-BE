<?php

// $changes (BE-TRX-20): JSON diff before/after untuk field bernilai, dibuat dengan auditFieldDiff().
// Kolom audit_log.changes hanya ditulis bila $changes diisi, jadi pemanggil lama tidak terpengaruh
// sebelum migrasi v72 dijalankan.
function insertAuditLog($conn, $company_id, $module, $reference_id, $action, $username, $notes = null, $changes = null) {
    $log_id          = generateUUID();
    $now             = date('Y-m-d H:i:s');
    $company_id_sql  = mysqli_real_escape_string($conn, $company_id);
    $module_sql      = mysqli_real_escape_string($conn, $module);
    $reference_id_sql = mysqli_real_escape_string($conn, $reference_id);
    $action_sql      = mysqli_real_escape_string($conn, $action);
    $username_sql    = mysqli_real_escape_string($conn, $username);
    $notes_sql       = $notes !== null
        ? "'" . mysqli_real_escape_string($conn, $notes) . "'"
        : 'NULL';

    if ($changes !== null) {
        mysqli_query($conn, "INSERT INTO " . APP_SCHEMA . ".audit_log
            (id, company_id, module, reference_id, action, action_by, action_at, notes, changes)
            VALUES ('$log_id', '$company_id_sql', '$module_sql', '$reference_id_sql', '$action_sql', '$username_sql', '$now', $notes_sql, '" . mysqli_real_escape_string($conn, $changes) . "')");
        return;
    }

    mysqli_query($conn, "INSERT INTO " . APP_SCHEMA . ".audit_log
        (id, company_id, module, reference_id, action, action_by, action_at, notes)
        VALUES ('$log_id', '$company_id_sql', '$module_sql', '$reference_id_sql', '$action_sql', '$username_sql', '$now', $notes_sql)");
}

/**
 * Diff before/after untuk field yang disepakati. Mengembalikan JSON {field: {from, to}} atau
 * null bila tidak ada yang berubah. Nilai dibandingkan sebagai string. Kedua sisi dibaca dari DB
 * dengan format yang sama, jadi perbandingan string sudah cukup (tidak menormalisasi "1.000" vs "1").
 */
function auditFieldDiff(array $before, array $after): ?string {
    $diff = [];
    foreach ($after as $field => $to) {
        $from = $before[$field] ?? null;
        if ((string)$from !== (string)$to) {
            $diff[$field] = ['from' => $from, 'to' => $to];
        }
    }
    return $diff ? json_encode($diff, JSON_UNESCAPED_UNICODE) : null;
}

/**
 * Baca nilai field tertentu dari satu baris dokumen (untuk dibandingkan dengan auditFieldDiff()).
 * Nama field hanya boleh huruf kecil dan underscore, karena dipasang langsung ke SQL.
 */
function readAuditFields($conn, string $table, string $id, string $company_id, array $fields): array {
    foreach ($fields as $field) {
        if (!preg_match('/^[a-z_]+$/', $field)) {
            throw new InvalidArgumentException("Invalid audit field: $field");
        }
    }
    $row = dbOne($conn, "SELECT " . implode(', ', $fields) . " FROM " . APP_SCHEMA . ".$table
        WHERE id = ? AND company_id = ? LIMIT 1", [$id, $company_id]);
    return $row ?? [];
}

/**
 * R2-BE-27: snapshot baris item (atau header) dokumen untuk audit revisi per item. Mengembalikan
 * [id => [kolom => nilai]] untuk baris yang belum dihapus. Dipanggil dua kali di dalam lock dokumen:
 * sebelum dan sesudah UPDATE, lalu dibandingkan dengan auditItemChanges().
 *
 * @param string   $table         Nama tabel lengkap, mis. APP_SCHEMA . '.purchase_order_item'.
 * @param string   $parent_column Kolom induk, mis. 'purchase_order_id'; 'id' untuk header.
 * @param string   $parent_id     Nilai induk (sudah dikutip oleh pemanggil bila perlu; di sini di-escape).
 * @param string[] $fields        Kolom yang dicatat. Hanya huruf kecil dan underscore (dipasang ke SQL).
 */
function auditItemSnapshot($conn, string $table, string $parent_column, string $parent_id, array $fields): array {
    foreach (array_merge([$parent_column], $fields) as $field) {
        if (!preg_match('/^[a-z_]+$/', $field)) {
            throw new InvalidArgumentException("Invalid audit field: $field");
        }
    }
    $cols = implode(', ', array_unique(array_merge(['id'], $fields)));
    $res  = mysqli_query($conn, "SELECT $cols FROM $table
        WHERE $parent_column = '" . mysqli_real_escape_string($conn, $parent_id) . "' AND deleted_at IS NULL");
    $map  = [];
    if ($res) {
        foreach (mysqli_fetch_all($res, MYSQLI_ASSOC) as $row) {
            $map[(string)$row['id']] = $row;
        }
    }
    return $map;
}

/**
 * R2-BE-27: selisih snapshot sebelum dan sesudah revisi, per id. Item yang dihapus ditandai
 * 'deleted' => true dengan nilai lama. Item yang tidak berubah tidak muncul. Hasil berupa array,
 * pemanggil yang menyimpan ke audit_log.changes dengan json_encode().
 */
function auditItemChanges(array $before, array $after): array {
    $changes = [];
    foreach ($before as $id => $old) {
        if (!isset($after[$id])) {
            $changes[$id] = ['deleted' => true, 'before' => $old];
            continue;
        }
        $diff = [];
        foreach ($old as $field => $from) {
            if ($field === 'id') continue;
            $to = $after[$id][$field] ?? null;
            if ((string)$from !== (string)$to) {
                $diff[$field] = ['from' => $from, 'to' => $to];
            }
        }
        if ($diff) $changes[$id] = $diff;
    }
    foreach ($after as $id => $new) {
        if (!isset($before[$id])) {
            $changes[$id] = ['added' => true, 'after' => $new];
        }
    }
    return $changes;
}

/**
 * BE-27: snapshot header dan item sebelum/sesudah revisi. $id = id header. Dipanggil dua kali di dalam
 * transaksi revisi (sebelum UPDATE dan sesudah UPDATE), lalu hasilnya dibandingkan lewat auditRevisionChangesJson().
 *
 * @param string[] $header_fields kolom header yang bisa berubah
 * @param string[] $item_fields   kolom item yang bisa berubah
 */
function auditRevisionSnapshot($conn, string $header_table, string $id, array $header_fields,
                               string $item_table, string $parent_column, array $item_fields): array {
    return [
        'header' => auditItemSnapshot($conn, $header_table, 'id', $id, $header_fields),
        'items'  => auditItemSnapshot($conn, $item_table, $parent_column, $id, $item_fields),
    ];
}

/** BE-27: JSON perubahan revisi (header dan per item, nilai lama dan baru) untuk audit_log.changes. */
function auditRevisionChangesJson(array $before, array $after): string {
    return json_encode([
        'header' => auditItemChanges($before['header'], $after['header']),
        'items'  => auditItemChanges($before['items'], $after['items']),
    ], JSON_UNESCAPED_UNICODE);
}

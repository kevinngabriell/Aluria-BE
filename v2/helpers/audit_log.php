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

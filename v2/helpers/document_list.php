<?php
// R2-BE-81: daftar dan detail dokumen purchase/sales dalam satu implementasi.
//
// Setiap modul dokumen mendeklarasikan spesifikasinya (tabel, join, kolom pencarian, filter, rentang
// tanggal, item) sebagai array, lalu memanggil documentList() dan documentDetail(). Perbaikan di jalur
// daftar atau detail sekarang berlaku untuk semua modul sekaligus. Create, approve, reject, revise,
// void, dan export tetap ada di tiap modul.
//
// Kunci spesifikasi:
//   label, plural   nama dokumen untuk pesan: "{label} not found", "{plural} found".
//   table, alias    tabel tanpa skema, dan alias SQL-nya (mis. 'po' untuk purchase_order).
//   join            JOIN ke tabel relasi. Join audit (created_by, updated_by, approved_by) ditambahkan sendiri.
//   detail_join     (opsional) join detail bila berbeda dari join daftar.
//   select          kolom tambahan untuk daftar. Kolom dasar {alias}.* dan audit ditambahkan sendiri.
//   detail_select   (opsional) kolom tambahan detail bila berbeda dari select.
//   search          [[kolom, 'prefix' | 'contains'], ...]. Lebih dari satu kolom digabung dengan OR.
//   search_escape   true bila LIKE pencarian memakai ESCAPE '\\'.
//   filters         [param => kolom]. Filter kesamaan, dipakai bila param tidak kosong.
//   date            ['col' => kolom, 'from_suffix' => '', 'to_suffix' => ''] untuk date_from dan date_to.
//   order           ORDER BY daftar, mis. 'po.created_at DESC'.
//   count_join      (opsional) join yang dibutuhkan COUNT karena WHERE memakainya.
//   max_page_size   (opsional) batas page size daftar. Default 15 (lihat resolveListPaging).
//   items           table, alias, fk, order, select (opsional). Item hanya memakai audit created_by dan updated_by.
//
// Hasil: daftar memakai company_id dan deleted_at seperti sebelumnya. Detail mengembalikan header dengan
// kunci 'items'. Modul boleh menambah hasil turunan (mis. qty diterima) sebelum jsonResponse().

require_once __DIR__ . '/pagination.php';

function documentAuditJoins(string $alias, bool $with_approved): string {
    $sql = " LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = $alias.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = $alias.updated_by";
    if ($with_approved) {
        $sql .= "
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = $alias.approved_by";
    }
    return $sql;
}

function documentAuditSelect(bool $with_approved): string {
    $sql = "CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by";
    if ($with_approved) {
        $sql .= ",
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by";
    }
    return $sql;
}

// FROM dokumen: tabel utama, join spesifik modul, lalu join audit.
function documentFromSql(array $spec, bool $detail): string {
    $join = $detail ? ($spec['detail_join'] ?? $spec['join']) : $spec['join'];
    return APP_SCHEMA . ".{$spec['table']} {$spec['alias']} $join" . documentAuditJoins($spec['alias'], true);
}

// Daftar kolom dokumen: {alias}.*, kolom tambahan, lalu audit.
function documentSelectSql(array $spec, bool $detail): string {
    $extra = $detail ? ($spec['detail_select'] ?? $spec['select'] ?? '') : ($spec['select'] ?? '');
    $cols  = $spec['alias'] . '.*';
    if ($extra !== '') {
        $cols .= ", $extra";
    }
    return $cols . ",\n            " . documentAuditSelect(true);
}

// Nilai parameter query bila ada dan tidak kosong (perilaku lama: isset + trim !== '').
function documentParamValue(array $params, string $key): ?string {
    if (!isset($params[$key]) || trim($params[$key]) === '') {
        return null;
    }
    return $params[$key];
}

// Kondisi pencarian. $search sudah di-escape dan % serta _ sudah di-escape untuk LIKE.
function documentSearchSql(array $spec, string $search): string {
    $escape = !empty($spec['search_escape']) ? " ESCAPE '\\\\'" : '';
    $parts  = [];
    foreach ($spec['search'] as [$column, $mode]) {
        $pattern = $mode === 'contains' ? "%$search%" : "$search%";
        $parts[] = "$column LIKE '$pattern'$escape";
    }
    return count($parts) === 1 ? $parts[0] : '(' . implode(' OR ', $parts) . ')';
}

function documentListWhere($conn, array $spec, string $company_id, array $params): string {
    $alias = $spec['alias'];
    $where = "$alias.company_id = '$company_id' AND $alias.deleted_at IS NULL";

    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);
    if ($search) {
        $where .= " AND " . documentSearchSql($spec, $search);
    }

    foreach ($spec['filters'] ?? [] as $param => $column) {
        $value = documentParamValue($params, $param);
        if ($value !== null) {
            $where .= " AND $column = '" . mysqli_real_escape_string($conn, $value) . "'";
        }
    }

    // Syarat tambahan dari pemanggil (mis. pemilih PO di form SO), sudah berupa SQL aman.
    if (!empty($spec['where_extra'])) {
        $where .= " AND " . $spec['where_extra'];
    }

    if (!empty($spec['date'])) {
        $date = $spec['date'];
        $from = documentParamValue($params, 'date_from');
        if ($from !== null) {
            $where .= " AND {$date['col']} >= '" . mysqli_real_escape_string($conn, $from) . $date['from_suffix'] . "'";
        }
        $to = documentParamValue($params, 'date_to');
        if ($to !== null) {
            $where .= " AND {$date['col']} <= '" . mysqli_real_escape_string($conn, $to) . $date['to_suffix'] . "'";
        }
    }

    return $where;
}

/**
 * Respons daftar dokumen dengan pagination. Mengirim respons sendiri.
 */
function documentList($conn, array $spec, string $company_id, array $params): void {
    $paging = resolveListPaging($params, $spec['max_page_size'] ?? 15);
    $where  = documentListWhere($conn, $spec, $company_id, $params);
    $alias  = $spec['alias'];

    $result = mysqli_query($conn, "SELECT " . documentSelectSql($spec, false) . "
            FROM " . documentFromSql($spec, false) . "
            WHERE $where ORDER BY {$spec['order']}" . sqlLimitClause($paging));

    // Hanya join yang dipakai WHERE yang masuk COUNT. Join many-to-one lain tidak mengubah jumlah baris.
    $count_from   = APP_SCHEMA . ".{$spec['table']} $alias" . ($spec['count_join'] ?? '');
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM $count_from WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    jsonResponse(200, "{$spec['plural']} found", [
        'data'       => $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [],
        'pagination' => buildPagination($paging, $total),
    ]);
}

// Item dokumen dengan audit created_by dan updated_by. $id mentah (di-escape di sini).
function documentItems($conn, array $spec, string $id): array {
    $items = $spec['items'];
    $alias = $items['alias'];
    $id_sql = mysqli_real_escape_string($conn, $id);

    $select = "$alias.*" . (!empty($items['select']) ? ", {$items['select']}" : '') . ",
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by";
    $from   = APP_SCHEMA . ".{$items['table']} $alias" . documentAuditJoins($alias, false);

    $result = mysqli_query($conn, "SELECT $select
            FROM $from WHERE $alias.{$items['fk']} = '$id_sql' AND $alias.deleted_at IS NULL ORDER BY {$items['order']}");
    return $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
}

/**
 * Header dokumen dengan items. Mengembalikan null bila tidak ada, dan respons 404 sudah dikirim.
 */
function documentDetail($conn, array $spec, string $id, string $company_id): ?array {
    $alias  = $spec['alias'];
    $id_sql = mysqli_real_escape_string($conn, $id);

    $result = mysqli_query($conn, "SELECT " . documentSelectSql($spec, true) . "
            FROM " . documentFromSql($spec, true) . "
            WHERE $alias.id = '$id_sql' AND $alias.company_id = '$company_id' AND $alias.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, "{$spec['label']} not found");
        return null;
    }

    $doc          = mysqli_fetch_assoc($result);
    $doc['items'] = documentItems($conn, $spec, $id);
    return $doc;
}

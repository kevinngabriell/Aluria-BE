<?php

// BE-CORE-21: `limit=all` used to load every matching row into memory, so one request could exhaust
// memory_limit. It now returns at most LIST_ALL_MAX_ROWS rows. When the match count is larger, the
// response sets pagination.truncated = true, so a client that needs the full set can use filters
// or the export job instead of silently getting a partial list.
const LIST_ALL_MAX_ROWS = 5000;

// BE-GAP-03: daftar master boleh meminta page size sampai 100 (default tetap 15), supaya tenant baru
// tidak perlu ratusan halaman. Modul lain tetap memakai batas 15 bawaan.
const MASTER_LIST_MAX_PAGE_SIZE = 100;

// Resolves page/limit/offset for list endpoints. `limit=all` returns the first LIST_ALL_MAX_ROWS
// matching rows (page 1); otherwise the page size is clamped to 1..$default_max (15 by default).
function resolveListPaging(array $params, int $default_max = 15): array {
    $page = max(1, (int)($params['page'] ?? 1));

    if (isset($params['limit']) && strtolower(trim((string)$params['limit'])) === 'all') {
        return ['page' => 1, 'limit' => LIST_ALL_MAX_ROWS, 'offset' => 0, 'all' => true];
    }

    $limit = min($default_max, max(1, (int)($params['limit'] ?? $default_max)));
    return ['page' => $page, 'limit' => $limit, 'offset' => ($page - 1) * $limit, 'all' => false];
}

function sqlLimitClause(array $paging): string {
    return " LIMIT {$paging['limit']} OFFSET {$paging['offset']}";
}

function buildPagination(array $paging, int $total): array {
    if ($paging['all']) {
        return [
            'total'       => $total,
            'page'        => 1,
            'limit'       => LIST_ALL_MAX_ROWS,
            'total_pages' => 1,
            'truncated'   => $total > LIST_ALL_MAX_ROWS,
        ];
    }
    return [
        'total'       => $total,
        'page'        => $paging['page'],
        'limit'       => $paging['limit'],
        'total_pages' => (int)ceil($total / $paging['limit']),
    ];
}

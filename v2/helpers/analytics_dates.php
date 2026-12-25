<?php

require_once __DIR__ . '/report_dates.php'; // isValidYmdDate, reportRangeDays, REPORT_MAX_RANGE_DAYS

// BE-HLP-02: from/to harus tanggal kalender yang valid, from <= to, rentang maksimal REPORT_MAX_RANGE_DAYS,
// dan to tidak boleh lebih dari setahun ke depan. Tanpa batas ke depan, rentang default (from) bisa
// membentang ribuan bulan saat dipakai buildAnalyticsMonthBuckets().
function validateAnalyticsWindowParams($params): bool {
    $from = isset($params['from']) && trim($params['from']) !== '' ? trim($params['from']) : null;
    $to   = isset($params['to'])   && trim($params['to'])   !== '' ? trim($params['to'])   : null;

    if ($from !== null && !isValidYmdDate($from)) return false;
    if ($to !== null && !isValidYmdDate($to)) return false;
    if ($to !== null && $to > date('Y-m-d', strtotime('+366 days'))) return false;

    // Tanpa to, batas atas memakai hari ini. Tanpa from, from memakai default endpoint (paling jauh 12 bulan).
    $effective_to = $to ?? date('Y-m-d');
    if ($from !== null) {
        if ($from > $effective_to) return false;
        if (reportRangeDays($from, $effective_to) > REPORT_MAX_RANGE_DAYS) return false;
    }
    return true;
}

function resolveAnalyticsRange($params, $default_from, $default_to) {
    $from = isset($params['from']) && trim($params['from']) !== '' ? $params['from'] : $default_from;
    $to   = isset($params['to'])   && trim($params['to'])   !== '' ? $params['to']   : $default_to;
    return [$from, $to];
}

// monthly series → trailing 12 months ending this month, unless from/to override
// BE-20: dihitung dari tanggal 1. strtotime('-11 months') dari 31 Maret menghasilkan 1 Mei, bukan 1 April.
function resolveAnalyticsMonthlyRange($params) {
    return resolveAnalyticsRange($params, date('Y-m-01', strtotime(date('Y-m-01') . ' -11 months')), date('Y-m-d'));
}

// *_ytd summary fields → calendar year to date, unless from/to override
function resolveAnalyticsYtdRange($params) {
    return resolveAnalyticsRange($params, date('Y-01-01'), date('Y-m-d'));
}

// everything else → current month, unless from/to override
function resolveAnalyticsDefaultRange($params) {
    return resolveAnalyticsRange($params, date('Y-m-01'), date('Y-m-d'));
}

function buildAnalyticsMonthBuckets($from, $to) {
    $months    = [];
    $cursor_ym = date('Y-m', strtotime($from));
    $end_ym    = date('Y-m', strtotime($to));
    while ($cursor_ym <= $end_ym) {
        $months[]  = $cursor_ym;
        $cursor_ym = date('Y-m', strtotime("$cursor_ym-01 +1 month"));
    }
    return $months;
}

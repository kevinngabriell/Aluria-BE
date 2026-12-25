<?php
// Unit check for limit=all paging and the pagination.truncated flag (R2-BE-95).
// Run: php tests/list_paging_truncated_test.php   (exit 0 = all passed)
// Pure functions only: no database is touched.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../helpers/pagination.php';

$failures = 0;
$total    = 0;

function check(string $name, $actual, $expected, int &$failures, int &$total): void {
    $total++;
    if ($actual === $expected) {
        echo "ok   $name" . PHP_EOL;
        return;
    }
    $failures++;
    echo "FAIL $name: expected " . var_export($expected, true) . ", got " . var_export($actual, true) . PHP_EOL;
}

// limit=all resolves to the capped window, whatever the caller sent for page.
$all = resolveListPaging(['limit' => 'all', 'page' => '3']);
check('limit=all is flagged as all',        $all['all'],    true,                 $failures, $total);
check('limit=all uses LIST_ALL_MAX_ROWS',   $all['limit'],  LIST_ALL_MAX_ROWS,    $failures, $total);
check('limit=all always starts at offset 0', $all['offset'], 0,                   $failures, $total);
check('limit=ALL (case) is accepted',       resolveListPaging(['limit' => ' ALL '])['all'], true, $failures, $total);

// Normal paging keeps the 15 default and is never flagged.
$page = resolveListPaging(['page' => '2']);
check('default page size is 15',            $page['limit'],  15,                  $failures, $total);
check('page 2 offset is 15',                $page['offset'], 15,                  $failures, $total);
check('paged request is not flagged',       $page['all'],    false,               $failures, $total);

// listTruncated: only a limit=all request whose match count exceeds the cap is truncated.
check('all + under cap: not truncated',     listTruncated($all, 120),                   false, $failures, $total);
check('all + exactly cap: not truncated',   listTruncated($all, LIST_ALL_MAX_ROWS),     false, $failures, $total);
check('all + over cap: truncated',          listTruncated($all, LIST_ALL_MAX_ROWS + 1), true,  $failures, $total);
check('paged + over cap: not truncated',    listTruncated($page, LIST_ALL_MAX_ROWS + 1), false, $failures, $total);

// buildPagination carries the same flag into the response envelope.
$env_over = buildPagination($all, LIST_ALL_MAX_ROWS + 10);
check('envelope truncated when over cap',   $env_over['truncated'], true,         $failures, $total);
check('envelope total is the real count',   $env_over['total'],     LIST_ALL_MAX_ROWS + 10, $failures, $total);
$env_under = buildPagination($all, 42);
check('envelope not truncated when under',  $env_under['truncated'], false,       $failures, $total);

echo PHP_EOL . "$total checks, $failures failed" . PHP_EOL;
exit($failures === 0 ? 0 : 1);

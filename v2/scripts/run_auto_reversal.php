<?php
// R2-BE-97: posting pembalik otomatis yang sudah jatuh tempo, untuk semua perusahaan. Jalankan harian (cron):
//   php scripts/run_auto_reversal.php [YYYY-MM-DD]     (default: hari ini)
// Exit 0 bila semua berhasil, 1 bila ada yang gagal. Yang gagal (mis. periode ditutup) bisa dijalankan ulang.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/db.php';
require_once __DIR__ . '/../helpers/auto_reversal.php';
require_once __DIR__ . '/../helpers/accounting_period.php';

$as_of = $argv[1] ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $as_of)) {
    fwrite(STDERR, "as_of harus YYYY-MM-DD\n");
    exit(2);
}

try {
$conn      = getConn();
$companies = dbAll($conn, "SELECT DISTINCT company_id FROM " . APP_SCHEMA . ".general_journal
    WHERE auto_reverse_on IS NOT NULL AND auto_reversed_journal_id IS NULL AND deleted_at IS NULL AND auto_reverse_on <= ?", [$as_of]);

$any_failed = false;
foreach ($companies as $c) {
    $result = runAutoReversals($conn, $c['company_id'], $as_of, 'system-cron');
    echo "company {$c['company_id']}: due={$result['due']} posted=" . count($result['posted']) . " failed=" . count($result['failed']) . "\n";
    foreach ($result['failed'] as $f) {
        $any_failed = true;
        echo "  gagal {$f['journal_id']}: {$f['reason']}\n";
    }
}
} catch (Throwable $e) {
    fwrite(STDERR, 'Gagal: ' . $e->getMessage() . "\n");
    exit(1);
}
exit($any_failed ? 1 : 0);

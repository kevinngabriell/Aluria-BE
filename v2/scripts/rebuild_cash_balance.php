<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// R2-BE-94: membangun dan memeriksa snapshot saldo kas per bulan (cash_book_balance_monthly).
//
//   php v2/scripts/rebuild_cash_balance.php                 # bangun ulang semua perusahaan yang punya rekening
//   php v2/scripts/rebuild_cash_balance.php <company_id>    # bangun satu perusahaan
//   php v2/scripts/rebuild_cash_balance.php --check         # bandingkan snapshot dengan buku kas, tanpa menulis
//   php v2/scripts/rebuild_cash_balance.php --check <company_id>
//
// --check membandingkan per (rekening, bulan) dengan buildCashBookUnion(). Exit 1 bila ada selisih.
// Perusahaan yang belum dibangun dilewati di --check dan dilaporkan. Jalankan --check terjadwal (misalnya
// harian) sebagai jaring pengaman untuk titik tulis yang terlewat.

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/cash_balance_snapshot.php';

$args        = array_slice($argv, 1);
$check       = in_array('--check', $args, true);
$company_arg = null;
foreach ($args as $arg) {
    if ($arg !== '' && $arg[0] !== '-') $company_arg = $arg;
}

$conn = getConn();

if ($company_arg !== null) {
    $companies = [$company_arg];
} else {
    $rows      = mysqli_fetch_all(mysqli_query($conn, "SELECT DISTINCT company_id FROM " . APP_SCHEMA . ".bank_account"), MYSQLI_ASSOC);
    $companies = array_column($rows, 'company_id');
}

// Selisih per (rekening, bulan). Baris bernilai nol diabaikan di kedua sisi.
function cashBalanceCompareCompany(mysqli $conn, string $company_id): array {
    $cid = mysqli_real_escape_string($conn, $company_id);

    $union = [];
    $res = mysqli_query($conn, "SELECT u.bank_account_id, DATE_FORMAT(u.transaction_date, '%Y-%m-01') AS period_month,
            SUM(u.signed_amount) AS amount
        FROM (" . buildCashBookUnion($company_id) . ") u
        WHERE u.bank_account_id IS NOT NULL
        GROUP BY u.bank_account_id, period_month");
    while ($r = mysqli_fetch_assoc($res)) {
        $union[$r['bank_account_id'] . '|' . $r['period_month']] = bcadd((string)$r['amount'], '0', 2);
    }

    $snapshot = [];
    $res = mysqli_query($conn, "SELECT bank_account_id, period_month, amount
        FROM " . APP_SCHEMA . ".cash_book_balance_monthly WHERE company_id = '$cid'");
    while ($r = mysqli_fetch_assoc($res)) {
        $snapshot[$r['bank_account_id'] . '|' . $r['period_month']] = bcadd((string)$r['amount'], '0', 2);
    }

    $diffs = [];
    foreach (array_unique(array_merge(array_keys($union), array_keys($snapshot))) as $key) {
        $u = $union[$key] ?? '0.00';
        $s = $snapshot[$key] ?? '0.00';
        if (bccomp($u, $s, 2) !== 0) {
            $diffs[] = ['key' => $key, 'buku_kas' => $u, 'snapshot' => $s];
        }
    }
    return $diffs;
}

$exit = 0;
foreach ($companies as $company_id) {
    if ($check) {
        if (!cashBalanceIsBuilt($conn, $company_id)) {
            echo "[$company_id] belum dibangun, dilewati\n";
            continue;
        }
        $diffs = cashBalanceCompareCompany($conn, $company_id);
        if ($diffs === []) {
            echo "[$company_id] sesuai buku kas\n";
        } else {
            $exit = 1;
            echo "[$company_id] ADA " . count($diffs) . " SELISIH:\n";
            foreach (array_slice($diffs, 0, 50) as $d) {
                echo "  {$d['key']} buku_kas={$d['buku_kas']} snapshot={$d['snapshot']}\n";
            }
        }
    } else {
        try {
            cashBalanceRebuildCompany($conn, $company_id);
            echo "[$company_id] snapshot dibangun ulang\n";
        } catch (Throwable $e) {
            $exit = 2;
            echo "[$company_id] GAGAL: " . $e->getMessage() . "\n";
        }
    }
}

exit($exit);

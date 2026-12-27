<?php
// Jurnal penyesuaian akhir bulan yang dijalankan dari Tutup Bulan: persediaan (metode HPP manual) dan
// revaluasi saldo valas (rekening bank, piutang, utang). Perhitungannya ada di helper masing-masing.

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/business_rule.php';
require_once __DIR__ . '/sql_numeric.php';
require_once __DIR__ . '/landed_cost.php';
require_once __DIR__ . '/inventory_adjustment.php';
require_once __DIR__ . '/fx_revaluation.php';
require_once __DIR__ . '/fx_subledger_revaluation.php';

/** Akhir bulan dari YYYY-MM. Melempar InvalidArgumentException bila formatnya salah. */
function periodAdjustmentMonthEnd(string $month): string {
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
        throw new InvalidArgumentException('month harus berformat YYYY-MM');
    }
    return date('Y-m-t', strtotime($month . '-01'));
}

/** Rekening valas yang pernah punya mutasi sampai tanggal itu. Rekening kosong tidak perlu direvaluasi. */
function foreignBankAccountsWithActivity($conn, string $company_id, string $period_end): array {
    $s = APP_SCHEMA;
    return dbAll($conn, "SELECT ba.id, ba.bank_name, ba.bank_number, ba.currency_id, cur.currency_name AS currency_code
        FROM $s.bank_account ba JOIN $s.currency cur ON cur.id = ba.currency_id
        WHERE ba.company_id = ? AND ba.deleted_at IS NULL AND UPPER(TRIM(cur.currency_name)) <> 'IDR'
          AND (EXISTS (SELECT 1 FROM $s.finance_transaction ft WHERE (ft.bank_account_id = ba.id OR ft.transfer_to_bank_account_id = ba.id)
                    AND ft.company_id = ba.company_id AND ft.deleted_at IS NULL AND ft.transaction_status IN ('posted', 'voided') AND ft.transaction_date <= ?)
            OR EXISTS (SELECT 1 FROM $s.finance_payment fp WHERE fp.bank_account_id = ba.id AND fp.company_id = ba.company_id AND fp.deleted_at IS NULL
                    AND fp.transaction_status IN ('posted', 'voided') AND fp.payment_date <= ?))
        ORDER BY ba.bank_name", [$company_id, $period_end, $period_end]);
}

/**
 * Pratinjau revaluasi valas per akhir bulan, tanpa menulis apa pun.
 * status: 'none' (tidak ada saldo valas), 'done' (semua sudah direvaluasi atau tanpa selisih), 'ready', atau 'error'.
 * 'rates' berisi setiap mata uang yang butuh kurs penutupan, dengan rate null bila belum diisi.
 */
function previewFxRevaluation($conn, string $company_id, string $period_end): array {
    $items  = [];
    $errors = [];
    $need   = [];
    foreach (['ar' => 'Piutang', 'ap' => 'Utang'] as $side => $label) {
        $calc = computeSubledgerRevaluation($conn, $company_id, $side, $period_end);
        if ($calc['status'] === 'error' && !$calc['currencies']) {
            $errors[] = "$label: {$calc['message']}";
        }
        foreach ($calc['currencies'] as $c) {
            $items[] = $c + ['side' => $side, 'label' => $label];
            $need[$c['currency']] = true;
        }
    }
    foreach (foreignBankAccountsWithActivity($conn, $company_id, $period_end) as $bank) {
        $calc = computeBankRevaluation($conn, $company_id, (string)$bank['id'], $period_end);
        $items[] = ['side' => 'bank', 'label' => trim("{$bank['bank_name']} {$bank['bank_number']}"), 'currency' => strtoupper((string)$bank['currency_code'])] + $calc;
        $need[strtoupper((string)$bank['currency_code'])] = true;
    }

    $rates = [];
    foreach (array_keys($need) as $code) {
        // Dua query, bukan join: collation id di currency_closing_rate berbeda dengan di currency.
        $currency = dbOne($conn, "SELECT id FROM " . APP_SCHEMA . ".currency WHERE UPPER(TRIM(currency_name)) = ? AND deleted_at IS NULL ORDER BY created_at ASC LIMIT 1", [$code]);
        $rate = $currency ? dbOne($conn, "SELECT rate FROM " . APP_SCHEMA . ".currency_closing_rate
            WHERE company_id = ? AND currency_id = ? AND period_end = ? AND deleted_at IS NULL LIMIT 1", [$company_id, $currency['id'], $period_end]) : null;
        $rates[] = ['currency_id' => $currency['id'] ?? null, 'currency' => $code, 'rate' => $rate ? bcadd((string)$rate['rate'], '0', 6) : null];
    }

    $status = !$items && !$errors ? 'none' : 'done';
    foreach ($items as $i) {
        if ($i['status'] === 'error') {
            $errors[] = "{$i['label']} {$i['currency']}: {$i['message']}";
        } elseif ($i['status'] === 'ok') {
            $status = 'ready';
        }
    }
    return ['period_end' => $period_end, 'status' => $errors ? 'error' : $status, 'items' => $items, 'rates' => $rates, 'errors' => $errors];
}

/** Simpan kurs penutupan satu mata uang. Kurs yang sudah dipakai revaluasi tidak boleh diganti. */
function setClosingRate($conn, string $company_id, string $currency_id, string $period_end, string $rate, string $username): void {
    if (!isSqlDecimal($rate, false) || bccomp($rate, '0', 6) <= 0) {
        throw new InvalidArgumentException('rate harus angka lebih dari 0');
    }
    $currency = dbOne($conn, "SELECT id, currency_name FROM " . APP_SCHEMA . ".currency WHERE id = ? AND deleted_at IS NULL LIMIT 1", [$currency_id]);
    if (!$currency || fxIsIdrCurrency((string)$currency['currency_name'])) {
        throw new InvalidArgumentException('Mata uang tidak ditemukan atau bukan valas');
    }
    $used = dbOne($conn, "SELECT id FROM " . APP_SCHEMA . ".fx_revaluation_subledger WHERE company_id = ? AND currency_id = ? AND period_end = ? LIMIT 1",
        [$company_id, $currency_id, $period_end]);
    // Collation id di fx_revaluation berbeda dengan di bank_account, jadi rekeningnya dicocokkan lewat parameter.
    foreach ($used ? [] : dbAll($conn, "SELECT bank_account_id FROM " . APP_SCHEMA . ".fx_revaluation WHERE company_id = ? AND period_end = ?", [$company_id, $period_end]) as $r) {
        $used = $used ?? dbOne($conn, "SELECT id FROM " . APP_SCHEMA . ".bank_account WHERE id = ? AND currency_id = ? LIMIT 1", [$r['bank_account_id'], $currency_id]);
    }
    if ($used) {
        throw new BusinessRuleException("Kurs {$currency['currency_name']} per $period_end sudah dipakai revaluasi, jadi tidak bisa diganti", 409);
    }
    dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".currency_closing_rate (id, company_id, currency_id, period_end, rate, created_by, created_at)
        VALUES (?, ?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE rate = VALUES(rate), deleted_at = NULL",
        [generateUUID(), $company_id, $currency_id, $period_end, bcadd($rate, '0', 6), $username]);
    insertAuditLog($conn, $company_id, 'currency_closing_rate', $currency_id, 'closing_rate_set', $username, "{$currency['currency_name']} per $period_end: $rate");
}

/** Posting semua revaluasi valas satu akhir bulan. Ditolak seluruhnya bila ada yang belum bisa dihitung. */
function postFxRevaluations($conn, string $company_id, string $period_end, string $username): array {
    if ($period_end > date('Y-m-d')) {
        throw new BusinessRuleException("Revaluasi per $period_end baru bisa diposting setelah bulannya berakhir", 409);
    }
    $preview = previewFxRevaluation($conn, $company_id, $period_end);
    if ($preview['status'] === 'error') {
        throw new BusinessRuleException('Revaluasi belum bisa diposting: ' . implode('; ', $preview['errors']), 409);
    }
    if ($preview['status'] !== 'ready') {
        return ['period_end' => $period_end, 'posted' => []];
    }
    // Satu transaksi untuk semuanya. Posting di dalamnya melaporkan galat lewat status, jadi setiap galat
    // dilempar di sini supaya tidak ada revaluasi yang masuk sebagian.
    $posted = [];
    $collect = function (array $row, string $label) use (&$posted) {
        if ($row['status'] === 'error') {
            throw new BusinessRuleException("Revaluasi $label gagal: {$row['message']}", 409);
        }
        if ($row['status'] === 'posted') {
            $posted[] = ['label' => $label, 'currency' => $row['currency'], 'adjustment_idr' => $row['adjustment_idr'], 'general_journal_id' => $row['general_journal_id']];
        }
    };
    txBegin($conn);
    try {
        foreach (['ar' => 'Piutang', 'ap' => 'Utang'] as $side => $label) {
            $res = postSubledgerRevaluation($conn, $company_id, $side, $period_end, $username);
            if ($res['status'] === 'error' && !$res['currencies']) {
                throw new BusinessRuleException("Revaluasi $label gagal: {$res['message']}", 409);
            }
            foreach ($res['currencies'] as $c) {
                $collect($c, $label);
            }
        }
        foreach (foreignBankAccountsWithActivity($conn, $company_id, $period_end) as $bank) {
            $collect(postBankRevaluation($conn, $company_id, (string)$bank['id'], $period_end, $username), (string)$bank['bank_name']);
        }
        txCommit($conn);
    } catch (Throwable $e) {
        txRollback($conn);
        throw $e;
    }
    return ['period_end' => $period_end, 'posted' => $posted];
}

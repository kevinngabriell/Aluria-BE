<?php

require_once __DIR__ . '/sql_numeric.php';

// ── Baris jurnal pelunasan (BE-TRX-08, R2-BE-96) ──────────────────────────────
// Murni (tanpa database), supaya keseimbangan jurnal bisa diuji di tests/finance_payment_settlement_test.php.
// postFinancePaymentSettlement() di finance/finance-payment/index.php yang mencari akun, lalu memanggil ini.
//
// Nilai pelunasan dalam mata uang pembayaran (string desimal):
//   paid       : jumlah yang ditransfer antar pihak (mengurangi tagihan)
//   discount   : diskon pelunasan (mengurangi tagihan). Pelanggan: akun kontra pendapatan "Potongan Penjualan",
//                jadi mengurangi penjualan. Supplier: akun default diskon pelunasan (beban).
//   withholding: PPh yang dipotong (mengurangi tagihan, akun PPh dibayar dimuka / hutang PPh)
//   bank_fee   : biaya admin bank (TIDAK mengurangi tagihan; mengurangi saldo bank, akun beban)
//
// Tanda baris mengikuti postGeneralJournalEntry(): amount positif = menambah saldo normal akun.
//   Penjualan: Cr piutang (carrying), Dr bank (paid - biaya), Dr biaya bank, Dr diskon, Dr PPh dibayar dimuka.
//   Pembelian: Dr hutang (carrying), Cr bank (paid + biaya), Dr biaya bank, Cr diskon, Cr hutang PPh.
// Tanda baris diskon mengikuti discount_account_type (default 'expense'), sama seperti fx_account_type.
// carrying = (paid + diskon + PPh) × kurs invoice. Selisih terhadap nilai IDR yang diterima dibukukan ke
// akun selisih kurs. Jumlah debet sama dengan kredit by construction.
//
// Mengembalikan ['lines' => [['account_code_id', 'amount'], ...], 'fx_debit' => string, 'fx_pending' => bool].
// fx_pending = true kalau ada selisih kurs tapi fx_account_id kosong; baris selisih kurs tidak dibuat.
// Melempar InvalidArgumentException kalau input tidak konsisten (bukan kesalahan user).
function buildFinancePaymentSettlementLines(array $p): array {
    foreach (['paid', 'discount', 'withholding', 'bank_fee', 'payment_kurs', 'invoice_kurs'] as $key) {
        if (!isset($p[$key]) || !isSqlDecimal((string)$p[$key], false)) {
            throw new InvalidArgumentException("Nilai settlement tidak valid: $key");
        }
    }
    foreach (['bank_account_code_id', 'party_account_id'] as $key) {
        if (empty($p[$key])) {
            throw new InvalidArgumentException("Akun settlement wajib: $key");
        }
    }

    $is_customer = (bool)($p['is_customer'] ?? false);
    $paid        = (string)$p['paid'];
    $discount    = (string)$p['discount'];
    $withholding = (string)$p['withholding'];
    $bank_fee    = (string)$p['bank_fee'];

    $has_discount     = bccomp($discount, '0', 2) > 0;
    $has_withholding  = bccomp($withholding, '0', 2) > 0;
    $has_bank_fee     = bccomp($bank_fee, '0', 2) > 0;
    if ($has_discount && empty($p['discount_account_id'])) {
        throw new InvalidArgumentException('Diskon > 0 butuh discount_account_id');
    }
    if ($has_withholding && empty($p['withholding_account_id'])) {
        throw new InvalidArgumentException('PPh > 0 butuh withholding_account_id');
    }
    if ($has_bank_fee && empty($p['bank_fee_account_id'])) {
        throw new InvalidArgumentException('Biaya bank > 0 butuh bank_fee_account_id');
    }

    // Nilai IDR per komponen. Dibulatkan per komponen, sama dengan perilaku sebelumnya untuk paid dan diskon.
    $payment_kurs = (string)$p['payment_kurs'];
    $paid_idr     = roundMoneyHalfUp(bcmul($paid, $payment_kurs, 6), MONEY_SCALE);
    $disc_idr     = $has_discount    ? roundMoneyHalfUp(bcmul($discount, $payment_kurs, 6), MONEY_SCALE)    : '0.00';
    $wh_idr       = $has_withholding ? roundMoneyHalfUp(bcmul($withholding, $payment_kurs, 6), MONEY_SCALE) : '0.00';
    $fee_idr      = $has_bank_fee    ? roundMoneyHalfUp(bcmul($bank_fee, $payment_kurs, 6), MONEY_SCALE)    : '0.00';

    // Yang diterima dari / dibayarkan ke pihak, dalam IDR (tanpa biaya bank).
    $settled_idr = bcadd(bcadd($paid_idr, $disc_idr, MONEY_SCALE), $wh_idr, MONEY_SCALE);

    // Sisi debit diskon untuk pelanggan, sisi kredit untuk supplier, dengan tanda sesuai saldo normal akunnya.
    $disc_debit_normal = in_array($p['discount_account_type'] ?? 'expense', ['asset', 'expense'], true);
    $disc_amount       = $disc_debit_normal === $is_customer ? $disc_idr : bcmul($disc_idr, '-1', MONEY_SCALE);

    // Nilai piutang/hutang yang dilepas = (paid + diskon + PPh) × kurs invoice, sama dengan saat diakui.
    $face         = bcadd(bcadd($paid, $discount, 2), $withholding, 2);
    $carrying_idr = roundMoneyHalfUp(bcmul($face, (string)$p['invoice_kurs'], 6), MONEY_SCALE);

    $lines = [];
    if ($is_customer) {
        // Piutang dikredit. Bank menerima paid - biaya bank.
        $lines[] = ['account_code_id' => $p['party_account_id'], 'amount' => bcmul($carrying_idr, '-1', MONEY_SCALE)];
        // Pelunasan dari uang muka: "kas" adalah liabilitas uang muka pelanggan, didebit (tanda negatif), tanpa biaya bank.
        $cash_is_liability = (bool)($p['cash_is_liability'] ?? false);
        if ($cash_is_liability && $has_bank_fee) {
            throw new InvalidArgumentException('Pelunasan dari uang muka tidak boleh memakai biaya bank');
        }
        $cash_amount = $cash_is_liability ? bcmul($paid_idr, '-1', MONEY_SCALE) : bcsub($paid_idr, $fee_idr, MONEY_SCALE);
        $lines[] = ['account_code_id' => $p['bank_account_code_id'], 'amount' => $cash_amount];
        if ($has_bank_fee)    $lines[] = ['account_code_id' => $p['bank_fee_account_id'],   'amount' => $fee_idr];
        if ($has_discount)    $lines[] = ['account_code_id' => $p['discount_account_id'],   'amount' => $disc_amount];
        if ($has_withholding) $lines[] = ['account_code_id' => $p['withholding_account_id'], 'amount' => $wh_idr];
        // Selisih kurs dalam arah debit: positif = rugi (piutang dilepas lebih besar dari yang diterima).
        $fx_debit = bcsub($carrying_idr, $settled_idr, MONEY_SCALE);
    } else {
        // Hutang didebit. Bank mengeluarkan paid + biaya bank.
        $lines[] = ['account_code_id' => $p['party_account_id'], 'amount' => bcmul($carrying_idr, '-1', MONEY_SCALE)];
        $lines[] = ['account_code_id' => $p['bank_account_code_id'], 'amount' => bcmul(bcadd($paid_idr, $fee_idr, MONEY_SCALE), '-1', MONEY_SCALE)];
        if ($has_bank_fee)    $lines[] = ['account_code_id' => $p['bank_fee_account_id'],   'amount' => $fee_idr];
        if ($has_discount)    $lines[] = ['account_code_id' => $p['discount_account_id'],   'amount' => $disc_amount];
        // Hutang PPh bertambah (kredit).
        if ($has_withholding) $lines[] = ['account_code_id' => $p['withholding_account_id'], 'amount' => $wh_idr];
        // Selisih kurs dalam arah debit: positif = rugi, negatif = laba.
        $fx_debit = bcsub($settled_idr, $carrying_idr, MONEY_SCALE);
    }

    $fx_pending = false;
    if (bccomp($fx_debit, '0', MONEY_SCALE) !== 0) {
        if (empty($p['fx_account_id'])) {
            // Pemanggil yang menjawab: akun selisih kurs belum diatur (409), jadi jurnal tidak boleh diposting.
            $fx_pending = true;
        } else {
            // Tanda baris mengikuti saldo normal akun selisih kurs (asset/expense = debit positif).
            $is_debit_normal = in_array($p['fx_account_type'] ?? '', ['asset', 'expense'], true);
            $lines[] = ['account_code_id' => $p['fx_account_id'], 'amount' => $is_debit_normal ? $fx_debit : bcmul($fx_debit, '-1', MONEY_SCALE)];
        }
    }

    return ['lines' => $lines, 'fx_debit' => $fx_debit, 'fx_pending' => $fx_pending];
}

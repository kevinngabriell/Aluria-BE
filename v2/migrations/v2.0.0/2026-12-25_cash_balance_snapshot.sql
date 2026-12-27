-- =====================================================================================
-- 2026-12-25: snapshot saldo kas per rekening per bulan (R2-BE-94).
--
-- Tiga tabel baru. Tidak mengubah tabel yang sudah ada, dan aman dijalankan ulang (IF NOT EXISTS).
--
-- 1. cash_book_balance_state: perusahaan yang snapshot-nya sudah dibangun. Pembaca saldo memakai snapshot
--    hanya untuk perusahaan yang ada di sini. Sebelum itu mereka tetap membaca buku kas penuh.
-- 2. cash_book_row_ledger: kontribusi tiap baris buku kas yang sudah dibukukan (voucher atau pembayaran):
--    rekening, bulan, dan jumlah signed. Dengan ini sinkron bisa mengurangi nilai lama sebelum menulis nilai baru.
-- 3. cash_book_balance_monthly: jumlah kontribusi per (perusahaan, rekening, bulan).
--
-- Saldo "sampai sekarang" = SUM(amount) per rekening di cash_book_balance_monthly. Sumbernya sama dengan
-- buildCashBookUnion(), jadi hasilnya identik dengan buku kas (dicek lewat scripts/rebuild_cash_balance.php --check).
--
-- Tipe dan collation id mengikuti tabel sumber (varchar(50), utf8mb4_general_ci), supaya join tidak mematikan index.
--
-- Cara pakai setelah migrasi:
--   php v2/scripts/rebuild_cash_balance.php            # bangun snapshot semua perusahaan
--   php v2/scripts/rebuild_cash_balance.php --check    # bandingkan snapshot dengan buku kas, exit 1 bila beda
-- =====================================================================================

CREATE TABLE IF NOT EXISTS cash_book_balance_state (
    company_id  VARCHAR(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
    built_at    DATETIME NOT NULL,
    PRIMARY KEY (company_id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS cash_book_row_ledger (
    row_id           VARCHAR(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
    company_id       VARCHAR(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
    source_kind      ENUM('ft', 'fp') NOT NULL,
    bank_account_id  VARCHAR(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
    period_month     DATE NOT NULL,
    amount           DECIMAL(20, 2) NOT NULL,
    PRIMARY KEY (row_id),
    KEY idx_cbl_company_bank_period (company_id, bank_account_id, period_month)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS cash_book_balance_monthly (
    company_id       VARCHAR(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
    bank_account_id  VARCHAR(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
    period_month     DATE NOT NULL,
    amount           DECIMAL(20, 2) NOT NULL DEFAULT 0.00,
    PRIMARY KEY (company_id, bank_account_id, period_month)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_general_ci;

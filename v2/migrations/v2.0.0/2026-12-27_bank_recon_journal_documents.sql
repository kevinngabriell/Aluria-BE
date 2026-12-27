-- =====================================================================================
-- 2026-12-27: rekonsiliasi bank bisa mencocokkan mutasi yang hanya ada sebagai jurnal
-- (pengembalian kas retur, jurnal manual). Jalankan SETELAH 2026-12-25_bank_statement_match_link.sql.
-- Aman dijalankan ulang. Hanya menambah nilai ENUM; baris yang sudah ada tidak berubah.
-- =====================================================================================

ALTER TABLE bank_statement_line
    MODIFY COLUMN matched_document_type ENUM('finance_transaction','finance_payment','general_journal') NULL DEFAULT NULL;

ALTER TABLE bank_statement_match
    MODIFY COLUMN document_type ENUM('finance_transaction','finance_payment','general_journal') NOT NULL;

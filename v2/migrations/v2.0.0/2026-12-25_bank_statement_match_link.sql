-- =====================================================================================
-- 2026-12-25: pencocokan rekening koran satu-banyak (R2-BE-96, pecahan).
--   - bank_statement_match: satu baris per dokumen buku yang dicocokkan ke satu baris rekening koran.
--     Satu baris rekening koran bisa dicocokkan ke banyak dokumen (jumlahnya harus sama persis dengan
--     jumlah baris). Satu dokumen hanya boleh terhubung sekali per rekening bank (unique key), sehingga
--     transfer antar rekening bisa dicocokkan di rekening asal dan rekening tujuan.
--   - Backfill: pencocokan lama (1 dokumen per baris) dipindahkan ke tabel ini. Jumlah dan tanggal buku
--     sama dengan baris rekening koran karena pencocokan lama mensyaratkan keduanya persis sama.
--
-- Aman dijalankan ulang. Tidak mengubah baris rekening koran.
-- =====================================================================================

CREATE TABLE IF NOT EXISTS bank_statement_match (
    id                  VARCHAR(36)   NOT NULL,
    company_id          VARCHAR(36)   NOT NULL,
    statement_line_id   VARCHAR(36)   NOT NULL,
    bank_account_id     VARCHAR(36)   NOT NULL,
    document_type       ENUM('finance_transaction','finance_payment') NOT NULL,
    document_id         VARCHAR(36)   NOT NULL,
    book_date           DATE          NOT NULL,
    book_amount         DECIMAL(18,2) NOT NULL,
    created_by          VARCHAR(255)  NULL DEFAULT NULL,
    created_at          DATETIME      NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_bsm_document (company_id, bank_account_id, document_type, document_id),
    KEY idx_bsm_line (statement_line_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO bank_statement_match (id, company_id, statement_line_id, bank_account_id, document_type, document_id, book_date, book_amount, created_by, created_at)
SELECT UUID(), l.company_id, l.id, l.bank_account_id, l.matched_document_type, l.matched_document_id, l.line_date, l.amount,
       l.matched_by, COALESCE(l.matched_at, NOW())
FROM bank_statement_line l
WHERE l.match_status = 'matched' AND l.deleted_at IS NULL
  AND l.matched_document_type IS NOT NULL AND l.matched_document_id IS NOT NULL;

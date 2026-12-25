-- R2-BE-97: anggaran per akun per bulan, dan jurnal pembalik otomatis.
-- Belum diterapkan ke dev/prod. Jalankan setelah tinjauan. Aman diulang (IF NOT EXISTS), kecuali ALTER di bawah:
-- jalankan sekali.

CREATE TABLE IF NOT EXISTS `budget` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `budget_year` smallint NOT NULL,
  `budget_name` varchar(200) COLLATE utf8mb4_general_ci NOT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_budget_company_year` (`company_id`, `budget_year`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `budget_line` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `budget_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `account_code_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `period_month` tinyint NOT NULL COMMENT '1 sampai 12',
  `amount` decimal(20,2) NOT NULL DEFAULT '0.00',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_budget_line` (`budget_id`, `account_code_id`, `period_month`),
  CONSTRAINT `fk_budget_line_budget` FOREIGN KEY (`budget_id`) REFERENCES `budget` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Jurnal dengan tanggal pembalik: di tanggal itu sistem memposting jurnal kebalikannya (lihat finance/auto-reversal).
ALTER TABLE `general_journal`
  ADD COLUMN `auto_reverse_on` date DEFAULT NULL,
  ADD COLUMN `auto_reversed_journal_id` varchar(50) DEFAULT NULL,
  ADD KEY `idx_gj_auto_reverse` (`company_id`, `auto_reverse_on`);

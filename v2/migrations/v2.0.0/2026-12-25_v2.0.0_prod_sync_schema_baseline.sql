-- =====================================================================================
-- 2026-12-25: baseline skema v2.0.0 dari aluria_dev (R2-BE-40).
--
-- Berkas ini menggantikan peran prod_sync 2026-10-23 sebagai potret skema TERBARU. Dibuat dari
-- `mysqldump --no-data` (READ-ONLY, tanpa data) atas skema aluria_dev, 82 tabel. Semua DDL memakai
-- CREATE TABLE IF NOT EXISTS, dan semua DROP TABLE dibuang, jadi berkas ini tidak menghapus apa pun.
--
-- BATASAN (wajib dibaca sebelum dijalankan):
--   * Hanya membuat tabel yang BELUM ada. Tabel yang sudah ada (misalnya di prod) TIDAK diubah.
--     Kolom atau index yang hilang di tabel lama harus ditambahkan lewat migrasi ALTER tersendiri,
--     yang disusun dari diff skema (lihat docs/migrations). Berkas ini tidak menutup selisih itu.
--   * Tidak memuat data, tidak memuat seed (permission, akun default, master), dan tidak memuat
--     langkah konversi data dari prod_sync 2026-10-23 (berkas itu tetap ada dan tidak diubah).
--   * Jalankan dengan database APP schema sebagai default (mis. aluria_dev). Jangan jalankan ke aluria
--     (prod) tanpa instruksi pemilik (D11). Migrasi ke dev dilakukan oleh agen migrasi.
--   * Setelah diterapkan dan diverifikasi, catat dengan:
--       php v2/scripts/migration_status.php --record=2026-12-25_v2.0.0_prod_sync_schema_baseline.sql --by=<nama> --execute
-- =====================================================================================


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!50503 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `account_code` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `account_code` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `account_code_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `account_code_name_alias` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `account_type` enum('asset','liability','equity','revenue','expense') COLLATE utf8mb4_general_ci NOT NULL,
  `report_group` varchar(32) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `parent_account_code_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  `is_default_receivable` tinyint(1) NOT NULL DEFAULT '0',
  `is_default_payable` tinyint(1) NOT NULL DEFAULT '0',
  `is_default_sales_revenue` tinyint(1) NOT NULL DEFAULT '0',
  `is_default_purchase_expense` tinyint(1) NOT NULL DEFAULT '0',
  `is_default_payment_discount` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_account_code` (`company_id`,`account_code`),
  KEY `idx_company` (`company_id`),
  KEY `idx_parent_account` (`parent_account_code_id`),
  CONSTRAINT `fk_account_parent` FOREIGN KEY (`parent_account_code_id`) REFERENCES `account_code` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `accounting_period` (
  `id` varchar(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id` varchar(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `period` char(7) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'YYYY-MM',
  `status` enum('open','closed') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'open',
  `closed_by` varchar(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `closed_at` datetime DEFAULT NULL,
  `created_by` varchar(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_by` varchar(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_accounting_period` (`company_id`,`period`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `api_error_log` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `error_level` enum('critical','error','warning') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'error',
  `http_status` int NOT NULL,
  `endpoint` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `method` varchar(10) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `error_message` text COLLATE utf8mb4_general_ci NOT NULL,
  `file` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `line` int DEFAULT NULL,
  `user_identifier` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `request_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `ip_address` varchar(45) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `user_agent` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_error_level` (`error_level`),
  KEY `idx_http_status` (`http_status`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_company` (`company_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `approval_action_token` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'also the URL token',
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `notification_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `source_module` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `source_document_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `target_user_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_source_doc` (`source_module`,`source_document_id`),
  KEY `idx_target_user` (`target_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `audit_log` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `module` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'e.g. sales_order, purchase_order, finance_transaction',
  `reference_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'PK of the record being audited',
  `action` varchar(100) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'e.g. created, approved, rejected, updated',
  `action_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `action_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `notes` varchar(1000) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `changes` json DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_company_module_ref` (`company_id`,`module`,`reference_id`),
  KEY `idx_action_at` (`action_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `bank_account` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `bank_number` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `bank_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `bank_branch` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `currency_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `is_primary` tinyint(1) NOT NULL DEFAULT '0',
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  `account_code_id` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bank_account` (`company_id`,`bank_number`),
  KEY `idx_company` (`company_id`),
  KEY `idx_currency` (`currency_id`),
  KEY `fk_ba_account_code` (`account_code_id`),
  CONSTRAINT `fk_ba_account_code` FOREIGN KEY (`account_code_id`) REFERENCES `account_code` (`id`),
  CONSTRAINT `fk_bank_currency` FOREIGN KEY (`currency_id`) REFERENCES `currency` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `clone_id_map` (
  `entity_type` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `old_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `new_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  PRIMARY KEY (`entity_type`,`old_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `company_setting` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `setting_key` varchar(100) COLLATE utf8mb4_general_ci NOT NULL,
  `setting_value` text COLLATE utf8mb4_general_ci NOT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_company_setting_key` (`company_id`,`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `company_setting_detail` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `setting_menu_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `is_tab` tinyint(1) NOT NULL DEFAULT '0',
  `tab_count` tinyint NOT NULL DEFAULT '0',
  `is_data` tinyint(1) NOT NULL DEFAULT '0',
  `data_url` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `is_can_new` tinyint(1) NOT NULL DEFAULT '0',
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_setting_menu` (`setting_menu_id`),
  CONSTRAINT `fk_setting_detail_menu` FOREIGN KEY (`setting_menu_id`) REFERENCES `company_setting_menu` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `company_setting_menu` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `setting_image` longblob,
  `setting_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `setting_caption` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_company` (`company_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `currency` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `currency_code` char(3) COLLATE utf8mb4_general_ci NOT NULL,
  `currency_symbol` varchar(5) COLLATE utf8mb4_general_ci NOT NULL,
  `currency_name` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_currency_code` (`currency_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `currency_closing_rate` (
  `id` varchar(36) NOT NULL,
  `company_id` varchar(36) NOT NULL,
  `currency_id` varchar(36) NOT NULL,
  `period_end` date NOT NULL,
  `rate` decimal(18,6) NOT NULL,
  `created_by` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_currency_closing_rate` (`company_id`,`currency_id`,`period_end`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `customer` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'was customer.company_id (confusingly named PK) -- see audit §2',
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'tenant owner (was customer.company)',
  `customer_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `customer_address` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `customer_phone` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `customer_pic_name` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `customer_pic_contact` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `customer_top_days` int DEFAULT NULL COMMENT 'Terms of Payment in days',
  `npwp` varchar(25) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'Indonesian tax ID, required for Faktur Pajak',
  `tax_invoice_name` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'legal name on file with DJP, may differ from customer_name',
  `tax_invoice_address` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'address on file with DJP, may differ from customer_address',
  `credit_limit` decimal(20,2) DEFAULT NULL COMMENT 'max outstanding balance before new orders should be blocked/flagged',
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_company` (`company_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `document_center` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `document_name` varchar(500) COLLATE utf8mb4_general_ci NOT NULL,
  `document_file_size` bigint NOT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_company` (`company_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `document_sequence` (
  `id` varchar(36) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(36) COLLATE utf8mb4_general_ci NOT NULL,
  `document_type` enum('purchase_order','sales_order','sales_delivery','sales_invoice','sales_sppb','purchase_return','sales_return','general_journal') COLLATE utf8mb4_general_ci NOT NULL,
  `type_id` varchar(64) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'none',
  `scope_key` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `last_sequence` int NOT NULL DEFAULT '0',
  `updated_by` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sequence` (`company_id`,`document_type`,`type_id`,`scope_key`),
  KEY `idx_document_sequence_company` (`company_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `document_signature` (
  `id` varchar(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `document_type` enum('sales_order','sales_sppb','sales_profit') CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `created_by_names` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  `acknowledged_by_names` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  `approved_by_names` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_by` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_by` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_document_signature` (`company_id`,`document_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `document_watermark` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `watermark_name` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  `watermark` longblob,
  `file_key` varchar(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_company` (`company_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `employee_profile` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `app_user_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `gender` enum('male','female') COLLATE utf8mb4_general_ci DEFAULT NULL,
  `birth_date` date DEFAULT NULL,
  `address` text COLLATE utf8mb4_general_ci,
  `emergency_contact_name` varchar(200) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `emergency_contact_phone` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `employee_code` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `department` varchar(200) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `employment_type` enum('full_time','part_time','contract','intern') COLLATE utf8mb4_general_ci DEFAULT NULL,
  `join_date` date DEFAULT NULL,
  `supervisor_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `work_location` varchar(200) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_employee_profile_app_user` (`app_user_id`),
  UNIQUE KEY `uq_employee_profile_company_code` (`company_id`,`employee_code`),
  KEY `idx_employee_profile_company` (`company_id`),
  KEY `idx_employee_profile_supervisor` (`supervisor_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `file_object` (
  `id` varchar(36) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `file_key` varchar(512) COLLATE utf8mb4_general_ci NOT NULL,
  `file_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `content_type` varchar(127) COLLATE utf8mb4_general_ci NOT NULL,
  `file_size` bigint unsigned NOT NULL,
  `sha256` char(64) COLLATE utf8mb4_general_ci NOT NULL,
  `module` varchar(64) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'general',
  `ref_id` varchar(64) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `uploaded_by` varchar(64) COLLATE utf8mb4_general_ci NOT NULL,
  `uploaded_at` datetime NOT NULL,
  `deleted_by` varchar(64) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_file_object_key` (`file_key`),
  KEY `idx_file_object_company_module` (`company_id`,`module`,`ref_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `finance_category` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `category_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `category_type` enum('debit','credit') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'debit',
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `finance_payment` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'renamed from financeItem, see audit §4 row 14',
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `invoice_number` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `paid_amount` decimal(18,2) NOT NULL,
  `due_amount` decimal(20,2) DEFAULT NULL,
  `customer_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `supplier_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `payment_date` date DEFAULT NULL,
  `form_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `bank_account_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `exchange_rate` decimal(18,4) DEFAULT NULL COMMENT 'was rate',
  `cheque_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `cheque_date` date DEFAULT NULL,
  `cheque_amount` decimal(20,2) DEFAULT NULL,
  `memo` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `recipient` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'was penerima',
  `discount_amount` decimal(20,2) NOT NULL DEFAULT '0.00',
  `transaction_status` enum('draft','submitted','partially_approved','posted','rejected') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'draft',
  `approved_by_owner_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `approved_by_owner_at` datetime DEFAULT NULL,
  `approved_by_treasury_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `approved_by_treasury_at` datetime DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_company` (`company_id`),
  KEY `idx_customer_bank` (`customer_id`,`bank_account_id`),
  KEY `idx_supplier` (`supplier_id`),
  KEY `fk_fp_bank` (`bank_account_id`),
  CONSTRAINT `fk_fp_bank` FOREIGN KEY (`bank_account_id`) REFERENCES `bank_account` (`id`),
  CONSTRAINT `fk_fp_customer` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`id`),
  CONSTRAINT `fk_fp_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `supplier` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `finance_transaction` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `voucher_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `bank_account_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `transaction_date` date NOT NULL,
  `memo` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `amount` decimal(20,2) NOT NULL,
  `exchange_rate` decimal(18,6) DEFAULT NULL,
  `cheque_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `payee` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `finance_category_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `transaction_status` enum('draft','submitted','partially_approved','posted','rejected') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'draft',
  `approved_by_owner_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `approved_by_owner_at` datetime DEFAULT NULL,
  `approved_by_treasury_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `approved_by_treasury_at` datetime DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_company_date` (`company_id`,`transaction_date`),
  KEY `idx_bank` (`bank_account_id`),
  KEY `idx_category` (`finance_category_id`),
  CONSTRAINT `fk_ft_bank` FOREIGN KEY (`bank_account_id`) REFERENCES `bank_account` (`id`),
  CONSTRAINT `fk_ft_category` FOREIGN KEY (`finance_category_id`) REFERENCES `finance_category` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `finance_transaction_detail` (
  `id` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `finance_transaction_id` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `account_code_id` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `amount` decimal(20,2) NOT NULL,
  `memo` varchar(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_by` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ft` (`finance_transaction_id`),
  KEY `idx_account_code` (`account_code_id`),
  CONSTRAINT `fk_ftd_account_code` FOREIGN KEY (`account_code_id`) REFERENCES `account_code` (`id`),
  CONSTRAINT `fk_ftd_ft` FOREIGN KEY (`finance_transaction_id`) REFERENCES `finance_transaction` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `fx_revaluation` (
  `id` varchar(36) NOT NULL,
  `company_id` varchar(36) NOT NULL,
  `bank_account_id` varchar(36) NOT NULL,
  `period_end` date NOT NULL,
  `valas_balance` decimal(18,2) NOT NULL,
  `closing_rate` decimal(18,6) NOT NULL,
  `carrying_idr` decimal(18,2) NOT NULL,
  `adjustment_idr` decimal(18,2) NOT NULL,
  `general_journal_id` varchar(36) DEFAULT NULL,
  `created_by` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_fx_revaluation` (`company_id`,`bank_account_id`,`period_end`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `fx_revaluation_subledger` (
  `id` varchar(36) NOT NULL,
  `company_id` varchar(36) NOT NULL,
  `side` enum('ar','ap') NOT NULL,
  `currency_id` varchar(36) NOT NULL,
  `period_end` date NOT NULL,
  `invoices` int NOT NULL,
  `valas_balance` decimal(18,2) NOT NULL,
  `closing_rate` decimal(18,6) NOT NULL,
  `carrying_idr` decimal(18,2) NOT NULL,
  `fair_idr` decimal(18,2) NOT NULL,
  `adjustment_idr` decimal(18,2) NOT NULL,
  `general_journal_id` varchar(36) DEFAULT NULL,
  `reversal_general_journal_id` varchar(36) DEFAULT NULL,
  `reversal_date` date DEFAULT NULL,
  `created_by` varchar(100) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_frs` (`company_id`,`side`,`currency_id`,`period_end`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `general_journal` (
  `id` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `journal_number` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  `transaction_date` date NOT NULL,
  `memo` varchar(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  `source_module` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  `source_document_id` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  `transaction_status` enum('draft','submitted','partially_approved','posted','rejected') CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'posted',
  `created_by` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  `deleted_flag` tinyint(1) GENERATED ALWAYS AS (if((`deleted_at` is null),0,NULL)) VIRTUAL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gj_source_active` (`company_id`,`source_module`,`source_document_id`,`deleted_flag`),
  KEY `idx_company_date` (`company_id`,`transaction_date`),
  KEY `idx_source` (`source_module`,`source_document_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `general_journal_detail` (
  `id` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `general_journal_id` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `account_code_id` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `amount` decimal(20,2) NOT NULL,
  `memo` varchar(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_by` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_gj` (`general_journal_id`),
  KEY `idx_account_code` (`account_code_id`),
  CONSTRAINT `fk_gjd_account_code` FOREIGN KEY (`account_code_id`) REFERENCES `account_code` (`id`),
  CONSTRAINT `fk_gjd_gj` FOREIGN KEY (`general_journal_id`) REFERENCES `general_journal` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `general_journal_request` (
  `id` varchar(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `company_id` varchar(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `transaction_date` date NOT NULL,
  `memo` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `lines` json NOT NULL,
  `status` enum('submitted','posted','rejected') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'submitted',
  `general_journal_id` varchar(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `reject_reason` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_by` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `approved_by` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `updated_by` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_gjr_company_status` (`company_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `idempotency_key` (
  `user_id` varchar(64) COLLATE utf8mb4_general_ci NOT NULL,
  `idempotency_key` varchar(128) COLLATE utf8mb4_general_ci NOT NULL,
  `request_hash` char(64) COLLATE utf8mb4_general_ci NOT NULL,
  `response_code` smallint unsigned DEFAULT NULL,
  `response_message` varchar(1000) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `response_data` mediumtext COLLATE utf8mb4_general_ci,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`user_id`,`idempotency_key`),
  KEY `idx_idempotency_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `legacy_id_map` (
  `entity_type` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'e.g. supplier, purchase_order, finance_transaction',
  `legacy_id` varchar(500) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'original Venken PK value, pre-migration',
  `new_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'new UUID PK in aluria_dev',
  `migrated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`entity_type`,`legacy_id`),
  UNIQUE KEY `uq_new_id` (`entity_type`,`new_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `notification` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `type` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'approval_pending | approval_approved | approval_rejected | digest_daily',
  `source_module` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'sales_order | purchase_order | finance_transaction | finance_payment',
  `source_document_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `title` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `body` text COLLATE utf8mb4_general_ci NOT NULL,
  `target_user_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `read_at` datetime DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_company_target_unread` (`company_id`,`target_user_id`,`read_at`),
  KEY `idx_source` (`source_module`,`source_document_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `notification_delivery` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `notification_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `channel` enum('in_app','whatsapp') COLLATE utf8mb4_general_ci NOT NULL,
  `recipient_user_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `recipient_phone` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `status` enum('queued','sent','delivered','failed','skipped') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'queued',
  `error_message` text COLLATE utf8mb4_general_ci,
  `sent_at` datetime DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_notification` (`notification_id`),
  KEY `idx_company_channel_status` (`company_id`,`channel`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `notification_outbox` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `notification_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `delivery_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `channel` enum('whatsapp') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'whatsapp',
  `recipient_user_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `recipient_phone` varchar(20) COLLATE utf8mb4_general_ci NOT NULL,
  `payload` json NOT NULL,
  `status` enum('pending','processing','sent','failed') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'pending',
  `attempts` int NOT NULL DEFAULT '0',
  `next_attempt_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `locked_at` datetime DEFAULT NULL,
  `last_error` text COLLATE utf8mb4_general_ci,
  `sent_at` datetime DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_outbox_due` (`status`,`next_attempt_at`),
  KEY `idx_outbox_delivery` (`delivery_id`),
  KEY `idx_outbox_company` (`company_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `origin` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `origin_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `region_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `is_free_trade` tinyint(1) NOT NULL DEFAULT '0',
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_origin_region` (`region_id`),
  CONSTRAINT `fk_origin_region` FOREIGN KEY (`region_id`) REFERENCES `region` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `payment_method` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `method_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `payment_term` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `term_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `days` int DEFAULT NULL COMMENT 'e.g. NET30 -> 30',
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `payment_webhook_event` (
  `id` varchar(100) COLLATE utf8mb4_general_ci NOT NULL,
  `event_type` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `order_id` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `received_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_order` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `ppn_type` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `ppn_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `ppn_percentage` decimal(5,2) DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `product` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'was skuID',
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `product_name` varchar(500) COLLATE utf8mb4_general_ci NOT NULL,
  `product_code` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `product_desc` varchar(1000) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `hs_code` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'Harmonized System code, required for customs/PIB/PEB docs',
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_company` (`company_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `public_holiday` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `holiday_date` date NOT NULL,
  `label` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_company_date` (`company_id`,`holiday_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `purchase_invoice` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `invoice_display_number` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `purchase_order_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `supplier_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `invoice_date` date NOT NULL,
  `due_date` date DEFAULT NULL,
  `ship_date` date NOT NULL,
  `tax_invoice_number` varchar(30) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'supplier Faktur Pajak series number received',
  `kurs` decimal(18,4) DEFAULT NULL,
  `term_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `status_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `approved_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  `deleted_flag` tinyint(1) GENERATED ALWAYS AS (if((`deleted_at` is null),0,NULL)) VIRTUAL,
  `voided_at` datetime DEFAULT NULL,
  `voided_by` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `void_reason` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_invoice_display_number` (`company_id`,`invoice_display_number`),
  UNIQUE KEY `uq_pinv_display_active` (`company_id`,`supplier_id`,`invoice_display_number`,`deleted_flag`),
  KEY `idx_company` (`company_id`),
  KEY `idx_po` (`purchase_order_id`),
  KEY `idx_supplier` (`supplier_id`),
  KEY `fk_pi_term` (`term_id`),
  KEY `fk_pi_status` (`status_id`),
  KEY `idx_company_status` (`company_id`,`status_id`),
  CONSTRAINT `fk_pi_po` FOREIGN KEY (`purchase_order_id`) REFERENCES `purchase_order` (`id`),
  CONSTRAINT `fk_pi_status` FOREIGN KEY (`status_id`) REFERENCES `purchase_status` (`id`),
  CONSTRAINT `fk_pi_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `supplier` (`id`),
  CONSTRAINT `fk_pi_term` FOREIGN KEY (`term_id`) REFERENCES `payment_term` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `purchase_invoice_item` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `purchase_invoice_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `product_name` varchar(500) COLLATE utf8mb4_general_ci NOT NULL,
  `product_id` char(36) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `quantity` decimal(15,3) NOT NULL,
  `packaging_size` decimal(15,3) NOT NULL,
  `unit_price` decimal(18,3) NOT NULL,
  `vat` decimal(18,2) DEFAULT NULL,
  `total` decimal(18,2) DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_invoice` (`purchase_invoice_id`),
  KEY `idx_purchase_invoice_item_product_id` (`product_id`),
  CONSTRAINT `fk_pii_invoice` FOREIGN KEY (`purchase_invoice_id`) REFERENCES `purchase_invoice` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `purchase_order` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `po_display_number` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'human-facing PO-2026-001 style, decoupled from PK',
  `po_date` date NOT NULL,
  `supplier_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `shipment_method` enum('FOB','CIF','EXW','CFR','CIP','DAP','DDP','FCA') COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'Incoterms',
  `shipment_period_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `term_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `payment_method_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `origin_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `shipping_marks` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `remarks` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `status_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `type_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `currency_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `ppn_type_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `approved_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'app_user_id, enforced at app layer',
  `approved_at` datetime DEFAULT NULL,
  `container_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `bl_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'Bill of Lading number',
  `vessel_name` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `etd_date` date DEFAULT NULL COMMENT 'Estimated Time of Departure',
  `eta_date` date DEFAULT NULL COMMENT 'Estimated Time of Arrival',
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_po_display_number` (`company_id`,`po_display_number`),
  KEY `idx_company_status` (`company_id`,`status_id`),
  KEY `idx_company_date` (`company_id`,`po_date`),
  KEY `idx_supplier` (`supplier_id`),
  KEY `fk_po_term` (`term_id`),
  KEY `fk_po_payment` (`payment_method_id`),
  KEY `fk_po_origin` (`origin_id`),
  KEY `fk_po_status` (`status_id`),
  KEY `fk_po_type` (`type_id`),
  KEY `fk_po_currency` (`currency_id`),
  KEY `fk_po_ppn` (`ppn_type_id`),
  KEY `fk_po_shipment_period` (`shipment_period_id`),
  CONSTRAINT `fk_po_currency` FOREIGN KEY (`currency_id`) REFERENCES `currency` (`id`),
  CONSTRAINT `fk_po_origin` FOREIGN KEY (`origin_id`) REFERENCES `origin` (`id`),
  CONSTRAINT `fk_po_payment` FOREIGN KEY (`payment_method_id`) REFERENCES `payment_method` (`id`),
  CONSTRAINT `fk_po_ppn` FOREIGN KEY (`ppn_type_id`) REFERENCES `ppn_type` (`id`),
  CONSTRAINT `fk_po_shipment_period` FOREIGN KEY (`shipment_period_id`) REFERENCES `shipment_period` (`id`),
  CONSTRAINT `fk_po_status` FOREIGN KEY (`status_id`) REFERENCES `purchase_status` (`id`),
  CONSTRAINT `fk_po_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `supplier` (`id`),
  CONSTRAINT `fk_po_term` FOREIGN KEY (`term_id`) REFERENCES `payment_term` (`id`),
  CONSTRAINT `fk_po_type` FOREIGN KEY (`type_id`) REFERENCES `purchase_type` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `purchase_order_item` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'surrogate PK -- Venken had none, see audit §6.2',
  `purchase_order_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `product_name` varchar(500) COLLATE utf8mb4_general_ci NOT NULL,
  `product_id` char(36) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `quantity` decimal(15,3) NOT NULL,
  `packaging_size` decimal(15,3) NOT NULL,
  `unit_price` decimal(18,3) NOT NULL,
  `vat` decimal(18,2) DEFAULT NULL,
  `total` decimal(18,2) DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_po` (`purchase_order_id`),
  KEY `idx_purchase_order_item_product_id` (`product_id`),
  CONSTRAINT `fk_poi_po` FOREIGN KEY (`purchase_order_id`) REFERENCES `purchase_order` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `purchase_receive` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `purchase_order_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `supplier_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `receiving_date` date NOT NULL,
  `ship_date` date NOT NULL,
  `ship_via_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `location_id` char(36) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `qc_hold` tinyint(1) NOT NULL DEFAULT '0',
  `status_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `approved_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_company` (`company_id`),
  KEY `idx_po` (`purchase_order_id`),
  KEY `idx_supplier` (`supplier_id`),
  KEY `fk_pr_shipvia` (`ship_via_id`),
  KEY `fk_pr_status` (`status_id`),
  KEY `idx_company_status` (`company_id`,`status_id`),
  CONSTRAINT `fk_pr_po` FOREIGN KEY (`purchase_order_id`) REFERENCES `purchase_order` (`id`),
  CONSTRAINT `fk_pr_shipvia` FOREIGN KEY (`ship_via_id`) REFERENCES `ship_via` (`id`),
  CONSTRAINT `fk_pr_status` FOREIGN KEY (`status_id`) REFERENCES `purchase_status` (`id`),
  CONSTRAINT `fk_pr_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `supplier` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `purchase_receive_item` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `purchase_receive_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `product_name` varchar(500) COLLATE utf8mb4_general_ci NOT NULL,
  `product_id` char(36) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `quantity` decimal(15,3) NOT NULL,
  `packaging_size` decimal(15,3) NOT NULL,
  `unit_price` decimal(18,3) NOT NULL,
  `vat` decimal(18,2) DEFAULT NULL,
  `total` decimal(18,2) DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_receive` (`purchase_receive_id`),
  KEY `idx_purchase_receive_item_product_id` (`product_id`),
  CONSTRAINT `fk_pri_receive` FOREIGN KEY (`purchase_receive_id`) REFERENCES `purchase_receive` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `purchase_receive_item_lot` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `purchase_receive_item_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `lot_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `quantity` decimal(15,3) NOT NULL,
  `qc_hold` tinyint(1) NOT NULL DEFAULT '0',
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_pril_item` (`purchase_receive_item_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `purchase_return` (
  `id` varchar(36) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(36) COLLATE utf8mb4_general_ci NOT NULL,
  `return_display_number` varchar(64) COLLATE utf8mb4_general_ci NOT NULL,
  `purchase_invoice_id` varchar(36) COLLATE utf8mb4_general_ci NOT NULL,
  `supplier_id` varchar(36) COLLATE utf8mb4_general_ci NOT NULL,
  `return_date` date NOT NULL,
  `refund_method` enum('credit_note','cash_refund') COLLATE utf8mb4_general_ci NOT NULL,
  `bank_account_id` varchar(36) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `location_id` varchar(36) COLLATE utf8mb4_general_ci NOT NULL,
  `notes` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `total_amount` decimal(18,2) NOT NULL DEFAULT '0.00',
  `ppn_amount` decimal(18,2) NOT NULL DEFAULT '0.00',
  `status_id` varchar(36) COLLATE utf8mb4_general_ci NOT NULL,
  `approved_by` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `created_by` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_by` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pr_number` (`company_id`,`return_display_number`),
  KEY `idx_pr_invoice` (`purchase_invoice_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `purchase_return_item` (
  `id` varchar(36) COLLATE utf8mb4_general_ci NOT NULL,
  `purchase_return_id` varchar(36) COLLATE utf8mb4_general_ci NOT NULL,
  `invoice_item_id` varchar(36) COLLATE utf8mb4_general_ci NOT NULL,
  `product_id` varchar(36) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `product_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `quantity` decimal(18,3) NOT NULL,
  `unit_price` decimal(18,4) NOT NULL,
  `amount` decimal(18,2) NOT NULL,
  `ppn_amount` decimal(18,2) NOT NULL DEFAULT '0.00',
  `created_by` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_pri_return` (`purchase_return_id`),
  KEY `idx_pri_invoice_item` (`invoice_item_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `purchase_status` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `status_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `status_code` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_purchase_status_status_code` (`status_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `purchase_type` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `type_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `vat_applicable` tinyint(1) NOT NULL DEFAULT '1' COMMENT 'moved from FE hardcoded isLocal logic, see MIGRATION_DOCS §13.2',
  `number_format` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'template for po_display_number, tokens: {company_code} {yy} {yyyy} {month} {seq}',
  `sequence_digits` tinyint unsigned NOT NULL DEFAULT '4',
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `region` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'UUID v4',
  `region_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `reorder_point` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `product_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `location_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `min_stock` decimal(15,3) NOT NULL DEFAULT '0.000',
  `alerted_at` datetime DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_reorder_point_company` (`company_id`),
  KEY `idx_reorder_point_product` (`product_id`),
  KEY `idx_reorder_point_location` (`location_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `salary_category` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `category_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `category_type` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'allowance | deduction',
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `salary_transaction` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `app_user_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'was employee_id -- FK to movira_core.app_user, enforced at app layer since employee table dropped',
  `salary_category_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `salary_amount` decimal(18,2) NOT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_company` (`company_id`),
  KEY `idx_app_user` (`app_user_id`),
  KEY `idx_category` (`salary_category_id`),
  CONSTRAINT `fk_st_category` FOREIGN KEY (`salary_category_id`) REFERENCES `salary_category` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `sales_company_setting` (
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `sales_invoice_tax_method` varchar(32) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'item_tax',
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `landed_cost_method` varchar(16) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'manual',
  PRIMARY KEY (`company_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `sales_delivery` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `do_display_number` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `customer_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `sales_order_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `location_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `delivery_date` date NOT NULL,
  `bill_to_address` varchar(500) COLLATE utf8mb4_general_ci NOT NULL,
  `ship_to_address` varchar(500) COLLATE utf8mb4_general_ci NOT NULL,
  `container_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `bl_number` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'Bill of Lading number',
  `vessel_name` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `etd_date` date DEFAULT NULL COMMENT 'Estimated Time of Departure',
  `eta_date` date DEFAULT NULL COMMENT 'Estimated Time of Arrival',
  `status_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `approved_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_do_display_number` (`company_id`,`do_display_number`),
  KEY `idx_company` (`company_id`),
  KEY `idx_so` (`sales_order_id`),
  KEY `idx_customer` (`customer_id`),
  KEY `fk_sd_status` (`status_id`),
  KEY `idx_company_status` (`company_id`,`status_id`),
  CONSTRAINT `fk_sd_customer` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`id`),
  CONSTRAINT `fk_sd_so` FOREIGN KEY (`sales_order_id`) REFERENCES `sales_order` (`id`),
  CONSTRAINT `fk_sd_status` FOREIGN KEY (`status_id`) REFERENCES `sales_status` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `sales_delivery_item` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `sales_delivery_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'fixed: Venken FK incorrectly pointed to salesOrder, see audit §6.8',
  `product_name` varchar(500) COLLATE utf8mb4_general_ci NOT NULL,
  `product_id` char(36) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `quantity` decimal(15,3) NOT NULL,
  `notes` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'was Keterangan',
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  `unit_cost_fifo` decimal(18,4) DEFAULT NULL,
  `unit_cost_average` decimal(18,4) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_delivery` (`sales_delivery_id`),
  KEY `idx_sales_delivery_item_product_id` (`product_id`),
  CONSTRAINT `fk_sdi_delivery` FOREIGN KEY (`sales_delivery_id`) REFERENCES `sales_delivery` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `sales_invoice` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `invoice_display_number` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `customer_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `sales_order_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `sales_delivery_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'fixed: Venken stored invoice_id in DONumber column, see audit §6.8',
  `invoice_date` date NOT NULL,
  `due_date` date DEFAULT NULL,
  `tax_invoice_number` varchar(30) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'e-Faktur Pajak series number (010.xxx-xx.xxxxxxxx)',
  `ship_to_address` varchar(500) COLLATE utf8mb4_general_ci NOT NULL,
  `bill_to_address` varchar(500) COLLATE utf8mb4_general_ci NOT NULL,
  `status_id` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `approved_by` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'app_user_id, enforced at app layer',
  `approved_at` datetime DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  `voided_at` datetime DEFAULT NULL,
  `voided_by` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `void_reason` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `currency_id` varchar(36) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `kurs` decimal(18,6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_invoice_display_number` (`company_id`,`invoice_display_number`),
  KEY `idx_company` (`company_id`),
  KEY `idx_customer` (`customer_id`),
  KEY `idx_so` (`sales_order_id`),
  KEY `fk_si_delivery` (`sales_delivery_id`),
  KEY `idx_company_status` (`company_id`,`status_id`),
  KEY `fk_si_status` (`status_id`),
  CONSTRAINT `fk_si_customer` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`id`),
  CONSTRAINT `fk_si_delivery` FOREIGN KEY (`sales_delivery_id`) REFERENCES `sales_delivery` (`id`),
  CONSTRAINT `fk_si_so` FOREIGN KEY (`sales_order_id`) REFERENCES `sales_order` (`id`),
  CONSTRAINT `fk_si_status` FOREIGN KEY (`status_id`) REFERENCES `sales_status` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `sales_invoice_item` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `sales_invoice_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `product_name` varchar(500) COLLATE utf8mb4_general_ci NOT NULL,
  `product_id` char(36) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `quantity` decimal(15,3) NOT NULL,
  `unit_price` decimal(18,3) NOT NULL,
  `tax` decimal(18,2) NOT NULL DEFAULT '0.00',
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_invoice` (`sales_invoice_id`),
  KEY `idx_sales_invoice_item_product_id` (`product_id`),
  CONSTRAINT `fk_sii_invoice` FOREIGN KEY (`sales_invoice_id`) REFERENCES `sales_invoice` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `sales_order` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `so_display_number` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `so_date` date NOT NULL,
  `ppn_type_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `customer_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `send_to_address` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'fixed: was mistyped as DATE in Venken (SOSendTo), see audit §6.8',
  `send_date` date NOT NULL,
  `status_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `approved_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'app_user_id, enforced at app layer',
  `approved_at` datetime DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_so_display_number` (`company_id`,`so_display_number`),
  KEY `idx_company_status` (`company_id`,`status_id`),
  KEY `idx_company_date` (`company_id`,`so_date`),
  KEY `idx_customer` (`customer_id`),
  KEY `fk_so_ppn` (`ppn_type_id`),
  KEY `fk_so_status` (`status_id`),
  CONSTRAINT `fk_so_customer` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`id`),
  CONSTRAINT `fk_so_ppn` FOREIGN KEY (`ppn_type_id`) REFERENCES `ppn_type` (`id`),
  CONSTRAINT `fk_so_status` FOREIGN KEY (`status_id`) REFERENCES `sales_status` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `sales_order_item` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `sales_order_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `purchase_order_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'source PO for costing/HPP',
  `product_name` varchar(500) COLLATE utf8mb4_general_ci NOT NULL,
  `product_id` char(36) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `quantity` decimal(15,3) NOT NULL,
  `uom_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `currency_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `unit_price` decimal(18,3) NOT NULL,
  `kurs` decimal(18,4) NOT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_so` (`sales_order_id`),
  KEY `idx_uom` (`uom_id`),
  KEY `idx_currency` (`currency_id`),
  KEY `idx_sales_order_item_product_id` (`product_id`),
  CONSTRAINT `fk_soi_currency` FOREIGN KEY (`currency_id`) REFERENCES `currency` (`id`),
  CONSTRAINT `fk_soi_so` FOREIGN KEY (`sales_order_id`) REFERENCES `sales_order` (`id`),
  CONSTRAINT `fk_soi_uom` FOREIGN KEY (`uom_id`) REFERENCES `unit_of_measure` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `sales_profit` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `sales_order_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `customer_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `status_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `approved_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_company` (`company_id`),
  KEY `idx_so` (`sales_order_id`),
  KEY `idx_customer` (`customer_id`),
  KEY `fk_sp_status` (`status_id`),
  KEY `idx_company_status` (`company_id`,`status_id`),
  CONSTRAINT `fk_sp_customer` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`id`),
  CONSTRAINT `fk_sp_so` FOREIGN KEY (`sales_order_id`) REFERENCES `sales_order` (`id`),
  CONSTRAINT `fk_sp_status` FOREIGN KEY (`status_id`) REFERENCES `sales_status` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `sales_profit_item` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `sales_profit_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `purchase_order_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'source PO',
  `product_name` varchar(1000) COLLATE utf8mb4_general_ci NOT NULL,
  `product_id` char(36) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `quantity` decimal(15,3) NOT NULL,
  `price` decimal(18,3) NOT NULL,
  `landed_cost` decimal(18,2) NOT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_profit` (`sales_profit_id`),
  KEY `idx_sales_profit_item_product_id` (`product_id`),
  CONSTRAINT `fk_spi_profit` FOREIGN KEY (`sales_profit_id`) REFERENCES `sales_profit` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `sales_return` (
  `id` varchar(36) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(36) COLLATE utf8mb4_general_ci NOT NULL,
  `return_display_number` varchar(64) COLLATE utf8mb4_general_ci NOT NULL,
  `sales_invoice_id` varchar(36) COLLATE utf8mb4_general_ci NOT NULL,
  `customer_id` varchar(36) COLLATE utf8mb4_general_ci NOT NULL,
  `return_date` date NOT NULL,
  `refund_method` enum('credit_note','cash_refund') COLLATE utf8mb4_general_ci NOT NULL,
  `bank_account_id` varchar(36) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `location_id` varchar(36) COLLATE utf8mb4_general_ci NOT NULL,
  `notes` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `total_amount` decimal(18,2) NOT NULL DEFAULT '0.00',
  `ppn_amount` decimal(18,2) NOT NULL DEFAULT '0.00',
  `status_id` varchar(36) COLLATE utf8mb4_general_ci NOT NULL,
  `approved_by` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `created_by` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_by` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sr_number` (`company_id`,`return_display_number`),
  KEY `idx_sr_invoice` (`sales_invoice_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `sales_return_item` (
  `id` varchar(36) COLLATE utf8mb4_general_ci NOT NULL,
  `sales_return_id` varchar(36) COLLATE utf8mb4_general_ci NOT NULL,
  `invoice_item_id` varchar(36) COLLATE utf8mb4_general_ci NOT NULL,
  `product_id` varchar(36) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `product_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `quantity` decimal(18,3) NOT NULL,
  `unit_price` decimal(18,4) NOT NULL,
  `amount` decimal(18,2) NOT NULL,
  `ppn_amount` decimal(18,2) NOT NULL DEFAULT '0.00',
  `created_by` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sri_return` (`sales_return_id`),
  KEY `idx_sri_invoice_item` (`invoice_item_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `sales_sppb` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `sppb_display_number` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `sales_order_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `sppb_date` date NOT NULL,
  `customer_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `status_id` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
  `approved_by` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'app_user_id, enforced at app layer',
  `approved_at` datetime DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sppb_display_number` (`company_id`,`sppb_display_number`),
  KEY `idx_company` (`company_id`),
  KEY `idx_so` (`sales_order_id`),
  KEY `idx_customer` (`customer_id`),
  KEY `idx_company_status` (`company_id`,`status_id`),
  KEY `fk_sppb_status` (`status_id`),
  CONSTRAINT `fk_sppb_customer` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`id`),
  CONSTRAINT `fk_sppb_so` FOREIGN KEY (`sales_order_id`) REFERENCES `sales_order` (`id`),
  CONSTRAINT `fk_sppb_status` FOREIGN KEY (`status_id`) REFERENCES `sales_status` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `sales_sppb_item` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `sales_sppb_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `send_to_address` varchar(500) COLLATE utf8mb4_general_ci NOT NULL,
  `send_date` date NOT NULL,
  `product_name` varchar(500) COLLATE utf8mb4_general_ci NOT NULL,
  `product_id` char(36) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `quantity` decimal(15,3) NOT NULL,
  `uom_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `description` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sppb` (`sales_sppb_id`),
  KEY `idx_uom` (`uom_id`),
  KEY `idx_sales_sppb_item_product_id` (`product_id`),
  CONSTRAINT `fk_sppbi_sppb` FOREIGN KEY (`sales_sppb_id`) REFERENCES `sales_sppb` (`id`),
  CONSTRAINT `fk_sppbi_uom` FOREIGN KEY (`uom_id`) REFERENCES `unit_of_measure` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `sales_status` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `status_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `status_code` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sales_status_status_code` (`status_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `sales_target` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `target_year` year NOT NULL,
  `target_value` decimal(18,2) NOT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_company_year` (`company_id`,`target_year`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `schema_migrations` (
  `version` varchar(191) COLLATE utf8mb4_general_ci NOT NULL,
  `checksum` char(64) COLLATE utf8mb4_general_ci NOT NULL,
  `applied_at` datetime NOT NULL,
  `applied_by` varchar(191) COLLATE utf8mb4_general_ci DEFAULT NULL,
  PRIMARY KEY (`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `ship_via` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `ship_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `shipment_period` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `period_name` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'e.g. "Early January"',
  `sort_order` tinyint unsigned NOT NULL COMMENT '1-36, chronological (Jan Early=1 .. Dec End=36)',
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_shipment_period_name` (`period_name`),
  KEY `idx_sort_order` (`sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `subscription_payment` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `service_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `subscription_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `order_id` varchar(100) COLLATE utf8mb4_general_ci NOT NULL,
  `gateway_payment_id` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `payment_link_url` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `amount` bigint NOT NULL,
  `fee` bigint DEFAULT NULL,
  `net_amount` bigint DEFAULT NULL,
  `billing_cycle` enum('monthly','yearly') COLLATE utf8mb4_general_ci NOT NULL,
  `status` enum('pending','completed','failed','expired') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'pending',
  `pending_company_key` varchar(50) COLLATE utf8mb4_general_ci GENERATED ALWAYS AS (if((`status` = _utf8mb4'pending'),`company_id`,NULL)) STORED,
  `expires_at` datetime DEFAULT NULL,
  `paid_at` datetime DEFAULT NULL,
  `activated_at` datetime DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_subscription_payment_order` (`order_id`),
  UNIQUE KEY `uq_subscription_payment_pending` (`pending_company_key`),
  KEY `idx_company_created` (`company_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `supplier` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'tenant owner (was supplier.company)',
  `supplier_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `supplier_origin_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `supplier_address` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `supplier_phone` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `supplier_pic_name` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `supplier_pic_contact` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `supplier_currency_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `supplier_term_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `supplier_bank_information` text COLLATE utf8mb4_general_ci,
  `npwp` varchar(25) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'Indonesian tax ID, required for Faktur Pajak',
  `tax_invoice_name` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'legal name on file with DJP, may differ from supplier_name',
  `tax_invoice_address` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'address on file with DJP, may differ from supplier_address',
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_company` (`company_id`),
  KEY `idx_origin` (`supplier_origin_id`),
  KEY `idx_currency` (`supplier_currency_id`),
  KEY `idx_term` (`supplier_term_id`),
  CONSTRAINT `fk_supplier_currency` FOREIGN KEY (`supplier_currency_id`) REFERENCES `currency` (`id`),
  CONSTRAINT `fk_supplier_origin` FOREIGN KEY (`supplier_origin_id`) REFERENCES `origin` (`id`),
  CONSTRAINT `fk_supplier_term` FOREIGN KEY (`supplier_term_id`) REFERENCES `payment_term` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `unit_of_measure` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `uom_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `conversion_factor` decimal(18,6) DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `user_setting` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `user_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `setting_key` varchar(100) COLLATE utf8mb4_general_ci NOT NULL,
  `setting_value` text COLLATE utf8mb4_general_ci NOT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_setting_key` (`user_id`,`setting_key`),
  KEY `idx_company` (`company_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `warehouse_company_setting` (
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `qc_hold_enabled` tinyint(1) NOT NULL DEFAULT '1',
  `fifo_enabled` tinyint(1) NOT NULL DEFAULT '1',
  `auto_stock_in_enabled` tinyint(1) NOT NULL DEFAULT '1',
  `shortfall_policy` varchar(32) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'block',
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`company_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `warehouse_location` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'new -- Venken assumed a single warehouse, no branch concept existed',
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `location_name` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `address` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_company` (`company_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `warehouse_lot` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'was warehouse.lot, renamed table -- see audit §4 row 59',
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `location_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'new -- defaults NULL for migrated data; assign to a single default location post-migration',
  `product_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `lot_number` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `qc_status` enum('pending','passed','hold') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'passed',
  `source_module` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `source_document_id` char(36) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `lot_date` date NOT NULL,
  `beginning_balance` decimal(15,3) NOT NULL,
  `end_balance` decimal(15,3) NOT NULL,
  `unit_cost` decimal(18,4) DEFAULT NULL,
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_company` (`company_id`),
  KEY `idx_location` (`location_id`),
  KEY `idx_product` (`product_id`),
  KEY `idx_warehouse_lot_source` (`source_module`,`source_document_id`),
  KEY `idx_warehouse_lot_qc_status` (`company_id`,`product_id`,`qc_status`),
  KEY `idx_warehouse_lot_number` (`lot_number`),
  CONSTRAINT `fk_wl_location` FOREIGN KEY (`location_id`) REFERENCES `warehouse_location` (`id`),
  CONSTRAINT `fk_wl_product` FOREIGN KEY (`product_id`) REFERENCES `product` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `warehouse_transaction` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'header -- one transaction can now cover multiple lots via warehouse_transaction_item',
  `company_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `transaction_date` date NOT NULL,
  `transaction_type` enum('stock_in','stock_out','adjustment','transfer') COLLATE utf8mb4_general_ci NOT NULL,
  `customer_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'set when stock_out is tied to a sales delivery',
  `notes` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'was keterangan',
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  `source_module` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `source_document_id` char(36) COLLATE utf8mb4_general_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_warehouse_transaction_source` (`company_id`,`source_module`,`source_document_id`),
  KEY `idx_company_date` (`company_id`,`transaction_date`),
  KEY `idx_customer` (`customer_id`),
  CONSTRAINT `fk_wt_customer` FOREIGN KEY (`customer_id`) REFERENCES `customer` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `warehouse_transaction_item` (
  `id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL COMMENT 'new -- one row per lot moved within a transaction',
  `warehouse_transaction_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `warehouse_lot_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `product_id` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `quantity` decimal(15,3) NOT NULL,
  `uom_id` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `conversion_factor` decimal(12,2) DEFAULT NULL,
  `expired_at` date DEFAULT NULL,
  `notes` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL COMMENT 'per-lot note, e.g. partial pick reason',
  `created_by` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_by` varchar(50) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_transaction` (`warehouse_transaction_id`),
  KEY `idx_lot` (`warehouse_lot_id`),
  KEY `idx_product` (`product_id`),
  KEY `fk_wti_uom` (`uom_id`),
  CONSTRAINT `fk_wti_lot` FOREIGN KEY (`warehouse_lot_id`) REFERENCES `warehouse_lot` (`id`),
  CONSTRAINT `fk_wti_product` FOREIGN KEY (`product_id`) REFERENCES `product` (`id`),
  CONSTRAINT `fk_wti_transaction` FOREIGN KEY (`warehouse_transaction_id`) REFERENCES `warehouse_transaction` (`id`),
  CONSTRAINT `fk_wti_uom` FOREIGN KEY (`uom_id`) REFERENCES `unit_of_measure` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
--
-- WARNING: can't read the INFORMATION_SCHEMA.libraries table. It's most probably an old server 8.0.46-0ubuntu0.24.04.6.
--
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;


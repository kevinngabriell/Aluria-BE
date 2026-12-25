-- Minimal schema for the DB-backed security tests (BE-CORE-24).
-- Only the columns that the helpers under test read or write are defined here. This is NOT the
-- production schema, so the tests do not depend on it. The two payment tables are copied from the
-- prod sync file (v2/migrations/v2.0.0/2026-10-23_v2.0.0_prod_sync.sql) because the webhook rules
-- depend on their constraints (one pending payment per company, unique order_id).
-- Loaded by tests/security/DbTestCase.php. Drops and recreates the *_test schemas only.

DROP DATABASE IF EXISTS movira_core_test;
DROP DATABASE IF EXISTS aluria_test;
CREATE DATABASE movira_core_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE aluria_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE movira_core_test.app_company (
    company_id  VARCHAR(64) NOT NULL PRIMARY KEY,
    app_id      VARCHAR(64) NOT NULL DEFAULT 'test-app',
    customer_id VARCHAR(64) NULL,
    status      VARCHAR(32) NOT NULL,
    expired_at  DATETIME    NULL
);

CREATE TABLE movira_core_test.app_session (
    session_id    VARCHAR(64)  NOT NULL PRIMARY KEY,
    user_id       VARCHAR(64)  NOT NULL,
    app_id        VARCHAR(64)  NOT NULL,
    token_version INT          NOT NULL DEFAULT 0,
    ip_address    VARCHAR(45)  NULL,
    user_agent    VARCHAR(500) NULL,
    created_at    DATETIME     NOT NULL,
    last_seen_at  DATETIME     NOT NULL,
    expires_at    DATETIME     NOT NULL,
    revoked_at    DATETIME     NULL,
    INDEX idx_app_session_user (user_id, app_id, revoked_at)
);

CREATE TABLE movira_core_test.app_subscription (
    subscription_id          VARCHAR(64) NOT NULL PRIMARY KEY,
    customer_id              VARCHAR(64) NULL,
    app_company_id           VARCHAR(64) NOT NULL,
    app_id                   VARCHAR(64) NOT NULL,
    service_id               VARCHAR(64) NOT NULL,
    start_date               DATE        NULL,
    next_billing_date        DATE        NULL,
    billing_cycle            VARCHAR(16) NOT NULL,
    subscription_status      VARCHAR(32) NOT NULL,
    payment_status           VARCHAR(32) NULL,
    current_period_start     DATE        NULL,
    current_period_end       DATE        NULL,
    pricing_model_snapshot   VARCHAR(32) NULL,
    price_snapshot           BIGINT      NULL,
    created_at               DATETIME    NULL
);

CREATE TABLE movira_core_test.app_user (
    user_id        VARCHAR(64) NOT NULL,
    app_id         VARCHAR(64) NOT NULL,
    account_status VARCHAR(32) NOT NULL,
    app_role_id    VARCHAR(64) NULL,
    company_id     VARCHAR(64) NOT NULL,
    position_id    VARCHAR(64) NULL,
    token_version  INT NOT NULL DEFAULT 0,
    email          VARCHAR(255) NULL,
    phone_number   VARCHAR(32) NULL,
    PRIMARY KEY (user_id, app_id)
);

-- Auth/activity log. Written by writeAuthLog() and read by the sign-in rules in helpers/login_notice.php.
CREATE TABLE movira_core_test.log (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    action         VARCHAR(64)  NOT NULL,
    module         VARCHAR(64)  NOT NULL,
    description    VARCHAR(255) NULL,
    actor_type     VARCHAR(32)  NULL,
    actor_username VARCHAR(255) NULL,
    resource_id    VARCHAR(64)  NULL,
    ip_address     VARCHAR(45)  NULL,
    user_agent     VARCHAR(500) NULL,
    occurred_at    DATETIME     NOT NULL,
    app_id         VARCHAR(64)  NOT NULL,
    INDEX idx_log_actor (actor_username, action, occurred_at),
    INDEX idx_log_resource (resource_id, action, app_id)
);

CREATE TABLE movira_core_test.app_permission (
    permission_id  VARCHAR(64) NOT NULL PRIMARY KEY,
    permission_key VARCHAR(128) NOT NULL UNIQUE
);

CREATE TABLE movira_core_test.app_role_permission (
    app_role_id   VARCHAR(64) NOT NULL,
    permission_id VARCHAR(64) NOT NULL,
    PRIMARY KEY (app_role_id, permission_id)
);

CREATE TABLE movira_core_test.otp_codes (
    otp_id        VARCHAR(64)  NOT NULL PRIMARY KEY,
    identifier    VARCHAR(128) NOT NULL,
    channel_target VARCHAR(100) NULL,          -- normalized phone or email bound at issue (2026-12-25 migration)
    otp_hash      VARCHAR(128) NOT NULL,
    purpose       VARCHAR(64)  NOT NULL,
    expire_at     DATETIME     NOT NULL,
    attempt_count INT          NOT NULL DEFAULT 0,
    ip_address    VARCHAR(64)  NULL,
    created_at    DATETIME     NOT NULL,
    used_at       DATETIME     NULL,
    INDEX idx_otp_lookup (identifier, purpose, used_at)
);

CREATE TABLE aluria_test.subscription_payment (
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

CREATE TABLE aluria_test.payment_webhook_event (
  `id` varchar(100) COLLATE utf8mb4_general_ci NOT NULL,
  `event_type` varchar(50) COLLATE utf8mb4_general_ci NOT NULL,
  `order_id` varchar(100) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `received_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_order` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE aluria_test.audit_log (
    id            VARCHAR(64)  NOT NULL PRIMARY KEY,
    company_id    VARCHAR(64)  NOT NULL,
    module        VARCHAR(64)  NOT NULL,
    reference_id  VARCHAR(64)  NOT NULL,
    action        VARCHAR(64)  NOT NULL,
    action_by     VARCHAR(64)  NOT NULL,
    action_at     DATETIME     NOT NULL,
    notes         TEXT         NULL
);

CREATE TABLE aluria_test.finance_transaction (
    id                      VARCHAR(64) NOT NULL PRIMARY KEY,
    company_id              VARCHAR(64) NOT NULL,
    transaction_status      VARCHAR(32) NOT NULL,
    approved_by_owner_id    VARCHAR(64) NULL,
    approved_by_owner_at    DATETIME    NULL,
    approved_by_treasury_id VARCHAR(64) NULL,
    approved_by_treasury_at DATETIME    NULL,
    created_by              VARCHAR(64) NULL,
    updated_by              VARCHAR(64) NULL,
    updated_at              DATETIME    NULL,
    deleted_at              DATETIME    NULL
);

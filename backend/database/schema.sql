-- =====================================================================
--  AVAAITOR — Aviator Game Backend  (MySQL 5.7+ / MariaDB 10.3+)
--  Schema: users, wallets, rounds, bets, transactions, chat, challenges
--  Engine: InnoDB, utf8mb4
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- 1. USERS
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `users` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username`        VARCHAR(64)     NOT NULL,
  `email`           VARCHAR(190)             DEFAULT NULL,
  `phone`           VARCHAR(32)              DEFAULT NULL,
  `password_hash`   VARCHAR(255)    NOT NULL,
  `display_name`    VARCHAR(64)              DEFAULT NULL,
  `avatar`          VARCHAR(255)             DEFAULT NULL,
  `currency`        CHAR(3)         NOT NULL DEFAULT 'BDT',
  `role`            ENUM('player','operator','admin') NOT NULL DEFAULT 'player',
  `status`          ENUM('active','suspended','banned','closed') NOT NULL DEFAULT 'active',
  `operator_code`   VARCHAR(32)     NOT NULL DEFAULT 'AVAAITOR',
  `external_id`     VARCHAR(64)              DEFAULT NULL,
  `lang`            VARCHAR(8)      NOT NULL DEFAULT 'en',
  `jurisdiction`    VARCHAR(32)              DEFAULT NULL,
  `email_verified_at`   DATETIME             DEFAULT NULL,
  `last_login_at`   DATETIME                 DEFAULT NULL,
  `last_login_ip`   VARCHAR(45)              DEFAULT NULL,
  `failed_attempts` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `locked_until`    DATETIME                 DEFAULT NULL,
  `created_at`      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_username` (`username`),
  UNIQUE KEY `uq_users_email` (`email`),
  KEY `idx_users_operator` (`operator_code`),
  KEY `idx_users_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 2. WALLETS  (one per user per currency)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `wallets` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`       BIGINT UNSIGNED NOT NULL,
  `currency`      CHAR(3)         NOT NULL DEFAULT 'BDT',
  `balance`       DECIMAL(18,2)   NOT NULL DEFAULT 0.00,
  `bonus_balance` DECIMAL(18,2)   NOT NULL DEFAULT 0.00,
  `locked`        DECIMAL(18,2)   NOT NULL DEFAULT 0.00,
  `total_bet`     DECIMAL(18,2)   NOT NULL DEFAULT 0.00,
  `total_win`     DECIMAL(18,2)   NOT NULL DEFAULT 0.00,
  `version`       BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_wallet_user_cur` (`user_id`,`currency`),
  KEY `idx_wallet_user` (`user_id`),
  CONSTRAINT `fk_wallet_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 3. ROUNDS  (crash rounds — engine driven)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `rounds` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `round_no`       BIGINT UNSIGNED NOT NULL,
  `server_seed`    CHAR(64)        NOT NULL,
  `server_seed_hash` CHAR(64)      NOT NULL,
  `client_seed`    VARCHAR(64)     NOT NULL DEFAULT 'default',
  `nonce`          BIGINT UNSIGNED NOT NULL DEFAULT 1,
  `crash_point`    DECIMAL(12,2)   NOT NULL DEFAULT 1.00,
  `state`          ENUM('waiting','betting','running','crashed','settled','cancelled')
                                   NOT NULL DEFAULT 'waiting',
  `betting_ends_at`  DATETIME(3)            DEFAULT NULL,
  `started_at`     DATETIME(3)              DEFAULT NULL,
  `crashed_at`     DATETIME(3)              DEFAULT NULL,
  `settled_at`     DATETIME(3)              DEFAULT NULL,
  `total_bet`      DECIMAL(18,2)   NOT NULL DEFAULT 0.00,
  `total_payout`   DECIMAL(18,2)   NOT NULL DEFAULT 0.00,
  `player_count`   INT UNSIGNED    NOT NULL DEFAULT 0,
  `cashout_count`  INT UNSIGNED    NOT NULL DEFAULT 0,
  `house_profit`   DECIMAL(18,2)   NOT NULL DEFAULT 0.00,
  `created_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_round_no` (`round_no`),
  KEY `idx_round_state` (`state`),
  KEY `idx_round_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 4. BETS
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `bets` (
  `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `round_id`       BIGINT UNSIGNED NOT NULL,
  `user_id`        BIGINT UNSIGNED NOT NULL,
  `bet_ref`        CHAR(36)        NOT NULL,
  `amount`         DECIMAL(18,2)   NOT NULL,
  `currency`       CHAR(3)         NOT NULL DEFAULT 'BDT',
  `auto_cashout`   DECIMAL(12,2)            DEFAULT NULL,
  `cashout_multiplier` DECIMAL(12,2)        DEFAULT NULL,
  `payout`         DECIMAL(18,2)   NOT NULL DEFAULT 0.00,
  `status`         ENUM('placed','won','lost','cancelled','refunded')
                                   NOT NULL DEFAULT 'placed',
  `is_free_bet`    TINYINT(1)      NOT NULL DEFAULT 0,
  `cashout_at`     DATETIME(3)              DEFAULT NULL,
  `created_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bet_ref` (`bet_ref`),
  UNIQUE KEY `uq_bet_round_user` (`round_id`,`user_id`),
  KEY `idx_bet_user` (`user_id`),
  KEY `idx_bet_status` (`status`),
  KEY `idx_bet_round` (`round_id`),
  CONSTRAINT `fk_bet_round` FOREIGN KEY (`round_id`) REFERENCES `rounds`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_bet_user`  FOREIGN KEY (`user_id`)  REFERENCES `users`(`id`)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 5. TRANSACTIONS  (double-entry ledger)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `transactions` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`       BIGINT UNSIGNED NOT NULL,
  `wallet_id`     BIGINT UNSIGNED NOT NULL,
  `type`          ENUM('deposit','withdraw','bet','win','refund','bonus','adjustment','cashout')
                                  NOT NULL,
  `amount`        DECIMAL(18,2)   NOT NULL,
  `balance_before` DECIMAL(18,2)  NOT NULL,
  `balance_after` DECIMAL(18,2)   NOT NULL,
  `currency`      CHAR(3)         NOT NULL DEFAULT 'BDT',
  `reference`     VARCHAR(64)              DEFAULT NULL,
  `round_id`      BIGINT UNSIGNED          DEFAULT NULL,
  `bet_id`        BIGINT UNSIGNED          DEFAULT NULL,
  `meta`          JSON                     DEFAULT NULL,
  `created_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_tx_user` (`user_id`),
  KEY `idx_tx_type` (`type`),
  KEY `idx_tx_ref` (`reference`),
  KEY `idx_tx_created` (`created_at`),
  CONSTRAINT `fk_tx_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 6. CHAT MESSAGES
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `chat_messages` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`    BIGINT UNSIGNED NOT NULL,
  `username`   VARCHAR(64)     NOT NULL,
  `message`    VARCHAR(500)    NOT NULL,
  `type`       ENUM('text','emoji','bet_share','rain','system') NOT NULL DEFAULT 'text',
  `meta`       JSON                     DEFAULT NULL,
  `likes`      INT UNSIGNED    NOT NULL DEFAULT 0,
  `is_pinned`  TINYINT(1)      NOT NULL DEFAULT 0,
  `is_deleted` TINYINT(1)      NOT NULL DEFAULT 0,
  `created_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_chat_created` (`created_at`),
  KEY `idx_chat_user` (`user_id`),
  CONSTRAINT `fk_chat_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 7. CHAT LIKES
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `chat_likes` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `message_id` BIGINT UNSIGNED NOT NULL,
  `user_id`    BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_like` (`message_id`,`user_id`),
  CONSTRAINT `fk_like_msg`  FOREIGN KEY (`message_id`) REFERENCES `chat_messages`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_like_user` FOREIGN KEY (`user_id`)    REFERENCES `users`(`id`)        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 8. SESSIONS / TOKENS
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sessions` (
  `id`          CHAR(64)        NOT NULL,
  `user_id`     BIGINT UNSIGNED NOT NULL,
  `token_hash`  CHAR(64)        NOT NULL,
  `ip`          VARCHAR(45)              DEFAULT NULL,
  `user_agent`  VARCHAR(255)             DEFAULT NULL,
  `expires_at`  DATETIME        NOT NULL,
  `revoked_at`  DATETIME                 DEFAULT NULL,
  `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sess_user` (`user_id`),
  KEY `idx_sess_token` (`token_hash`),
  CONSTRAINT `fk_sess_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 9. ENGINE STATE  (single-row heartbeat for cron engine)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `engine_state` (
  `id`             TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `current_round_id` BIGINT UNSIGNED        DEFAULT NULL,
  `phase`          ENUM('idle','betting','running','crashed') NOT NULL DEFAULT 'idle',
  `phase_started_at` DATETIME(3)            DEFAULT NULL,
  `multiplier`     DECIMAL(12,2)   NOT NULL DEFAULT 1.00,
  `last_tick_at`   DATETIME(3)              DEFAULT NULL,
  `last_cron_at`   DATETIME(3)              DEFAULT NULL,
  `cron_lock`      CHAR(64)                 DEFAULT NULL,
  `cron_lock_until` DATETIME(3)             DEFAULT NULL,
  `updated_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 10. LEADERBOARD (daily aggregated)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `leaderboard` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `period`      DATE            NOT NULL,
  `user_id`     BIGINT UNSIGNED NOT NULL,
  `username`    VARCHAR(64)     NOT NULL,
  `total_bet`   DECIMAL(18,2)   NOT NULL DEFAULT 0.00,
  `total_win`   DECIMAL(18,2)   NOT NULL DEFAULT 0.00,
  `best_multiplier` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `rounds`      INT UNSIGNED    NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_lb_period_user` (`period`,`user_id`),
  KEY `idx_lb_period_win` (`period`,`total_win`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 11. AUDIT LOG
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `audit_log` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`    BIGINT UNSIGNED          DEFAULT NULL,
  `action`     VARCHAR(64)     NOT NULL,
  `entity`     VARCHAR(64)              DEFAULT NULL,
  `entity_id`  VARCHAR(64)              DEFAULT NULL,
  `payload`    JSON                     DEFAULT NULL,
  `ip`         VARCHAR(45)              DEFAULT NULL,
  `created_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_audit_action` (`action`),
  KEY `idx_audit_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 12. SETTINGS (key/value runtime config)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `settings` (
  `key`        VARCHAR(64)  NOT NULL,
  `value`      TEXT                  DEFAULT NULL,
  `updated_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- StudentLancer migration 001 (2026-12-03)
-- Non-destructive: adds a table and constraints, keeps all data.
-- Safe to run more than once (MariaDB 10.4+ / MySQL 8 syntax via IF NOT EXISTS where available).

-- 1. Bookkeeping for the AI recommender (cache invalidation, model version)
CREATE TABLE IF NOT EXISTS ai_state (
    setting_key   VARCHAR(100) NOT NULL,
    setting_value VARCHAR(255) DEFAULT NULL,
    updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 2. One wallet per user (code always assumed this; the DB did not enforce it)
--    Fails loudly if duplicates exist - run database/repair_data.php first.
SET @has_idx := (SELECT COUNT(*) FROM information_schema.statistics
                 WHERE table_schema = DATABASE() AND table_name = 'wallets' AND index_name = 'uniq_wallet_user');
SET @sql := IF(@has_idx = 0, 'ALTER TABLE wallets ADD UNIQUE KEY uniq_wallet_user (user_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. Remove exact duplicate indexes (the identical twin index stays)
SET @has_idx := (SELECT COUNT(*) FROM information_schema.statistics
                 WHERE table_schema = DATABASE() AND table_name = 'skills' AND index_name = 'name_2');
SET @sql := IF(@has_idx > 0, 'ALTER TABLE skills DROP INDEX name_2', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_idx := (SELECT COUNT(*) FROM information_schema.statistics
                 WHERE table_schema = DATABASE() AND table_name = 'job_recommendations' AND index_name = 'unique_student_job');
SET @sql := IF(@has_idx > 0, 'ALTER TABLE job_recommendations DROP INDEX unique_student_job', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4. Defaults that strict-mode MySQL 8 needs (XAMPP's MariaDB silently tolerated these)
ALTER TABLE jobs MODIFY status ENUM('open','in_progress','on_hold','completed','cancelled') NOT NULL DEFAULT 'open';
ALTER TABLE users MODIFY google_id VARCHAR(255) NOT NULL DEFAULT '';

-- 5. Migration log
CREATE TABLE IF NOT EXISTS schema_migrations (
    version    VARCHAR(100) NOT NULL,
    applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO schema_migrations (version) VALUES ('001_hardening_and_ai_state');

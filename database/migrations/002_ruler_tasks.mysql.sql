-- Incremental Migration 002: Add ruler_task table & tick accrual timestamp on user_profile
-- Safe to run on an existing MySQL 8+ Everrond database.

ALTER TABLE user_profile
    ADD COLUMN uspr_last_tick_accrual_at BIGINT NOT NULL DEFAULT 0 AFTER uspr_tick_minutes;

CREATE TABLE IF NOT EXISTS ruler_task (
    rtask_id BIGINT NOT NULL AUTO_INCREMENT,
    rtask_user_id BIGINT NOT NULL,
    rtask_task_type VARCHAR(32) NOT NULL,
    rtask_target_tile_id BIGINT NULL,
    rtask_payload_json TEXT NOT NULL,
    rtask_started_at BIGINT NOT NULL,
    rtask_travel_until BIGINT NOT NULL,
    rtask_finish_at BIGINT NOT NULL,
    rtask_status VARCHAR(24) NOT NULL DEFAULT 'active',
    PRIMARY KEY (rtask_id),
    KEY idx_rtask_user_status (rtask_user_id, rtask_status),
    KEY idx_rtask_finish (rtask_finish_at),
    CONSTRAINT fk_rtask_user FOREIGN KEY (rtask_user_id) REFERENCES user_account (usac_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

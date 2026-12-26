-- Kingdoms of Everrond - MySQL 8+ Portable Schema
-- Rules: UTF-8 (utf8mb4), NO UNSIGNED types, NO ENUM types, PostgreSQL-portable SQL,
--        all lowercase English snake_case with abbreviated table-name column prefixes,
--        images/BLOBs stored directly inside media_asset.

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS media_asset (
    meas_id BIGINT NOT NULL AUTO_INCREMENT,
    meas_owner_user_id BIGINT NULL,
    meas_category VARCHAR(32) NOT NULL,
    meas_mime_type VARCHAR(64) NOT NULL,
    meas_size_bytes INTEGER NOT NULL,
    meas_sha256 VARCHAR(64) NOT NULL,
    meas_blob LONGBLOB NOT NULL,
    meas_created_at BIGINT NOT NULL,
    PRIMARY KEY (meas_id),
    KEY idx_meas_owner (meas_owner_user_id),
    KEY idx_meas_sha256 (meas_sha256)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_account (
    usac_id BIGINT NOT NULL AUTO_INCREMENT,
    usac_username VARCHAR(64) NOT NULL,
    usac_password_hash VARCHAR(255) NOT NULL,
    usac_email VARCHAR(190) NULL,
    usac_email_verified_at BIGINT NULL,
    usac_email_verify_token VARCHAR(128) NULL,
    usac_role VARCHAR(32) NOT NULL DEFAULT 'player',
    usac_registered_ip VARCHAR(64) NOT NULL,
    usac_last_ip VARCHAR(64) NOT NULL,
    usac_multi_declared SMALLINT NOT NULL DEFAULT 0,
    usac_multi_approved_at BIGINT NULL,
    usac_multi_approved_by BIGINT NULL,
    usac_is_active SMALLINT NOT NULL DEFAULT 1,
    usac_last_active_at BIGINT NOT NULL,
    usac_offline_mail_sent_at BIGINT NULL,
    usac_created_at BIGINT NOT NULL,
    PRIMARY KEY (usac_id),
    UNIQUE KEY uq_usac_username (usac_username),
    UNIQUE KEY uq_usac_email (usac_email),
    KEY idx_usac_last_ip (usac_last_ip),
    KEY idx_usac_last_active (usac_last_active_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_token (
    ustk_id BIGINT NOT NULL AUTO_INCREMENT,
    ustk_user_id BIGINT NOT NULL,
    ustk_token_hash VARCHAR(128) NOT NULL,
    ustk_label VARCHAR(64) NOT NULL DEFAULT 'web',
    ustk_expires_at BIGINT NOT NULL,
    ustk_last_used_at BIGINT NOT NULL,
    ustk_created_at BIGINT NOT NULL,
    PRIMARY KEY (ustk_id),
    UNIQUE KEY uq_ustk_token_hash (ustk_token_hash),
    KEY idx_ustk_user (ustk_user_id),
    CONSTRAINT fk_ustk_user FOREIGN KEY (ustk_user_id) REFERENCES user_account (usac_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_profile (
    uspr_user_id BIGINT NOT NULL,
    uspr_locale VARCHAR(16) NOT NULL DEFAULT 'en',
    uspr_rank_key VARCHAR(32) NOT NULL DEFAULT 'mayor',
    uspr_score BIGINT NOT NULL DEFAULT 0,
    uspr_prestige BIGINT NOT NULL DEFAULT 0,
    uspr_tick_minutes BIGINT NOT NULL DEFAULT 0,
    uspr_last_tick_accrual_at BIGINT NOT NULL DEFAULT 0,
    uspr_avatar_media_id BIGINT NULL,
    uspr_ruler_tile_id BIGINT NULL,
    uspr_ruler_activity VARCHAR(32) NULL,
    uspr_ruler_activity_until BIGINT NULL,
    uspr_attacks_sent_today INTEGER NOT NULL DEFAULT 0,
    uspr_attacks_received_today INTEGER NOT NULL DEFAULT 0,
    uspr_attack_day_key VARCHAR(16) NOT NULL DEFAULT '',
    uspr_updated_at BIGINT NOT NULL,
    PRIMARY KEY (uspr_user_id),
    KEY idx_uspr_score (uspr_score),
    CONSTRAINT fk_uspr_user FOREIGN KEY (uspr_user_id) REFERENCES user_account (usac_id) ON DELETE CASCADE,
    CONSTRAINT fk_uspr_avatar FOREIGN KEY (uspr_avatar_media_id) REFERENCES media_asset (meas_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS world_state (
    wrst_id BIGINT NOT NULL,
    wrst_name VARCHAR(128) NOT NULL DEFAULT 'Everrond',
    wrst_seed BIGINT NOT NULL,
    wrst_epoch_at BIGINT NOT NULL,
    wrst_min_q INTEGER NOT NULL DEFAULT 0,
    wrst_max_q INTEGER NOT NULL DEFAULT 199,
    wrst_min_r INTEGER NOT NULL DEFAULT 0,
    wrst_max_r INTEGER NOT NULL DEFAULT 199,
    wrst_last_cron_at BIGINT NOT NULL DEFAULT 0,
    wrst_last_ranking_at BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (wrst_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS map_tile (
    mpti_id BIGINT NOT NULL AUTO_INCREMENT,
    mpti_q INTEGER NOT NULL,
    mpti_r INTEGER NOT NULL,
    mpti_terrain VARCHAR(32) NOT NULL,
    mpti_fertility INTEGER NOT NULL DEFAULT 50,
    mpti_forest_density INTEGER NOT NULL DEFAULT 50,
    mpti_water_access INTEGER NOT NULL DEFAULT 50,
    mpti_has_river SMALLINT NOT NULL DEFAULT 0,
    mpti_is_coastal SMALLINT NOT NULL DEFAULT 0,
    mpti_ore_type VARCHAR(32) NULL,
    mpti_ore_richness INTEGER NOT NULL DEFAULT 0,
    mpti_owner_user_id BIGINT NULL,
    mpti_settlement_id BIGINT NULL,
    mpti_tile_role VARCHAR(32) NOT NULL DEFAULT 'wild',
    mpti_claimed_at BIGINT NULL,
    PRIMARY KEY (mpti_id),
    UNIQUE KEY uq_mpti_qr (mpti_q, mpti_r),
    KEY idx_mpti_owner (mpti_owner_user_id),
    KEY idx_mpti_role (mpti_tile_role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settlement (
    setl_id BIGINT NOT NULL AUTO_INCREMENT,
    setl_user_id BIGINT NOT NULL,
    setl_tile_id BIGINT NOT NULL,
    setl_name VARCHAR(96) NOT NULL,
    setl_is_capital SMALLINT NOT NULL DEFAULT 0,
    setl_population BIGINT NOT NULL DEFAULT 80000,
    setl_happiness INTEGER NOT NULL DEFAULT 75,
    setl_tax_rate INTEGER NOT NULL DEFAULT 10,
    setl_water_satisfaction INTEGER NOT NULL DEFAULT 100,
    setl_gold_pocket BIGINT NOT NULL DEFAULT 250000,
    setl_gold_vault BIGINT NOT NULL DEFAULT 0,
    setl_last_simulated_at BIGINT NOT NULL,
    setl_created_at BIGINT NOT NULL,
    PRIMARY KEY (setl_id),
    UNIQUE KEY uq_setl_tile (setl_tile_id),
    KEY idx_setl_user (setl_user_id),
    CONSTRAINT fk_setl_user FOREIGN KEY (setl_user_id) REFERENCES user_account (usac_id) ON DELETE CASCADE,
    CONSTRAINT fk_setl_tile FOREIGN KEY (setl_tile_id) REFERENCES map_tile (mpti_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settlement_resource (
    sres_id BIGINT NOT NULL AUTO_INCREMENT,
    sres_settlement_id BIGINT NOT NULL,
    sres_resource_key VARCHAR(32) NOT NULL,
    sres_amount BIGINT NOT NULL DEFAULT 0,
    sres_storage_cap BIGINT NOT NULL DEFAULT 1200000,
    sres_is_full_paused SMALLINT NOT NULL DEFAULT 0,
    PRIMARY KEY (sres_id),
    UNIQUE KEY uq_sres_setl_res (sres_settlement_id, sres_resource_key),
    CONSTRAINT fk_sres_settlement FOREIGN KEY (sres_settlement_id) REFERENCES settlement (setl_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settlement_building (
    sbdg_id BIGINT NOT NULL AUTO_INCREMENT,
    sbdg_settlement_id BIGINT NOT NULL,
    sbdg_building_key VARCHAR(32) NOT NULL,
    sbdg_level INTEGER NOT NULL DEFAULT 0,
    sbdg_wage_percent INTEGER NOT NULL DEFAULT 100,
    sbdg_active_recipe VARCHAR(32) NULL,
    sbdg_active_workers INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (sbdg_id),
    UNIQUE KEY uq_sbdg_setl_key (sbdg_settlement_id, sbdg_building_key),
    CONSTRAINT fk_sbdg_settlement FOREIGN KEY (sbdg_settlement_id) REFERENCES settlement (setl_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS building_queue (
    bdqu_id BIGINT NOT NULL AUTO_INCREMENT,
    bdqu_settlement_id BIGINT NOT NULL,
    bdqu_building_key VARCHAR(32) NOT NULL,
    bdqu_target_level INTEGER NOT NULL,
    bdqu_cost_json TEXT NOT NULL,
    bdqu_started_at BIGINT NOT NULL,
    bdqu_finish_at BIGINT NOT NULL,
    bdqu_status VARCHAR(24) NOT NULL DEFAULT 'queued',
    PRIMARY KEY (bdqu_id),
    KEY idx_bdqu_setl_status (bdqu_settlement_id, bdqu_status),
    KEY idx_bdqu_finish (bdqu_finish_at),
    CONSTRAINT fk_bdqu_settlement FOREIGN KEY (bdqu_settlement_id) REFERENCES settlement (setl_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settlement_defense (
    sdef_id BIGINT NOT NULL AUTO_INCREMENT,
    sdef_tile_id BIGINT NOT NULL,
    sdef_defense_key VARCHAR(32) NOT NULL,
    sdef_level INTEGER NOT NULL DEFAULT 0,
    sdef_garrison_troops INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (sdef_id),
    UNIQUE KEY uq_sdef_tile_key (sdef_tile_id, sdef_defense_key),
    CONSTRAINT fk_sdef_tile FOREIGN KEY (sdef_tile_id) REFERENCES map_tile (mpti_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settlement_troop (
    strp_id BIGINT NOT NULL AUTO_INCREMENT,
    strp_settlement_id BIGINT NOT NULL,
    strp_unit_key VARCHAR(32) NOT NULL,
    strp_available INTEGER NOT NULL DEFAULT 0,
    strp_garrisoned INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (strp_id),
    UNIQUE KEY uq_strp_setl_unit (strp_settlement_id, strp_unit_key),
    CONSTRAINT fk_strp_settlement FOREIGN KEY (strp_settlement_id) REFERENCES settlement (setl_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS troop_infirmary (
    trinf_id BIGINT NOT NULL AUTO_INCREMENT,
    trinf_settlement_id BIGINT NOT NULL,
    trinf_unit_key VARCHAR(32) NOT NULL,
    trinf_count INTEGER NOT NULL,
    trinf_repair_gold BIGINT NOT NULL DEFAULT 0,
    trinf_recover_at BIGINT NOT NULL,
    PRIMARY KEY (trinf_id),
    KEY idx_trinf_recover (trinf_recover_at),
    KEY idx_trinf_setl (trinf_settlement_id),
    CONSTRAINT fk_trinf_settlement FOREIGN KEY (trinf_settlement_id) REFERENCES settlement (setl_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS march_order (
    mrch_id BIGINT NOT NULL AUTO_INCREMENT,
    mrch_order_type VARCHAR(32) NOT NULL,
    mrch_sender_user_id BIGINT NOT NULL,
    mrch_origin_settlement_id BIGINT NOT NULL,
    mrch_target_user_id BIGINT NOT NULL,
    mrch_target_tile_id BIGINT NOT NULL,
    mrch_payload_json TEXT NOT NULL,
    mrch_departed_at BIGINT NOT NULL,
    mrch_arrive_at BIGINT NOT NULL,
    mrch_status VARCHAR(24) NOT NULL DEFAULT 'in_transit',
    PRIMARY KEY (mrch_id),
    KEY idx_mrch_status_arrive (mrch_status, mrch_arrive_at, mrch_id),
    KEY idx_mrch_sender (mrch_sender_user_id),
    KEY idx_mrch_target (mrch_target_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS battle_report (
    btlr_id BIGINT NOT NULL AUTO_INCREMENT,
    btlr_march_id BIGINT NULL,
    btlr_attacker_user_id BIGINT NOT NULL,
    btlr_defender_user_id BIGINT NOT NULL,
    btlr_target_tile_id BIGINT NOT NULL,
    btlr_winner VARCHAR(24) NOT NULL,
    btlr_looted_gold BIGINT NOT NULL DEFAULT 0,
    btlr_outpost_captured SMALLINT NOT NULL DEFAULT 0,
    btlr_seed BIGINT NOT NULL,
    btlr_summary_json TEXT NOT NULL,
    btlr_occurred_at BIGINT NOT NULL,
    PRIMARY KEY (btlr_id),
    KEY idx_btlr_attacker (btlr_attacker_user_id),
    KEY idx_btlr_defender (btlr_defender_user_id),
    KEY idx_btlr_occurred (btlr_occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS research_progress (
    rspr_id BIGINT NOT NULL AUTO_INCREMENT,
    rspr_user_id BIGINT NOT NULL,
    rspr_tech_key VARCHAR(48) NOT NULL,
    rspr_level INTEGER NOT NULL DEFAULT 1,
    rspr_upgrading_to INTEGER NULL,
    rspr_finish_at BIGINT NULL,
    PRIMARY KEY (rspr_id),
    UNIQUE KEY uq_rspr_user_tech (rspr_user_id, rspr_tech_key),
    CONSTRAINT fk_rspr_user FOREIGN KEY (rspr_user_id) REFERENCES user_account (usac_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS megaproject (
    mgpr_id BIGINT NOT NULL AUTO_INCREMENT,
    mgpr_project_key VARCHAR(48) NOT NULL,
    mgpr_owner_user_id BIGINT NULL,
    mgpr_faction_id BIGINT NULL,
    mgpr_contributed_json TEXT NOT NULL,
    mgpr_is_completed SMALLINT NOT NULL DEFAULT 0,
    mgpr_completed_at BIGINT NULL,
    mgpr_created_at BIGINT NOT NULL,
    PRIMARY KEY (mgpr_id),
    KEY idx_mgpr_user (mgpr_owner_user_id),
    KEY idx_mgpr_faction (mgpr_faction_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS faction (
    fact_id BIGINT NOT NULL AUTO_INCREMENT,
    fact_name VARCHAR(96) NOT NULL,
    fact_tag VARCHAR(12) NOT NULL,
    fact_founder_user_id BIGINT NOT NULL,
    fact_crest_media_id BIGINT NULL,
    fact_status VARCHAR(24) NOT NULL DEFAULT 'forming',
    fact_attacks_today INTEGER NOT NULL DEFAULT 0,
    fact_attack_day_key VARCHAR(16) NOT NULL DEFAULT '',
    fact_created_at BIGINT NOT NULL,
    PRIMARY KEY (fact_id),
    UNIQUE KEY uq_fact_name (fact_name),
    UNIQUE KEY uq_fact_tag (fact_tag),
    CONSTRAINT fk_fact_founder FOREIGN KEY (fact_founder_user_id) REFERENCES user_account (usac_id) ON DELETE RESTRICT,
    CONSTRAINT fk_fact_crest FOREIGN KEY (fact_crest_media_id) REFERENCES media_asset (meas_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS faction_member (
    fcmb_id BIGINT NOT NULL AUTO_INCREMENT,
    fcmb_faction_id BIGINT NOT NULL,
    fcmb_user_id BIGINT NOT NULL,
    fcmb_role VARCHAR(24) NOT NULL DEFAULT 'member',
    fcmb_status VARCHAR(24) NOT NULL DEFAULT 'active',
    fcmb_joined_at BIGINT NOT NULL,
    fcmb_left_at BIGINT NULL,
    fcmb_rejoin_cooldown_until BIGINT NULL,
    fcmb_non_aggression_until BIGINT NULL,
    PRIMARY KEY (fcmb_id),
    KEY idx_fcmb_faction_status (fcmb_faction_id, fcmb_status),
    KEY idx_fcmb_user_status (fcmb_user_id, fcmb_status),
    CONSTRAINT fk_fcmb_faction FOREIGN KEY (fcmb_faction_id) REFERENCES faction (fact_id) ON DELETE CASCADE,
    CONSTRAINT fk_fcmb_user FOREIGN KEY (fcmb_user_id) REFERENCES user_account (usac_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS faction_vote (
    fcvt_id BIGINT NOT NULL AUTO_INCREMENT,
    fcvt_faction_id BIGINT NOT NULL,
    fcvt_vote_type VARCHAR(32) NOT NULL,
    fcvt_candidate_user_id BIGINT NULL,
    fcvt_voter_user_id BIGINT NOT NULL,
    fcvt_created_at BIGINT NOT NULL,
    PRIMARY KEY (fcvt_id),
    UNIQUE KEY uq_fcvt_unique_ballot (fcvt_faction_id, fcvt_vote_type, fcvt_voter_user_id),
    CONSTRAINT fk_fcvt_faction FOREIGN KEY (fcvt_faction_id) REFERENCES faction (fact_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS market_offer (
    mkof_id BIGINT NOT NULL AUTO_INCREMENT,
    mkof_seller_user_id BIGINT NOT NULL,
    mkof_settlement_id BIGINT NOT NULL,
    mkof_faction_id BIGINT NULL,
    mkof_offer_type VARCHAR(24) NOT NULL DEFAULT 'trade',
    mkof_resource_key VARCHAR(32) NOT NULL,
    mkof_quantity BIGINT NOT NULL,
    mkof_unit_price_gold BIGINT NOT NULL,
    mkof_escrow_buyer_user_id BIGINT NULL,
    mkof_escrow_gold BIGINT NOT NULL DEFAULT 0,
    mkof_status VARCHAR(24) NOT NULL DEFAULT 'open',
    mkof_created_at BIGINT NOT NULL,
    PRIMARY KEY (mkof_id),
    KEY idx_mkof_status_res (mkof_status, mkof_resource_key),
    KEY idx_mkof_faction (mkof_faction_id, mkof_offer_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS market_price_history (
    mkph_id BIGINT NOT NULL AUTO_INCREMENT,
    mkph_resource_key VARCHAR(32) NOT NULL,
    mkph_unit_price_gold BIGINT NOT NULL,
    mkph_quantity BIGINT NOT NULL,
    mkph_traded_at BIGINT NOT NULL,
    PRIMARY KEY (mkph_id),
    KEY idx_mkph_res_time (mkph_resource_key, mkph_traded_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS trader_visit_log (
    trvl_id BIGINT NOT NULL AUTO_INCREMENT,
    trvl_sender_user_id BIGINT NOT NULL,
    trvl_target_user_id BIGINT NOT NULL,
    trvl_day_key VARCHAR(16) NOT NULL,
    trvl_loot_json TEXT NOT NULL,
    trvl_visited_at BIGINT NOT NULL,
    PRIMARY KEY (trvl_id),
    UNIQUE KEY uq_trvl_sender_target_day (trvl_sender_user_id, trvl_target_user_id, trvl_day_key),
    KEY idx_trvl_sender_day (trvl_sender_user_id, trvl_day_key),
    KEY idx_trvl_target_day (trvl_target_user_id, trvl_day_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS game_event (
    gmev_id BIGINT NOT NULL AUTO_INCREMENT,
    gmev_code VARCHAR(64) NOT NULL,
    gmev_title_key VARCHAR(128) NOT NULL,
    gmev_event_type VARCHAR(32) NOT NULL,
    gmev_config_json TEXT NOT NULL,
    gmev_reward_json TEXT NOT NULL,
    gmev_start_at BIGINT NOT NULL,
    gmev_end_at BIGINT NOT NULL,
    gmev_is_active SMALLINT NOT NULL DEFAULT 1,
    PRIMARY KEY (gmev_id),
    UNIQUE KEY uq_gmev_code (gmev_code),
    KEY idx_gmev_window (gmev_is_active, gmev_start_at, gmev_end_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS quest_definition (
    qdef_id BIGINT NOT NULL AUTO_INCREMENT,
    qdef_code VARCHAR(64) NOT NULL,
    qdef_title_key VARCHAR(128) NOT NULL,
    qdef_schedule_type VARCHAR(24) NOT NULL DEFAULT 'date_range',
    qdef_start_at BIGINT NULL,
    qdef_end_at BIGINT NULL,
    qdef_weekday_mask VARCHAR(32) NULL,
    qdef_time_from VARCHAR(8) NULL,
    qdef_time_to VARCHAR(8) NULL,
    qdef_steps_json TEXT NOT NULL,
    qdef_reward_json TEXT NOT NULL,
    qdef_is_active SMALLINT NOT NULL DEFAULT 1,
    PRIMARY KEY (qdef_id),
    UNIQUE KEY uq_qdef_code (qdef_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS quest_progress (
    qprg_id BIGINT NOT NULL AUTO_INCREMENT,
    qprg_user_id BIGINT NOT NULL,
    qprg_quest_id BIGINT NOT NULL,
    qprg_current_step INTEGER NOT NULL DEFAULT 0,
    qprg_steps_state_json TEXT NOT NULL,
    qprg_status VARCHAR(24) NOT NULL DEFAULT 'active',
    qprg_started_at BIGINT NOT NULL,
    qprg_completed_at BIGINT NULL,
    PRIMARY KEY (qprg_id),
    UNIQUE KEY uq_qprg_user_quest (qprg_user_id, qprg_quest_id),
    CONSTRAINT fk_qprg_user FOREIGN KEY (qprg_user_id) REFERENCES user_account (usac_id) ON DELETE CASCADE,
    CONSTRAINT fk_qprg_quest FOREIGN KEY (qprg_quest_id) REFERENCES quest_definition (qdef_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS reward_claim (
    rwcl_id BIGINT NOT NULL AUTO_INCREMENT,
    rwcl_user_id BIGINT NOT NULL,
    rwcl_token VARCHAR(64) NOT NULL,
    rwcl_source_type VARCHAR(32) NOT NULL,
    rwcl_source_ref VARCHAR(64) NOT NULL,
    rwcl_reward_json TEXT NOT NULL,
    rwcl_claimed_at BIGINT NULL,
    rwcl_created_at BIGINT NOT NULL,
    PRIMARY KEY (rwcl_id),
    UNIQUE KEY uq_rwcl_token (rwcl_token),
    KEY idx_rwcl_user (rwcl_user_id),
    CONSTRAINT fk_rwcl_user FOREIGN KEY (rwcl_user_id) REFERENCES user_account (usac_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS player_message (
    pmsg_id BIGINT NOT NULL AUTO_INCREMENT,
    pmsg_sender_user_id BIGINT NULL,
    pmsg_recipient_user_id BIGINT NOT NULL,
    pmsg_subject VARCHAR(190) NOT NULL,
    pmsg_body TEXT NOT NULL,
    pmsg_source_lang VARCHAR(16) NOT NULL DEFAULT 'en',
    pmsg_reward_token VARCHAR(64) NULL,
    pmsg_read_at BIGINT NULL,
    pmsg_created_at BIGINT NOT NULL,
    PRIMARY KEY (pmsg_id),
    KEY idx_pmsg_recipient (pmsg_recipient_user_id, pmsg_created_at),
    CONSTRAINT fk_pmsg_recipient FOREIGN KEY (pmsg_recipient_user_id) REFERENCES user_account (usac_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS message_translation (
    mstr_id BIGINT NOT NULL AUTO_INCREMENT,
    mstr_message_id BIGINT NOT NULL,
    mstr_target_lang VARCHAR(16) NOT NULL,
    mstr_translated_subject VARCHAR(190) NOT NULL,
    mstr_translated_body TEXT NOT NULL,
    mstr_provider VARCHAR(32) NOT NULL,
    mstr_created_at BIGINT NOT NULL,
    PRIMARY KEY (mstr_id),
    UNIQUE KEY uq_mstr_msg_lang (mstr_message_id, mstr_target_lang),
    CONSTRAINT fk_mstr_message FOREIGN KEY (mstr_message_id) REFERENCES player_message (pmsg_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ranking_snapshot (
    rksn_id BIGINT NOT NULL AUTO_INCREMENT,
    rksn_user_id BIGINT NOT NULL,
    rksn_rank_position INTEGER NOT NULL,
    rksn_total_score BIGINT NOT NULL,
    rksn_economy_score BIGINT NOT NULL,
    rksn_military_score BIGINT NOT NULL,
    rksn_territory_count INTEGER NOT NULL,
    rksn_population BIGINT NOT NULL,
    rksn_computed_at BIGINT NOT NULL,
    PRIMARY KEY (rksn_id),
    UNIQUE KEY uq_rksn_user (rksn_user_id),
    KEY idx_rksn_rank (rksn_rank_position)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

SET FOREIGN_KEY_CHECKS = 1;

-- Kingdoms of Everrond - SQLite 3 Test & Local Simulation Schema
-- 100% identical table and column names to schema.mysql.sql and schema.pgsql.sql.

PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS media_asset (
    meas_id INTEGER PRIMARY KEY AUTOINCREMENT,
    meas_owner_user_id INTEGER NULL,
    meas_category TEXT NOT NULL,
    meas_mime_type TEXT NOT NULL,
    meas_size_bytes INTEGER NOT NULL,
    meas_sha256 TEXT NOT NULL,
    meas_blob BLOB NOT NULL,
    meas_created_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS user_account (
    usac_id INTEGER PRIMARY KEY AUTOINCREMENT,
    usac_username TEXT NOT NULL UNIQUE,
    usac_password_hash TEXT NOT NULL,
    usac_email TEXT NULL UNIQUE,
    usac_email_verified_at INTEGER NULL,
    usac_email_verify_token TEXT NULL,
    usac_role TEXT NOT NULL DEFAULT 'player',
    usac_registered_ip TEXT NOT NULL,
    usac_last_ip TEXT NOT NULL,
    usac_multi_declared INTEGER NOT NULL DEFAULT 0,
    usac_multi_approved_at INTEGER NULL,
    usac_multi_approved_by INTEGER NULL,
    usac_is_active INTEGER NOT NULL DEFAULT 1,
    usac_last_active_at INTEGER NOT NULL,
    usac_offline_mail_sent_at INTEGER NULL,
    usac_created_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS user_token (
    ustk_id INTEGER PRIMARY KEY AUTOINCREMENT,
    ustk_user_id INTEGER NOT NULL REFERENCES user_account (usac_id) ON DELETE CASCADE,
    ustk_token_hash TEXT NOT NULL UNIQUE,
    ustk_label TEXT NOT NULL DEFAULT 'web',
    ustk_expires_at INTEGER NOT NULL,
    ustk_last_used_at INTEGER NOT NULL,
    ustk_created_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS user_profile (
    uspr_user_id INTEGER PRIMARY KEY REFERENCES user_account (usac_id) ON DELETE CASCADE,
    uspr_locale TEXT NOT NULL DEFAULT 'en',
    uspr_rank_key TEXT NOT NULL DEFAULT 'mayor',
    uspr_score INTEGER NOT NULL DEFAULT 0,
    uspr_prestige INTEGER NOT NULL DEFAULT 0,
    uspr_tick_minutes INTEGER NOT NULL DEFAULT 0,
    uspr_last_tick_accrual_at INTEGER NOT NULL DEFAULT 0,
    uspr_avatar_media_id INTEGER NULL REFERENCES media_asset (meas_id) ON DELETE SET NULL,
    uspr_ruler_tile_id INTEGER NULL,
    uspr_ruler_activity TEXT NULL,
    uspr_ruler_activity_until INTEGER NULL,
    uspr_attacks_sent_today INTEGER NOT NULL DEFAULT 0,
    uspr_attacks_received_today INTEGER NOT NULL DEFAULT 0,
    uspr_attack_day_key TEXT NOT NULL DEFAULT '',
    uspr_updated_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS world_state (
    wrst_id INTEGER PRIMARY KEY,
    wrst_name TEXT NOT NULL DEFAULT 'Everrond',
    wrst_seed INTEGER NOT NULL,
    wrst_epoch_at INTEGER NOT NULL,
    wrst_min_q INTEGER NOT NULL DEFAULT 0,
    wrst_max_q INTEGER NOT NULL DEFAULT 199,
    wrst_min_r INTEGER NOT NULL DEFAULT 0,
    wrst_max_r INTEGER NOT NULL DEFAULT 199,
    wrst_last_cron_at INTEGER NOT NULL DEFAULT 0,
    wrst_last_ranking_at INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS map_tile (
    mpti_id INTEGER PRIMARY KEY AUTOINCREMENT,
    mpti_q INTEGER NOT NULL,
    mpti_r INTEGER NOT NULL,
    mpti_terrain TEXT NOT NULL,
    mpti_fertility INTEGER NOT NULL DEFAULT 50,
    mpti_forest_density INTEGER NOT NULL DEFAULT 50,
    mpti_water_access INTEGER NOT NULL DEFAULT 50,
    mpti_has_river INTEGER NOT NULL DEFAULT 0,
    mpti_is_coastal INTEGER NOT NULL DEFAULT 0,
    mpti_ore_type TEXT NULL,
    mpti_ore_richness INTEGER NOT NULL DEFAULT 0,
    mpti_owner_user_id INTEGER NULL,
    mpti_settlement_id INTEGER NULL,
    mpti_tile_role TEXT NOT NULL DEFAULT 'wild',
    mpti_claimed_at INTEGER NULL,
    UNIQUE (mpti_q, mpti_r)
);

CREATE TABLE IF NOT EXISTS settlement (
    setl_id INTEGER PRIMARY KEY AUTOINCREMENT,
    setl_user_id INTEGER NOT NULL REFERENCES user_account (usac_id) ON DELETE CASCADE,
    setl_tile_id INTEGER NOT NULL UNIQUE REFERENCES map_tile (mpti_id) ON DELETE RESTRICT,
    setl_name TEXT NOT NULL,
    setl_is_capital INTEGER NOT NULL DEFAULT 0,
    setl_population INTEGER NOT NULL DEFAULT 80000,
    setl_happiness INTEGER NOT NULL DEFAULT 75,
    setl_tax_rate INTEGER NOT NULL DEFAULT 10,
    setl_water_satisfaction INTEGER NOT NULL DEFAULT 100,
    setl_gold_pocket INTEGER NOT NULL DEFAULT 250000,
    setl_gold_vault INTEGER NOT NULL DEFAULT 0,
    setl_last_simulated_at INTEGER NOT NULL,
    setl_created_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS settlement_resource (
    sres_id INTEGER PRIMARY KEY AUTOINCREMENT,
    sres_settlement_id INTEGER NOT NULL REFERENCES settlement (setl_id) ON DELETE CASCADE,
    sres_resource_key TEXT NOT NULL,
    sres_amount INTEGER NOT NULL DEFAULT 0,
    sres_storage_cap INTEGER NOT NULL DEFAULT 1200000,
    sres_is_full_paused INTEGER NOT NULL DEFAULT 0,
    UNIQUE (sres_settlement_id, sres_resource_key)
);

CREATE TABLE IF NOT EXISTS settlement_building (
    sbdg_id INTEGER PRIMARY KEY AUTOINCREMENT,
    sbdg_settlement_id INTEGER NOT NULL REFERENCES settlement (setl_id) ON DELETE CASCADE,
    sbdg_building_key TEXT NOT NULL,
    sbdg_level INTEGER NOT NULL DEFAULT 0,
    sbdg_wage_percent INTEGER NOT NULL DEFAULT 100,
    sbdg_active_recipe TEXT NULL,
    sbdg_active_workers INTEGER NOT NULL DEFAULT 0,
    UNIQUE (sbdg_settlement_id, sbdg_building_key)
);

CREATE TABLE IF NOT EXISTS building_queue (
    bdqu_id INTEGER PRIMARY KEY AUTOINCREMENT,
    bdqu_settlement_id INTEGER NOT NULL REFERENCES settlement (setl_id) ON DELETE CASCADE,
    bdqu_building_key TEXT NOT NULL,
    bdqu_target_level INTEGER NOT NULL,
    bdqu_cost_json TEXT NOT NULL,
    bdqu_started_at INTEGER NOT NULL,
    bdqu_finish_at INTEGER NOT NULL,
    bdqu_status TEXT NOT NULL DEFAULT 'queued'
);

CREATE TABLE IF NOT EXISTS settlement_defense (
    sdef_id INTEGER PRIMARY KEY AUTOINCREMENT,
    sdef_tile_id INTEGER NOT NULL REFERENCES map_tile (mpti_id) ON DELETE CASCADE,
    sdef_defense_key TEXT NOT NULL,
    sdef_level INTEGER NOT NULL DEFAULT 0,
    sdef_garrison_troops INTEGER NOT NULL DEFAULT 0,
    UNIQUE (sdef_tile_id, sdef_defense_key)
);

CREATE TABLE IF NOT EXISTS settlement_troop (
    strp_id INTEGER PRIMARY KEY AUTOINCREMENT,
    strp_settlement_id INTEGER NOT NULL REFERENCES settlement (setl_id) ON DELETE CASCADE,
    strp_unit_key TEXT NOT NULL,
    strp_available INTEGER NOT NULL DEFAULT 0,
    strp_garrisoned INTEGER NOT NULL DEFAULT 0,
    UNIQUE (strp_settlement_id, strp_unit_key)
);

CREATE TABLE IF NOT EXISTS troop_infirmary (
    trinf_id INTEGER PRIMARY KEY AUTOINCREMENT,
    trinf_settlement_id INTEGER NOT NULL REFERENCES settlement (setl_id) ON DELETE CASCADE,
    trinf_unit_key TEXT NOT NULL,
    trinf_count INTEGER NOT NULL,
    trinf_repair_gold INTEGER NOT NULL DEFAULT 0,
    trinf_recover_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS march_order (
    mrch_id INTEGER PRIMARY KEY AUTOINCREMENT,
    mrch_order_type TEXT NOT NULL,
    mrch_sender_user_id INTEGER NOT NULL,
    mrch_origin_settlement_id INTEGER NOT NULL,
    mrch_target_user_id INTEGER NOT NULL,
    mrch_target_tile_id INTEGER NOT NULL,
    mrch_payload_json TEXT NOT NULL,
    mrch_departed_at INTEGER NOT NULL,
    mrch_arrive_at INTEGER NOT NULL,
    mrch_status TEXT NOT NULL DEFAULT 'in_transit'
);

CREATE TABLE IF NOT EXISTS battle_report (
    btlr_id INTEGER PRIMARY KEY AUTOINCREMENT,
    btlr_march_id INTEGER NULL,
    btlr_attacker_user_id INTEGER NOT NULL,
    btlr_defender_user_id INTEGER NOT NULL,
    btlr_target_tile_id INTEGER NOT NULL,
    btlr_winner TEXT NOT NULL,
    btlr_looted_gold INTEGER NOT NULL DEFAULT 0,
    btlr_outpost_captured INTEGER NOT NULL DEFAULT 0,
    btlr_seed INTEGER NOT NULL,
    btlr_summary_json TEXT NOT NULL,
    btlr_occurred_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS research_progress (
    rspr_id INTEGER PRIMARY KEY AUTOINCREMENT,
    rspr_user_id INTEGER NOT NULL REFERENCES user_account (usac_id) ON DELETE CASCADE,
    rspr_tech_key TEXT NOT NULL,
    rspr_level INTEGER NOT NULL DEFAULT 1,
    rspr_upgrading_to INTEGER NULL,
    rspr_finish_at INTEGER NULL,
    UNIQUE (rspr_user_id, rspr_tech_key)
);

CREATE TABLE IF NOT EXISTS megaproject (
    mgpr_id INTEGER PRIMARY KEY AUTOINCREMENT,
    mgpr_project_key TEXT NOT NULL,
    mgpr_owner_user_id INTEGER NULL,
    mgpr_faction_id INTEGER NULL,
    mgpr_contributed_json TEXT NOT NULL,
    mgpr_is_completed INTEGER NOT NULL DEFAULT 0,
    mgpr_completed_at INTEGER NULL,
    mgpr_created_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS faction (
    fact_id INTEGER PRIMARY KEY AUTOINCREMENT,
    fact_name TEXT NOT NULL UNIQUE,
    fact_tag TEXT NOT NULL UNIQUE,
    fact_founder_user_id INTEGER NOT NULL REFERENCES user_account (usac_id) ON DELETE RESTRICT,
    fact_crest_media_id INTEGER NULL REFERENCES media_asset (meas_id) ON DELETE SET NULL,
    fact_status TEXT NOT NULL DEFAULT 'forming',
    fact_attacks_today INTEGER NOT NULL DEFAULT 0,
    fact_attack_day_key TEXT NOT NULL DEFAULT '',
    fact_created_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS faction_member (
    fcmb_id INTEGER PRIMARY KEY AUTOINCREMENT,
    fcmb_faction_id INTEGER NOT NULL REFERENCES faction (fact_id) ON DELETE CASCADE,
    fcmb_user_id INTEGER NOT NULL REFERENCES user_account (usac_id) ON DELETE CASCADE,
    fcmb_role TEXT NOT NULL DEFAULT 'member',
    fcmb_status TEXT NOT NULL DEFAULT 'active',
    fcmb_joined_at INTEGER NOT NULL,
    fcmb_left_at INTEGER NULL,
    fcmb_rejoin_cooldown_until INTEGER NULL,
    fcmb_non_aggression_until INTEGER NULL
);

CREATE TABLE IF NOT EXISTS faction_vote (
    fcvt_id INTEGER PRIMARY KEY AUTOINCREMENT,
    fcvt_faction_id INTEGER NOT NULL REFERENCES faction (fact_id) ON DELETE CASCADE,
    fcvt_vote_type TEXT NOT NULL,
    fcvt_candidate_user_id INTEGER NULL,
    fcvt_voter_user_id INTEGER NOT NULL,
    fcvt_created_at INTEGER NOT NULL,
    UNIQUE (fcvt_faction_id, fcvt_vote_type, fcvt_voter_user_id)
);

CREATE TABLE IF NOT EXISTS market_offer (
    mkof_id INTEGER PRIMARY KEY AUTOINCREMENT,
    mkof_seller_user_id INTEGER NOT NULL,
    mkof_settlement_id INTEGER NOT NULL,
    mkof_faction_id INTEGER NULL,
    mkof_offer_type TEXT NOT NULL DEFAULT 'trade',
    mkof_resource_key TEXT NOT NULL,
    mkof_quantity INTEGER NOT NULL,
    mkof_unit_price_gold INTEGER NOT NULL,
    mkof_escrow_buyer_user_id INTEGER NULL,
    mkof_escrow_gold INTEGER NOT NULL DEFAULT 0,
    mkof_status TEXT NOT NULL DEFAULT 'open',
    mkof_created_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS market_price_history (
    mkph_id INTEGER PRIMARY KEY AUTOINCREMENT,
    mkph_resource_key TEXT NOT NULL,
    mkph_unit_price_gold INTEGER NOT NULL,
    mkph_quantity INTEGER NOT NULL,
    mkph_traded_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS trader_visit_log (
    trvl_id INTEGER PRIMARY KEY AUTOINCREMENT,
    trvl_sender_user_id INTEGER NOT NULL,
    trvl_target_user_id INTEGER NOT NULL,
    trvl_day_key TEXT NOT NULL,
    trvl_loot_json TEXT NOT NULL,
    trvl_visited_at INTEGER NOT NULL,
    UNIQUE (trvl_sender_user_id, trvl_target_user_id, trvl_day_key)
);

CREATE TABLE IF NOT EXISTS game_event (
    gmev_id INTEGER PRIMARY KEY AUTOINCREMENT,
    gmev_code TEXT NOT NULL UNIQUE,
    gmev_title_key TEXT NOT NULL,
    gmev_event_type TEXT NOT NULL,
    gmev_config_json TEXT NOT NULL,
    gmev_reward_json TEXT NOT NULL,
    gmev_start_at INTEGER NOT NULL,
    gmev_end_at INTEGER NOT NULL,
    gmev_is_active INTEGER NOT NULL DEFAULT 1
);

CREATE TABLE IF NOT EXISTS quest_definition (
    qdef_id INTEGER PRIMARY KEY AUTOINCREMENT,
    qdef_code TEXT NOT NULL UNIQUE,
    qdef_title_key TEXT NOT NULL,
    qdef_schedule_type TEXT NOT NULL DEFAULT 'date_range',
    qdef_start_at INTEGER NULL,
    qdef_end_at INTEGER NULL,
    qdef_weekday_mask TEXT NULL,
    qdef_time_from TEXT NULL,
    qdef_time_to TEXT NULL,
    qdef_steps_json TEXT NOT NULL,
    qdef_reward_json TEXT NOT NULL,
    qdef_is_active INTEGER NOT NULL DEFAULT 1
);

CREATE TABLE IF NOT EXISTS quest_progress (
    qprg_id INTEGER PRIMARY KEY AUTOINCREMENT,
    qprg_user_id INTEGER NOT NULL REFERENCES user_account (usac_id) ON DELETE CASCADE,
    qprg_quest_id INTEGER NOT NULL REFERENCES quest_definition (qdef_id) ON DELETE CASCADE,
    qprg_current_step INTEGER NOT NULL DEFAULT 0,
    qprg_steps_state_json TEXT NOT NULL,
    qprg_status TEXT NOT NULL DEFAULT 'active',
    qprg_started_at INTEGER NOT NULL,
    qprg_completed_at INTEGER NULL,
    UNIQUE (qprg_user_id, qprg_quest_id)
);

CREATE TABLE IF NOT EXISTS reward_claim (
    rwcl_id INTEGER PRIMARY KEY AUTOINCREMENT,
    rwcl_user_id INTEGER NOT NULL REFERENCES user_account (usac_id) ON DELETE CASCADE,
    rwcl_token TEXT NOT NULL UNIQUE,
    rwcl_source_type TEXT NOT NULL,
    rwcl_source_ref TEXT NOT NULL,
    rwcl_reward_json TEXT NOT NULL,
    rwcl_claimed_at INTEGER NULL,
    rwcl_created_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS player_message (
    pmsg_id INTEGER PRIMARY KEY AUTOINCREMENT,
    pmsg_sender_user_id INTEGER NULL,
    pmsg_recipient_user_id INTEGER NOT NULL REFERENCES user_account (usac_id) ON DELETE CASCADE,
    pmsg_subject TEXT NOT NULL,
    pmsg_body TEXT NOT NULL,
    pmsg_source_lang TEXT NOT NULL DEFAULT 'en',
    pmsg_reward_token TEXT NULL,
    pmsg_read_at INTEGER NULL,
    pmsg_created_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS message_translation (
    mstr_id INTEGER PRIMARY KEY AUTOINCREMENT,
    mstr_message_id INTEGER NOT NULL REFERENCES player_message (pmsg_id) ON DELETE CASCADE,
    mstr_target_lang TEXT NOT NULL,
    mstr_translated_subject TEXT NOT NULL,
    mstr_translated_body TEXT NOT NULL,
    mstr_provider TEXT NOT NULL,
    mstr_created_at INTEGER NOT NULL,
    UNIQUE (mstr_message_id, mstr_target_lang)
);

CREATE TABLE IF NOT EXISTS ranking_snapshot (
    rksn_id INTEGER PRIMARY KEY AUTOINCREMENT,
    rksn_user_id INTEGER NOT NULL UNIQUE,
    rksn_rank_position INTEGER NOT NULL,
    rksn_total_score INTEGER NOT NULL,
    rksn_economy_score INTEGER NOT NULL,
    rksn_military_score INTEGER NOT NULL,
    rksn_territory_count INTEGER NOT NULL,
    rksn_population INTEGER NOT NULL,
    rksn_computed_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS ruler_task (
    rtask_id INTEGER PRIMARY KEY AUTOINCREMENT,
    rtask_user_id INTEGER NOT NULL REFERENCES user_account (usac_id) ON DELETE CASCADE,
    rtask_task_type TEXT NOT NULL,
    rtask_target_tile_id INTEGER NULL,
    rtask_payload_json TEXT NOT NULL,
    rtask_started_at INTEGER NOT NULL,
    rtask_travel_until INTEGER NOT NULL,
    rtask_finish_at INTEGER NOT NULL,
    rtask_status TEXT NOT NULL DEFAULT 'active'
);

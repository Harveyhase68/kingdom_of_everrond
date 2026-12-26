export interface WorldClockState {
  season: string;
  weather: string;
  crop_mult: number;
  water_mult: number;
  food_consumption_mult: number;
  build_mult: number;
  march_mult: number;
}

export interface ResourceStock {
  amount: number;
  cap: number;
  paused: boolean;
}

export interface BuildingState {
  level: number;
  wage_percent: number;
  active_recipe: string | null;
  active_workers: number;
}

export interface QueueItem {
  bdqu_id: number;
  bdqu_building_key: string;
  bdqu_target_level: number;
  bdqu_started_at: number;
  bdqu_finish_at: number;
}

export interface SettlementSnapshot {
  id: number;
  user_id: number;
  tile_id: number;
  name: string;
  is_capital: boolean;
  population: number;
  housing_capacity: number;
  happiness: number;
  tax_rate: number;
  water_satisfaction: number;
  gold_pocket: number;
  gold_vault: number;
  last_simulated_at: number;
  world_clock: WorldClockState;
  resources: Record<string, ResourceStock>;
  buildings: Record<string, BuildingState>;
  building_queue: QueueItem[];
  troops: Array<{ strp_unit_key: string; strp_available: number; strp_garrisoned: number }>;
  infirmary: Array<{ trinf_unit_key: string; trinf_count: number; trinf_recover_at: number }>;
}

export interface HexTile {
  id: number;
  q: number;
  r: number;
  terrain: string;
  has_river: boolean;
  is_coastal: boolean;
  fertility: number;
  forest_density: number;
  water_access: number;
  ore_type: string | null;
  ore_richness: number;
  owner_user_id: number | null;
  owner_username: string | null;
  tile_role: 'wild' | 'city' | 'outpost';
  settlement_name: string | null;
  is_capital: boolean;
  is_own: boolean;
}

export interface UserSession {
  user_id: number;
  username: string;
  role: string;
  email: string | null;
  profile: {
    uspr_locale: string;
    uspr_rank_key: string;
    uspr_score: number;
    uspr_prestige: number;
    uspr_tick_minutes: number;
    uspr_avatar_media_id: number | null;
  };
  settlements: Array<{ setl_id: number; setl_name: string; setl_is_capital: number; setl_tile_id: number }>;
}

export interface MessageDetail {
  id: number;
  sender_user_id: number | null;
  sender_username: string | null;
  source_lang: string;
  target_lang: string;
  is_translated: boolean;
  subject: string;
  body: string;
  original_subject: string;
  original_body: string;
  reward_token: string | null;
  reward_claimed: boolean;
  created_at: number;
}

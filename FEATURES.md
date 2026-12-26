# Features & Technical Specification

This document summarizes all implemented game mechanics and technical guarantees in **Kingdoms of Everrond**.

---

## 1. Economy & Three-Tier Resource Sink Architecture

### Resource Catalog & Production Chains
All quantities use deterministic **64-bit `BIGINT` fixed-point arithmetic (scale factor `1000`)** to prevent floating-point drift across multi-year play.

- **Raw Extraction (Wage % Slider Controlled, Hidden from Enemies):**
  - `grain` (Farm — requires water + tile fertility + season/weather)
  - `wood` (Forestry — sustainable yield throttling on over-extraction)
  - `stone` (Quarry)
  - `fish` (Fishery — bonus on rivers/coasts)
  - `iron_ore` (Iron Mine), `gold` (Gold Mine), `copper_ore` / `chromium_ore` / `gems` (Rare Mines via Outpost expansion)
  - `horses` (Stables)
- **Water Infrastructure:**
  - `water` supplied by natural rivers, `well`, `aqueduct`, `irrigation_engineering` research, and the `great_irrigation` megaproject.
  - Drought reduces natural water supply, lowering crop yields and risking city rebellion below 45% water satisfaction.
- **Refined, Equipment & Luxury Goods (Always Productive with Inputs):**
  - `bakery`: `grain + water -> bread` (feeds citizens and troops; bread shortage triggers troop desertion)
  - `blacksmith`: `iron_ore + wood -> iron_ingot`; `iron_ingot + wood -> swords`; `iron_ingot + wood + copper_ore -> shields`; `iron_ingot + chromium_ore -> armor`
  - `pottery`: `stone + wood + water -> pottery` (citizen happiness & trade)
  - `goldsmith`: `gems + gold -> jewelry` (citizen happiness, tax revenue & luxury trade)

### Three-Tier Anti-Inflation Sinks
- **Tier A – Ongoing Consumption:** Citizen food & water, building maintenance upkeep, army bread & gold upkeep, extraction worker wages, and post-battle equipment wear repair.
- **Tier B – Expansion & Development:** Unlimited building level scaling (10-slot construction queue, 60% cancel refund), research skill tree (`expansion_charter`, `irrigation_engineering`, `metallurgy`, `logistics`), troop recruitment, and outpost fortification.
- **Tier C – Long-Term Voluntary Megaprojects:** `cathedral`, `world_wonder` (faction), `trade_road` (faction), `harbor`, `great_irrigation`, `border_expedition` — massive optional resource sinks granting prestige without unfair mandatory combat pay-to-win advantages.

---

## 2. World Time, Seasons, Weather & Tick-Bank Catch-Up

- **Global World Time:** Synchronized UTC clock across all players.
- **Seasons:** Spring, Summer, Autumn, Winter (7 real days per season = 28-day year) affecting crops, water, food consumption, build speed, and march speed.
- **Weather System:** Deterministic 6-hour windows across `clear`, `rain`, `drought`, `storm`, `hail`, `snow`, and ultra-rare `tornado`.
- **Piecewise Lazy Simulation ("OGame-style"):** Exact chronological integration over weather/season boundaries and construction completion timestamps — zero artificial 24h offline cap.
- **Tick Bank:** Bounded late-starter catch-up minutes + offline absence accrual (`9h/day`, capped), spendable on construction acceleration or production bursts (requires sufficient storage & staffing to maximize value).

---

## 3. Population & Happiness

- Gradual word-of-mouth immigration and birthrate toward Housing capacity.
- Happiness (`0–100`) driven by **Food**, **Water**, **Church level**, **Tax rate**, **Employment rate**, and **Luxury goods** (`pottery`, `jewelry`).
- **Depopulation Protection Floor:** Population never drops below the protected minimum during long absences or harsh winters.
- **Ranks:** `mayor` -> `landlord` -> `baron` -> `prince` -> `king` -> `emperor`.

---

## 4. Persistent Interactive Hex World Map

- Initial **200x200** static hex grid, dynamically expandable East/West up to **3000x3000+** by shifting massive border mountain ranges outward, and dynamically shrinkable along unclaimed outer edges.
- Connected landmass bordered North/South by Sea and West/East by massive Mountain ranges, traversed by rivers, forests, plains, hills, and rare ore deposits.
- Interactive TypeScript HTML5 Canvas with **mouse-drag panning** and **scroll/button zoom**.
- **Stealth:** Rivals only see **Cities** and **Outposts**; all extraction structures remain invisible.
- **Strategic Territory Rules:** Adjacent-only expansion gated by `expansion_charter`, outermost-only outpost conquest, surrounded-capital direct-attack immunity, and ability to cut rivals off from coastal sea access.

---

## 5. Military, Fortifications & Anti-Annihilation Protection

- **7 Troop Types:** `peasant_militia`, `spearmen` (anti-cavalry), `archers` (ranged & wall bonus), `swordsmen`, `cavalry`, `knights`, `siege`.
- **8 Defenses:** `wooden_palisade`, `moat_ditch`, `brick_wall`, `stone_wall`, `water_moat`, `traps`, plus permanently garrisoned `castle_wall` and `watch_tower`.
- **Deterministic Arrival-Ordered Combat:** Marches resolve in strict `(arrive_at, march_id)` order; both economies recalculate immediately prior to combat.
- **Protections:**
  - Defeated troops recover in the **Infirmary** after **24–48 hours** (never permanently destroyed).
  - Power-ratio protection (`1:2.5`), daily attacker/defender/faction attack caps, and 7+ day offline military immunity.
  - No night protection (active saving via Vault, Market, and Faction Sparsocken is rewarded).

---

## 6. Market, Offline Traders & Faction Governance

- **Bounded Market:** Prices locked within **±30% of the rolling 30-day average** (prevents fantasy-price pushing) plus a 5% trade tax sink.
- **Faction Sparsocken:** Faction members can park and reclaim pocket gold via faction escrow offers.
- **Anti-Push Gifting:** Resources may only be gifted to weaker players; **gold can never be gifted**.
- **Offline Traders (>= 7 Days):** Max 1 trader/day per offline target (with daily sender/target caps) collecting **5–10% of resources** (never gold, never troops).
- **Factions:** 5-founder activation, 7-day leave cooldown, 14-day one-way ex-member non-aggression, oldest-member succession on departure, >50% succession vote when founder is offline 7+ days, and >50% dissolution vote / automatic cleanup when empty.

---

## 7. Social, i18n, PWA, Media & Database Standards

- **Dynamic JSON Locales:** Ships with `en.json` and `de.json`; unlimited additional languages via JSON files.
- **On-Demand Message Translation:** Translates only when a recipient reads a foreign-language message, caches per `(message_id, target_lang)` in `message_translation`, and displays *"Translated from X (Show original)"*.
- **Quests, Events & Never-Expiring Reward Links:** Supports date-range and recurring weekday+time schedules, ruler activities (Legendary Smith, 15m Church), and atomic one-time reward links that never expire.
- **PWA from Day 1:** Responsive mobile-first layout, `manifest.webmanifest`, and `sw.js`.
- **Database BLOB Media:** All avatars and faction crests are validated in memory and persisted inside `media_asset` (never saved as persistent server files).
- **Portable Naming & Schema:** Zero `UNSIGNED`, zero `ENUM`, UTF-8, lowercase English `snake_case`, and abbreviated table-name prefixes on every column across `schema.mysql.sql`, `schema.pgsql.sql`, and `schema.sqlite.sql`.

# Gameplay, Administration & Balance Testing Guide

## 1. Getting Started as a Player

1. **Found Your Kingdom:** Register with a **username and password** (email is optional). You automatically receive an unconquerable **Capital** on a fair starting hex near fertile land and water, plus starter buildings (`house`, `warehouse`, `well`, `farm`, `forestry`, `quarry`, `iron_mine`, `bakery`, `blacksmith`, `barracks`).
2. **Manage Water & Food First:**
   - Fields require **Water** (rivers, wells, aqueducts, Great Irrigation). During **Droughts**, water supply drops — build Wells early so fields stay productive and citizens never rebel from thirst!
   - The **Bakery** turns `grain + water -> bread`. Both citizens and armies eat bread; if troops run out of bread, they begin deserting.
3. **Adjust Extraction Wages (No Worker Micro-Assignment):**
   - Extraction buildings (`farm`, `forestry`, `quarry`, `fishery`, `iron_mine`, `gold_mine`, `rare_mine`, `stables`) automatically attract workers up to building capacity and population sector limits based on your **Wage % slider** (`0%–150%`).
   - Lower wages to save gold or slow extraction; raise wages to staff full capacity. Remember that high unemployment reduces happiness!
   - Processing buildings (`bakery`, `blacksmith`, `pottery`, `goldsmith`) and `barracks` are always productive when inputs are available.
4. **Queue Upgrades & Spend Your Tick Bank Wisely:**
   - Queue up to **10 unlimited-level upgrades** per settlement. Cancelling returns **60%** of resources.
   - Late starters and returning players earn **Tick-Bank minutes** (`8–10h` per day absent, capped). Spend them on **Production Bursts** or **Queue Acceleration** — make sure storage has room and mines are staffed first so the bonus isn't wasted!
5. **Protect Your Gold (Castle Vault & Faction Sparsocken):**
   - Build a **Castle Vault** (`vault` >= Level 1) to protect gold from raids (50% of unprotected **Pocket Gold** can be looted).
   - Deposits on own territory are free; deposits on faction territory cost a small fee (5%); deposits on foreign territory cost a **50% fee paid to the foreign player** (strictly from pocket gold).
   - Active faction members can also park gold safely inside **Faction Sparsocken** market escrow offers while away.

---

## 2. Expansion, Military & Factions

- **Outpost Expansion:** Upgrade **Expansion Charter** research to unlock more tiles. You may only claim **adjacent** passable hexes. Outposts boost fertility, timber, water, rare ores (`copper_ore`, `chromium_ore`, `gems`, `gold`), and can strategically block rivals from reaching the sea.
- **Defense & Outermost Conquest:**
  - Your **Capital** can never be conquered, and if completely surrounded by your own outposts it cannot even be attacked directly.
  - Enemies can only capture **outermost outposts** (never an inner outpost sandwiched between other owned tiles).
  - Build fortifications (`wooden_palisade`, `moat_ditch`, `brick_wall`, `stone_wall`, `water_moat`, `traps`) and permanently garrisoned `castle_wall` / `watch_tower` defenses on cities and outposts.
- **No Permanent Annihilation:** Defeated troops enter the **Infirmary** for **24–48 hours** and automatically return to duty afterward (with modest gear wear/repair). Power ratio protection (`1:2.5`) and daily attacker/defender/faction attack limits protect casual players.
- **Offline Players (>= 7 Days):** Cannot be attacked militarily. Instead, active players can send **1 peaceful Trader per day** to collect **5–10% of produced resources** (never gold, never troops).
- **Factions:**
  - Founding requires **5 consenting players**.
  - Leaving imposes a **7-day join cooldown** and a **14-day one-way non-aggression period** (the departed member cannot attack their old faction, though the faction may attack them immediately).
  - If the founder leaves, leadership passes to the **oldest member**. If the founder is offline **7+ days**, members can elect a new founder with a **>50% vote** (or dissolve the faction by >50% vote).

---

## 3. Multi-Account Shared IP Policy

- By default, one account is allowed per IP address.
- Households or shared networks may register additional accounts (up to 3 per IP) by checking **"Declare shared IP multi-account"**, supplying a unique **Email address** for verification, and waiting for **Admin/GM approval** via `POST /api/admin/approve-multi`.

---

## 4. Gamemaster (GM) Administration

- **Events (`game_event`):** Insert rows with `gmev_event_type = 'tick_multiplier'` (e.g., `{"multiplier": 2.0}`) or reward events with start/end timestamps.
- **Quests (`quest_definition`):** Define multi-step JSON quests supporting either `date_range` (`qdef_start_at`/`qdef_end_at`) or recurring `weekday_time` windows (`qdef_weekday_mask = '1,3,5'`, `qdef_time_from = '18:00'`, `qdef_time_to = '22:00'`). Already-met building/wall requirements auto-complete.
- **Never-Expiring Reward Links (`reward_claim`):** Generated automatically for quests/events; valid forever until claimed exactly once, then marked `[Already claimed]` in the player's message.
- **Adding New Languages:** Simply drop a new JSON file (e.g., `locales/fr.json`) following the keys in `locales/en.json` — no backend or frontend code changes required!

---

## 5. Running the Multi-Player Balance & Stress Simulator

Before launching publicly (or after tuning `config/game_rules.json`), run the automated simulator with 100–200 diverse simulated players (casual novices, casual veterans, active traders, active raiders, late starters, and 7+ day inactive sleepers):

```bash
php bin/balance_sim.php --players=100 --days=21 --map-size=60 --seed=2026
php bin/balance_sim.php --players=200 --days=30 --map-size=80 --seed=42
```

Inspect the JSON report for:
- `wall_time_seconds` (performance scaling)
- `gini_coefficient` (score inequality; target `< 0.45`)
- `late_starter_vs_median_ratio` (catch-up health; target `0.55 – 1.15`)
- `balance_warnings` (automated tuning alerts)

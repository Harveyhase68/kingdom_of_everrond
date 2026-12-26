import './styles/main.css';
import { ApiClient } from './api/client';
import { I18n } from './i18n/i18n';
import { HexMapCanvas } from './components/HexMapCanvas';
import { HexTile, MessageDetail, SettlementSnapshot, UserSession } from './types/game';

type TabKey = 'settlement' | 'map' | 'military' | 'market' | 'factions' | 'quests' | 'messages' | 'rankings' | 'profile';

class EverrondApp {
  private readonly api = new ApiClient();
  private readonly i18n = new I18n(this.api);
  private readonly root: HTMLElement;

  private session: UserSession | null = null;
  private settlement: SettlementSnapshot | null = null;
  private rules: Record<string, unknown> = {};
  private activeTab: TabKey = 'settlement';
  private authMode: 'login' | 'register' = 'login';
  private selectedMessage: MessageDetail | null = null;
  private showOriginalMessage = false;

  constructor(root: HTMLElement) {
    this.root = root;
  }

  public async boot(): Promise<void> {
    if ('serviceWorker' in navigator) {
      navigator.serviceWorker.register('/sw.js').catch(() => undefined);
    }

    await this.i18n.load();
    try {
      this.rules = await this.api.request<Record<string, unknown>>('GET', '/rules');
    } catch {
      this.rules = {};
    }

    if (this.api.hasToken()) {
      try {
        await this.refreshSession();
      } catch {
        this.api.setToken(null);
      }
    }

    this.render();
  }

  private async refreshSession(): Promise<void> {
    this.session = await this.api.request<UserSession>('GET', '/auth/me');
    const firstSettlement = this.session.settlements[0];
    if (firstSettlement) {
      this.settlement = await this.api.request<SettlementSnapshot>('GET', `/settlements/${firstSettlement.setl_id}`);
    }
  }

  private toast(msg: string, isError = false): void {
    const existing = document.querySelector('.toast');
    if (existing) {
      existing.remove();
    }
    const el = document.createElement('div');
    el.className = `toast${isError ? ' error' : ''}`;
    el.textContent = msg;
    document.body.appendChild(el);
    window.setTimeout(() => el.remove(), 4200);
  }

  private render(): void {
    if (!this.session || !this.settlement) {
      this.renderAuth();
      return;
    }

    const s = this.settlement;
    const p = this.session.profile;
    const clock = s.world_clock;

    this.root.innerHTML = `
      <header class="topbar">
        <div>
          <h1 class="brand-title">${this.i18n.t('app.title')}</h1>
        </div>
        <div class="world-status">
          <span class="status-chip">${this.escape(this.session.username)} (${this.escape(p.uspr_rank_key)})</span>
          <span class="status-chip">Season: ${this.escape(clock.season)} | Weather: ${this.escape(clock.weather)}</span>
          <span class="status-chip">${this.i18n.t('settlement.pocket_gold')}: <strong>${s.gold_pocket.toFixed(1)}</strong></span>
          <span class="status-chip">${this.i18n.t('settlement.vault_gold')}: <strong>${s.gold_vault.toFixed(1)}</strong></span>
          <span class="status-chip">${this.i18n.t('settlement.tick_bank')}: <strong>${p.uspr_tick_minutes}</strong></span>
          <button class="btn btn-secondary" id="btn-logout">${this.i18n.t('auth.logout')}</button>
        </div>
      </header>
      <nav class="nav-bar" id="main-nav">
        ${this.navButton('settlement', 'nav.settlement')}
        ${this.navButton('map', 'nav.map')}
        ${this.navButton('military', 'nav.military')}
        ${this.navButton('market', 'nav.market')}
        ${this.navButton('factions', 'nav.factions')}
        ${this.navButton('quests', 'nav.quests')}
        ${this.navButton('messages', 'nav.messages')}
        ${this.navButton('rankings', 'nav.rankings')}
        ${this.navButton('profile', 'nav.profile')}
      </nav>
      <section class="resource-strip">
        <span class="res-pill"><strong>${this.i18n.t('settlement.population')}:</strong> ${s.population.toFixed(0)}/${s.housing_capacity}</span>
        <span class="res-pill"><strong>${this.i18n.t('settlement.happiness')}:</strong> ${s.happiness}%</span>
        <span class="res-pill"><strong>${this.i18n.t('settlement.water')}:</strong> ${s.water_satisfaction}%</span>
        ${Object.entries(s.resources).map(([k, v]) => `
          <span class="res-pill${v.paused ? ' paused' : ''}" title="${v.paused ? 'Storage full - production paused' : ''}">
            <strong>${this.escape(k)}:</strong> ${v.amount.toFixed(0)}/${v.cap.toFixed(0)}
          </span>
        `).join('')}
      </section>
      <main class="main-container" id="tab-content"></main>
    `;

    this.root.querySelector('#btn-logout')?.addEventListener('click', () => {
      this.api.setToken(null);
      this.session = null;
      this.settlement = null;
      this.render();
    });

    this.root.querySelectorAll<HTMLButtonElement>('#main-nav .nav-btn').forEach((btn) => {
      btn.addEventListener('click', () => {
        this.activeTab = btn.dataset.tab as TabKey;
        this.render();
      });
    });

    const content = this.root.querySelector('#tab-content') as HTMLElement;
    switch (this.activeTab) {
      case 'settlement':
        this.renderSettlementTab(content);
        break;
      case 'map':
        void this.renderMapTab(content);
        break;
      case 'military':
        void this.renderMilitaryTab(content);
        break;
      case 'market':
        void this.renderMarketTab(content);
        break;
      case 'factions':
        void this.renderFactionsTab(content);
        break;
      case 'quests':
        void this.renderQuestsTab(content);
        break;
      case 'messages':
        void this.renderMessagesTab(content);
        break;
      case 'rankings':
        void this.renderRankingsTab(content);
        break;
      case 'profile':
        this.renderProfileTab(content);
        break;
    }
  }

  private renderAuth(): void {
    this.root.innerHTML = `
      <header class="topbar">
        <h1 class="brand-title">${this.i18n.t('app.title')}</h1>
        <div>
          <select id="auth-lang" class="input" style="width:auto">
            <option value="en"${this.i18n.currentLocale() === 'en' ? ' selected' : ''}>English</option>
            <option value="de"${this.i18n.currentLocale() === 'de' ? ' selected' : ''}>Deutsch</option>
          </select>
        </div>
      </header>
      <div class="auth-wrapper">
        <div class="panel">
          <h2>${this.authMode === 'login' ? this.i18n.t('auth.login') : this.i18n.t('auth.register')}</h2>
          <p style="color:var(--text-muted)">${this.i18n.t('app.tagline')}</p>
          <form id="auth-form">
            <div class="field">
              <label for="f-user">${this.i18n.t('auth.username')}</label>
              <input id="f-user" class="input" required minlength="3" maxlength="32" />
            </div>
            <div class="field">
              <label for="f-pass">${this.i18n.t('auth.password')}</label>
              <input id="f-pass" type="password" class="input" required minlength="8" />
            </div>
            ${this.authMode === 'register' ? `
              <div class="field">
                <label for="f-email">${this.i18n.t('auth.email_optional')}</label>
                <input id="f-email" type="email" class="input" />
              </div>
              <div class="field">
                <label style="display:flex;gap:0.5rem;align-items:center">
                  <input id="f-multi" type="checkbox" />
                  <span>${this.i18n.t('auth.declare_multi')}</span>
                </label>
              </div>
            ` : ''}
            <div style="display:flex;gap:0.65rem;margin-top:1rem">
              <button class="btn" type="submit">${this.authMode === 'login' ? this.i18n.t('auth.login') : this.i18n.t('auth.register')}</button>
              <button class="btn btn-secondary" type="button" id="toggle-auth-mode">
                ${this.authMode === 'login' ? this.i18n.t('auth.register') : this.i18n.t('auth.login')}
              </button>
            </div>
          </form>
        </div>
      </div>
    `;

    this.root.querySelector('#auth-lang')?.addEventListener('change', async (e) => {
      const lang = (e.target as HTMLSelectElement).value;
      await this.i18n.load(lang);
      this.render();
    });

    this.root.querySelector('#toggle-auth-mode')?.addEventListener('click', () => {
      this.authMode = this.authMode === 'login' ? 'register' : 'login';
      this.render();
    });

    this.root.querySelector('#auth-form')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const username = (document.getElementById('f-user') as HTMLInputElement).value;
      const password = (document.getElementById('f-pass') as HTMLInputElement).value;
      try {
        if (this.authMode === 'login') {
          const res = await this.api.request<{ token: string }>('POST', '/auth/login', { username, password });
          this.api.setToken(res.token);
        } else {
          const email = (document.getElementById('f-email') as HTMLInputElement | null)?.value || '';
          const declareMulti = (document.getElementById('f-multi') as HTMLInputElement | null)?.checked || false;
          const res = await this.api.request<{ token: string; multi_pending_approval: boolean }>('POST', '/auth/register', {
            username,
            password,
            email,
            declare_multi_account: declareMulti,
            locale: this.i18n.currentLocale(),
          });
          if (res.multi_pending_approval) {
            this.toast('Shared-IP account created! Verify your email and await GM approval.');
            return;
          }
          this.api.setToken(res.token);
        }
        await this.refreshSession();
        this.render();
      } catch (err) {
        this.toast((err as Error).message, true);
      }
    });
  }

  private renderSettlementTab(container: HTMLElement): void {
    const s = this.settlement!;
    const buildingDefs = (this.rules['buildings'] as Record<string, Record<string, unknown>>) || {};

    container.innerHTML = `
      <div class="grid-2">
        <div class="panel">
          <div class="panel-header">
            <h3>${this.escape(s.name)} — Vault, Taxes &amp; Tick Bank</h3>
          </div>
          <div class="grid-2">
            <div>
              <div class="field">
                <label>${this.i18n.t('settlement.tax_rate')} (${s.tax_rate}%)</label>
                <div style="display:flex;gap:0.5rem">
                  <input id="tax-input" type="number" min="0" max="40" value="${s.tax_rate}" class="input" />
                  <button class="btn" id="btn-save-tax">Save</button>
                </div>
              </div>
              <div class="field">
                <label>Castle Vault (Pocket: ${s.gold_pocket.toFixed(1)} | Vault: ${s.gold_vault.toFixed(1)})</label>
                <div style="display:flex;gap:0.5rem">
                  <input id="vault-amt" type="number" min="1" value="50" class="input" />
                  <button class="btn" id="btn-vault-dep">${this.i18n.t('settlement.vault_deposit')}</button>
                  <button class="btn btn-secondary" id="btn-vault-wd">${this.i18n.t('settlement.vault_withdraw')}</button>
                </div>
              </div>
            </div>
            <div>
              <div class="field">
                <label>${this.i18n.t('settlement.tick_bank')}: ${this.session!.profile.uspr_tick_minutes} min</label>
                <div style="display:flex;gap:0.5rem">
                  <input id="tick-mins" type="number" min="15" value="60" class="input" />
                  <button class="btn" id="btn-tick-prod">${this.i18n.t('settlement.spend_ticks_prod')}</button>
                  <button class="btn btn-secondary" id="btn-tick-build">${this.i18n.t('settlement.spend_ticks_build')}</button>
                </div>
              </div>
            </div>
          </div>
        </div>

        <div class="panel">
          <div class="panel-header">
            <h3>${this.i18n.t('settlement.build_queue')} (${s.building_queue.length}/10)</h3>
          </div>
          ${s.building_queue.length === 0 ? '<p style="color:var(--text-muted)">Queue is empty.</p>' : `
            <table>
              <thead><tr><th>Building</th><th>Level</th><th>Finishes</th><th></th></tr></thead>
              <tbody>
                ${s.building_queue.map((q) => `
                  <tr>
                    <td>${this.escape(q.bdqu_building_key)}</td>
                    <td>Lvl ${q.bdqu_target_level}</td>
                    <td>${new Date(q.bdqu_finish_at * 1000).toLocaleTimeString()}</td>
                    <td><button class="btn btn-danger btn-cancel-q" data-qid="${q.bdqu_id}">${this.i18n.t('settlement.cancel_refund')}</button></td>
                  </tr>
                `).join('')}
              </tbody>
            </table>
          `}
        </div>
      </div>

      <div class="panel">
        <div class="panel-header"><h3>Buildings (Unlimited Level Scaling)</h3></div>
        <div class="grid-3">
          ${Object.entries(buildingDefs).map(([bKey, def]) => {
            const state = s.buildings[bKey] || { level: 0, wage_percent: 100, active_recipe: null, active_workers: 0 };
            const isExtraction = Boolean(def['is_extraction']);
            const recipes = (def['recipes'] as Record<string, unknown> | undefined) || null;
            return `
              <div style="border:1px solid var(--border-stone);border-radius:6px;padding:0.8rem;background:#fffdf8">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:0.45rem">
                  <strong>${this.escape(bKey)}</strong>
                  <span>Lvl ${state.level}</span>
                </div>
                ${isExtraction ? `
                  <div class="field">
                    <label>${this.i18n.t('settlement.wage_slider')}: ${state.wage_percent}% (Workers: ${state.active_workers})</label>
                    <div style="display:flex;gap:0.4rem">
                      <input type="range" min="0" max="150" step="10" value="${state.wage_percent}" class="wage-range" data-bkey="${bKey}" style="flex:1" />
                      <button class="btn btn-secondary btn-set-wage" data-bkey="${bKey}">Set</button>
                    </div>
                  </div>
                ` : ''}
                ${recipes ? `
                  <div class="field">
                    <label>${this.i18n.t('settlement.recipe')}</label>
                    <div style="display:flex;gap:0.4rem">
                      <select class="recipe-select" data-bkey="${bKey}">
                        ${Object.keys(recipes).map((rk) => `<option value="${rk}"${state.active_recipe === rk ? ' selected' : ''}>${rk}</option>`).join('')}
                      </select>
                      <button class="btn btn-secondary btn-set-recipe" data-bkey="${bKey}">Set</button>
                    </div>
                  </div>
                ` : ''}
                <button class="btn btn-upgrade" data-bkey="${bKey}" style="width:100%">${this.i18n.t('settlement.upgrade')} -> Lvl ${state.level + 1}</button>
              </div>
            `;
          }).join('')}
        </div>
      </div>
    `;

    container.querySelector('#btn-save-tax')?.addEventListener('click', async () => {
      const rate = Number((document.getElementById('tax-input') as HTMLInputElement).value);
      await this.runAction(() => this.api.request('POST', `/settlements/${s.id}/tax`, { tax_rate: rate }), 'Tax rate updated.');
    });

    container.querySelector('#btn-vault-dep')?.addEventListener('click', async () => {
      const amount = Number((document.getElementById('vault-amt') as HTMLInputElement).value);
      await this.runAction(() => this.api.request('POST', `/settlements/${s.id}/vault/deposit`, { amount }), 'Deposited into Castle Vault.');
    });

    container.querySelector('#btn-vault-wd')?.addEventListener('click', async () => {
      const amount = Number((document.getElementById('vault-amt') as HTMLInputElement).value);
      await this.runAction(() => this.api.request('POST', `/settlements/${s.id}/vault/withdraw`, { amount }), 'Withdrawn to pocket.');
    });

    container.querySelector('#btn-tick-prod')?.addEventListener('click', async () => {
      const minutes = Number((document.getElementById('tick-mins') as HTMLInputElement).value);
      await this.runAction(() => this.api.request('POST', `/settlements/${s.id}/ticks/spend`, { minutes, target: 'production' }), 'Production burst applied.');
    });

    container.querySelector('#btn-tick-build')?.addEventListener('click', async () => {
      const minutes = Number((document.getElementById('tick-mins') as HTMLInputElement).value);
      await this.runAction(() => this.api.request('POST', `/settlements/${s.id}/ticks/spend`, { minutes, target: 'construction' }), 'Construction queue accelerated.');
    });

    container.querySelectorAll<HTMLButtonElement>('.btn-upgrade').forEach((b) => {
      b.addEventListener('click', () => {
        const bKey = b.dataset.bkey!;
        void this.runAction(() => this.api.request('POST', `/settlements/${s.id}/buildings/upgrade`, { building_key: bKey }), `Queued ${bKey} upgrade.`);
      });
    });

    container.querySelectorAll<HTMLButtonElement>('.btn-cancel-q').forEach((b) => {
      b.addEventListener('click', () => {
        const qid = Number(b.dataset.qid);
        void this.runAction(() => this.api.request('DELETE', `/settlements/${s.id}/buildings/queue/${qid}`), 'Construction cancelled (60% refunded).');
      });
    });

    container.querySelectorAll<HTMLButtonElement>('.btn-set-wage').forEach((b) => {
      b.addEventListener('click', () => {
        const bKey = b.dataset.bkey!;
        const slider = container.querySelector<HTMLInputElement>(`.wage-range[data-bkey="${bKey}"]`);
        const wage = Number(slider?.value || 100);
        void this.runAction(() => this.api.request('POST', `/settlements/${s.id}/buildings/wage`, { building_key: bKey, wage_percent: wage }), `Wage set to ${wage}%.`);
      });
    });

    container.querySelectorAll<HTMLButtonElement>('.btn-set-recipe').forEach((b) => {
      b.addEventListener('click', () => {
        const bKey = b.dataset.bkey!;
        const sel = container.querySelector<HTMLSelectElement>(`.recipe-select[data-bkey="${bKey}"]`);
        const recipe = sel?.value || '';
        void this.runAction(() => this.api.request('POST', `/settlements/${s.id}/buildings/recipe`, { building_key: bKey, recipe_key: recipe }), `Recipe updated to ${recipe}.`);
      });
    });
  }

  private async renderMapTab(container: HTMLElement): Promise<void> {
    container.innerHTML = `
      <div class="panel">
        <div class="panel-header">
          <h3>Interactive Hex World Map (Pan &amp; Zoom)</h3>
          <div style="display:flex;gap:0.4rem">
            <button class="btn btn-secondary" id="map-zoom-in">+ Zoom</button>
            <button class="btn btn-secondary" id="map-zoom-out">- Zoom</button>
          </div>
        </div>
        <p style="font-size:0.86rem;color:var(--text-muted)">${this.i18n.t('map.stealth_notice')}</p>
        <div id="map-canvas-host"></div>
        <div id="tile-inspector" style="margin-top:0.9rem;padding-top:0.75rem;border-top:1px solid var(--border-stone)">
          Click any hex tile to inspect terrain, rivers, ore veins, or claim an adjacent outpost.
        </div>
      </div>
    `;

    const host = container.querySelector('#map-canvas-host') as HTMLElement;
    const inspector = container.querySelector('#tile-inspector') as HTMLElement;

    const loadRegion = async (cq: number, cr: number, recenter: boolean): Promise<void> => {
      const res = await this.api.request<{ tiles: HexTile[] }>('GET', `/map/viewport?min_q=${cq - 15}&max_q=${cq + 15}&min_r=${cr - 12}&max_r=${cr + 12}`);
      mapCanvas.setTiles(res.tiles, recenter ? cq : undefined, recenter ? cr : undefined);
    };

    const mapCanvas = new HexMapCanvas(
      host,
      (tile) => {
        inspector.innerHTML = `
          <strong>Hex (${tile.q}, ${tile.r})</strong> — Terrain: <em>${this.escape(tile.terrain)}</em>
          | Fertility: ${tile.fertility} | Forest: ${tile.forest_density} | Water: ${tile.water_access}
          ${tile.has_river ? '| <strong>River</strong>' : ''}
          ${tile.is_coastal ? '| <strong>Coast</strong>' : ''}
          ${tile.ore_type ? `| Ore: <strong>${this.escape(tile.ore_type)}</strong> (${tile.ore_richness})` : ''}
          | Owner: <strong>${tile.owner_username ? this.escape(tile.owner_username) : 'Unclaimed'}</strong> (${this.escape(tile.tile_role)})
          ${tile.owner_user_id === null && tile.terrain !== 'sea' && tile.terrain !== 'border_mountain'
            ? `<div style="margin-top:0.5rem"><button class="btn" id="btn-claim-tile">${this.i18n.t('map.claim_outpost')}</button></div>`
            : ''}
        `;
        inspector.querySelector('#btn-claim-tile')?.addEventListener('click', () => {
          void this.runAction(() => this.api.request('POST', '/map/claim', { tile_id: tile.id, role: 'outpost' }), 'Adjacent outpost claimed!');
        });
      },
      (cq, cr) => {
        void loadRegion(cq, cr, false);
      },
    );

    container.querySelector('#map-zoom-in')?.addEventListener('click', () => mapCanvas.adjustZoom(0.2));
    container.querySelector('#map-zoom-out')?.addEventListener('click', () => mapCanvas.adjustZoom(-0.2));

    await loadRegion(100, 100, true);
  }

  private async renderMilitaryTab(container: HTMLElement): Promise<void> {
    const s = this.settlement!;
    const troops = (this.rules['troops'] as Record<string, unknown>) || {};
    const defenses = (this.rules['defenses'] as Record<string, unknown>) || {};
    const reportsRes = await this.api.request<{ reports: Array<Record<string, unknown>> }>('GET', '/military/reports');

    container.innerHTML = `
      <div class="grid-2">
        <div class="panel">
          <h3>${this.i18n.t('military.barracks')}</h3>
          <div class="field">
            <label>Unit Type</label>
            <select id="mil-unit">${Object.keys(troops).map((k) => `<option value="${k}">${k}</option>`).join('')}</select>
          </div>
          <div class="field">
            <label>Count</label>
            <input id="mil-count" type="number" min="1" value="10" class="input" />
          </div>
          <button class="btn" id="btn-train">Recruit Troops</button>
          <h4 style="margin-top:1rem">Active Army</h4>
          <ul>${s.troops.map((t) => `<li>${this.escape(t.strp_unit_key)}: ${t.strp_available} available (${t.strp_garrisoned} garrisoned)</li>`).join('') || '<li>No troops trained yet.</li>'}</ul>
          <h4>${this.i18n.t('military.infirmary')}</h4>
          <ul>${s.infirmary.map((i) => `<li>${this.escape(i.trinf_unit_key)} x${i.trinf_count} — returns ${new Date(i.trinf_recover_at * 1000).toLocaleString()}</li>`).join('') || '<li>No wounded troops.</li>'}</ul>
        </div>
        <div class="panel">
          <h3>${this.i18n.t('military.defenses')}</h3>
          <div class="field">
            <label>Defense Structure</label>
            <select id="def-key">${Object.keys(defenses).map((k) => `<option value="${k}">${k}</option>`).join('')}</select>
          </div>
          <div class="field">
            <label>Target Tile ID (default: your capital tile ${s.tile_id})</label>
            <input id="def-tile" type="number" value="${s.tile_id}" class="input" />
          </div>
          <button class="btn" id="btn-build-def">Build / Upgrade Defense</button>
          <hr style="margin:1.2rem 0;border:none;border-top:1px solid var(--border-stone)" />
          <h3>${this.i18n.t('military.attack')}</h3>
          <div class="field">
            <label>Target Tile ID</label>
            <input id="att-tile" type="number" class="input" />
          </div>
          <div class="field">
            <label>Unit &amp; Count</label>
            <div style="display:flex;gap:0.5rem">
              <select id="att-unit">${Object.keys(troops).map((k) => `<option value="${k}">${k}</option>`).join('')}</select>
              <input id="att-count" type="number" min="1" value="5" class="input" />
            </div>
          </div>
          <button class="btn btn-danger" id="btn-dispatch-att">Send Attack March</button>
        </div>
      </div>
      <div class="panel">
        <h3>${this.i18n.t('military.reports')}</h3>
        ${reportsRes.reports.length === 0 ? '<p style="color:var(--text-muted)">No battle reports yet.</p>' : `
          <table><thead><tr><th>Winner</th><th>Looted Pocket Gold</th><th>Outpost Captured</th><th>Date</th></tr></thead>
          <tbody>${reportsRes.reports.map((r) => `
            <tr>
              <td>${this.escape(String(r['btlr_winner']))}</td>
              <td>${(Number(r['btlr_looted_gold']) / 1000).toFixed(1)}</td>
              <td>${Number(r['btlr_outpost_captured']) === 1 ? 'Yes' : 'No'}</td>
              <td>${new Date(Number(r['btlr_occurred_at']) * 1000).toLocaleString()}</td>
            </tr>
          `).join('')}</tbody></table>
        `}
      </div>
    `;

    container.querySelector('#btn-train')?.addEventListener('click', () => {
      const unit_key = (document.getElementById('mil-unit') as HTMLSelectElement).value;
      const count = Number((document.getElementById('mil-count') as HTMLInputElement).value);
      void this.runAction(() => this.api.request('POST', '/military/train', { settlement_id: s.id, unit_key, count }), `Recruited ${count} ${unit_key}.`);
    });

    container.querySelector('#btn-build-def')?.addEventListener('click', () => {
      const defense_key = (document.getElementById('def-key') as HTMLSelectElement).value;
      const tile_id = Number((document.getElementById('def-tile') as HTMLInputElement).value);
      void this.runAction(() => this.api.request('POST', '/military/defense', { settlement_id: s.id, tile_id, defense_key }), `Built ${defense_key}.`);
    });

    container.querySelector('#btn-dispatch-att')?.addEventListener('click', () => {
      const target_tile_id = Number((document.getElementById('att-tile') as HTMLInputElement).value);
      const u = (document.getElementById('att-unit') as HTMLSelectElement).value;
      const c = Number((document.getElementById('att-count') as HTMLInputElement).value);
      void this.runAction(() => this.api.request('POST', '/military/attack', { settlement_id: s.id, target_tile_id, units: { [u]: c } }), 'Attack march dispatched!');
    });
  }

  private async renderMarketTab(container: HTMLElement): Promise<void> {
    const s = this.settlement!;
    const res = await this.api.request<{ offers: Array<Record<string, unknown>> }>('GET', '/market/offers');

    container.innerHTML = `
      <div class="grid-2">
        <div class="panel">
          <h3>Create Offer / Faction Sparsocken</h3>
          <div class="field"><label>Resource</label><input id="mk-res" value="grain" class="input" /></div>
          <div class="field"><label>Quantity</label><input id="mk-qty" type="number" value="50" class="input" /></div>
          <div class="field"><label>Unit Price (Gold, within 30d avg +/- 30%)</label><input id="mk-price" type="number" step="0.5" value="4" class="input" /></div>
          <div class="field">
            <label>Offer Type</label>
            <select id="mk-type"><option value="trade">Standard Trade</option><option value="sparsocken">Faction Sparsocken Escrow</option></select>
          </div>
          <button class="btn" id="btn-create-offer">Post Offer</button>
        </div>
        <div class="panel">
          <h3>${this.i18n.t('market.offline_trader')}</h3>
          <div class="field"><label>Offline Player User ID (7+ days inactive)</label><input id="tr-uid" type="number" class="input" /></div>
          <button class="btn" id="btn-send-trader">Send Daily Trader (5-10% resources)</button>
        </div>
      </div>
      <div class="panel">
        <h3>${this.i18n.t('market.offers')}</h3>
        <table>
          <thead><tr><th>Type</th><th>Seller</th><th>Resource</th><th>Qty</th><th>Unit Gold</th><th>Action</th></tr></thead>
          <tbody>
            ${res.offers.map((o) => `
              <tr>
                <td>${this.escape(String(o['mkof_offer_type']))}</td>
                <td>${this.escape(String(o['seller_username']))}</td>
                <td>${this.escape(String(o['mkof_resource_key']))}</td>
                <td>${(Number(o['mkof_quantity']) / 1000).toFixed(1)}</td>
                <td>${(Number(o['mkof_unit_price_gold']) / 1000).toFixed(2)}</td>
                <td>
                  ${o['mkof_offer_type'] === 'trade'
                    ? `<button class="btn btn-buy-offer" data-oid="${o['mkof_id']}">Buy</button>`
                    : `<button class="btn btn-secondary btn-park-spar" data-oid="${o['mkof_id']}">Park Gold</button>
                       <button class="btn btn-reclaim-spar" data-oid="${o['mkof_id']}">Reclaim</button>`}
                </td>
              </tr>
            `).join('') || '<tr><td colspan="6">No active market offers.</td></tr>'}
          </tbody>
        </table>
      </div>
    `;

    container.querySelector('#btn-create-offer')?.addEventListener('click', () => {
      void this.runAction(() => this.api.request('POST', '/market/offers', {
        settlement_id: s.id,
        resource_key: (document.getElementById('mk-res') as HTMLInputElement).value,
        quantity: Number((document.getElementById('mk-qty') as HTMLInputElement).value),
        unit_price_gold: Number((document.getElementById('mk-price') as HTMLInputElement).value),
        offer_type: (document.getElementById('mk-type') as HTMLSelectElement).value,
      }), 'Market offer posted.');
    });

    container.querySelector('#btn-send-trader')?.addEventListener('click', () => {
      const target_user_id = Number((document.getElementById('tr-uid') as HTMLInputElement).value);
      void this.runAction(() => this.api.request('POST', '/traders/offline', { settlement_id: s.id, target_user_id }), 'Offline trader returned with resources!');
    });

    container.querySelectorAll<HTMLButtonElement>('.btn-buy-offer').forEach((b) => {
      b.addEventListener('click', () => void this.runAction(() => this.api.request('POST', '/market/accept', { settlement_id: s.id, offer_id: Number(b.dataset.oid) }), 'Trade completed.'));
    });
    container.querySelectorAll<HTMLButtonElement>('.btn-park-spar').forEach((b) => {
      b.addEventListener('click', () => void this.runAction(() => this.api.request('POST', '/market/sparsocken/park', { settlement_id: s.id, offer_id: Number(b.dataset.oid) }), 'Gold parked in Faction Sparsocken.'));
    });
    container.querySelectorAll<HTMLButtonElement>('.btn-reclaim-spar').forEach((b) => {
      b.addEventListener('click', () => void this.runAction(() => this.api.request('POST', '/market/sparsocken/reclaim', { settlement_id: s.id, offer_id: Number(b.dataset.oid) }), 'Gold reclaimed from Sparsocken.'));
    });
  }

  private async renderFactionsTab(container: HTMLElement): Promise<void> {
    const res = await this.api.request<{ factions: Array<Record<string, unknown>> }>('GET', '/factions');
    container.innerHTML = `
      <div class="grid-2">
        <div class="panel">
          <h3>${this.i18n.t('faction.propose')}</h3>
          <div class="field"><label>Name</label><input id="fac-name" class="input" /></div>
          <div class="field"><label>Tag (2-10 chars)</label><input id="fac-tag" class="input" /></div>
          <button class="btn" id="btn-propose-fac">Propose Faction</button>
          <div style="margin-top:1rem;display:flex;gap:0.5rem;flex-wrap:wrap">
            <button class="btn btn-danger" id="btn-leave-fac">${this.i18n.t('faction.leave')}</button>
            <button class="btn btn-secondary" id="btn-dissolve-fac">${this.i18n.t('faction.vote_dissolve')}</button>
          </div>
        </div>
        <div class="panel">
          <h3>Active &amp; Forming Factions</h3>
          <table>
            <thead><tr><th>Tag</th><th>Name</th><th>Status</th><th>Members</th><th></th></tr></thead>
            <tbody>
              ${res.factions.map((f) => `
                <tr>
                  <td>[${this.escape(String(f['fact_tag']))}]</td>
                  <td>${this.escape(String(f['fact_name']))}</td>
                  <td>${this.escape(String(f['fact_status']))}</td>
                  <td>${f['member_count']}/5+</td>
                  <td><button class="btn btn-join-fac" data-fid="${f['fact_id']}">${this.i18n.t('faction.join')}</button></td>
                </tr>
              `).join('') || '<tr><td colspan="5">No factions yet.</td></tr>'}
            </tbody>
          </table>
        </div>
      </div>
    `;

    container.querySelector('#btn-propose-fac')?.addEventListener('click', () => {
      void this.runAction(() => this.api.request('POST', '/factions', {
        name: (document.getElementById('fac-name') as HTMLInputElement).value,
        tag: (document.getElementById('fac-tag') as HTMLInputElement).value,
      }), 'Faction proposed! Needs 5 founding members to activate.');
    });
    container.querySelector('#btn-leave-fac')?.addEventListener('click', () => void this.runAction(() => this.api.request('POST', '/factions/leave'), 'Left faction (7d cooldown / 14d non-aggression).'));
    container.querySelector('#btn-dissolve-fac')?.addEventListener('click', () => void this.runAction(() => this.api.request('POST', '/factions/vote-dissolve'), 'Dissolution vote recorded.'));
    container.querySelectorAll<HTMLButtonElement>('.btn-join-fac').forEach((b) => {
      b.addEventListener('click', () => void this.runAction(() => this.api.request('POST', `/factions/${b.dataset.fid}/join`), 'Joined faction!'));
    });
  }

  private async renderQuestsTab(container: HTMLElement): Promise<void> {
    const s = this.settlement!;
    const qRes = await this.api.request<{ quests: Array<Record<string, unknown>> }>('GET', '/quests');
    const techs = (this.rules['research'] as Record<string, Record<string, unknown>>) || {};

    container.innerHTML = `
      <div class="grid-2">
        <div class="panel">
          <h3>Research &amp; Expansion Skill Tree</h3>
          ${Object.entries(techs).map(([tk, def]) => `
            <div style="display:flex;justify-content:space-between;align-items:center;padding:0.45rem 0;border-bottom:1px solid var(--border-stone)">
              <span><strong>${this.escape(String(def['name'] || tk))}</strong></span>
              <button class="btn btn-start-tech" data-tk="${tk}">Start Research</button>
            </div>
          `).join('')}
        </div>
        <div class="panel">
          <h3>Ruler Activities &amp; Quests</h3>
          <div style="display:flex;gap:0.5rem;margin-bottom:1rem">
            <button class="btn btn-secondary" id="act-smith">Visit Legendary Smith (10m)</button>
            <button class="btn btn-secondary" id="act-church">Visit Church (15m)</button>
          </div>
          ${qRes.quests.map((q) => `
            <div style="border:1px solid var(--border-stone);padding:0.7rem;border-radius:5px;margin-bottom:0.6rem">
              <strong>${this.escape(String(q['qdef_title_key']))}</strong>
              <div style="margin-top:0.4rem"><button class="btn btn-adv-quest" data-qid="${q['qdef_id']}">Advance Quest Step</button></div>
            </div>
          `).join('') || '<p>No active quests.</p>'}
        </div>
      </div>
    `;

    container.querySelectorAll<HTMLButtonElement>('.btn-start-tech').forEach((b) => {
      b.addEventListener('click', () => void this.runAction(() => this.api.request('POST', '/research/start', { settlement_id: s.id, tech_key: b.dataset.tk }), 'Research started!'));
    });
    container.querySelector('#act-smith')?.addEventListener('click', () => void this.runAction(() => this.api.request('POST', '/ruler/activity', { activity: 'visit_legendary_smith' }), 'Ruler departed for the Legendary Smith.'));
    container.querySelector('#act-church')?.addEventListener('click', () => void this.runAction(() => this.api.request('POST', '/ruler/activity', { activity: 'visit_church' }), 'Ruler entered the Church (15m).'));
    container.querySelectorAll<HTMLButtonElement>('.btn-adv-quest').forEach((b) => {
      b.addEventListener('click', () => void this.runAction(() => this.api.request('POST', `/quests/${b.dataset.qid}/advance`), 'Quest step advanced!'));
    });
  }

  private async renderMessagesTab(container: HTMLElement): Promise<void> {
    const res = await this.api.request<{ messages: Array<Record<string, unknown>> }>('GET', '/messages');
    const detail = this.selectedMessage;

    container.innerHTML = `
      <div class="grid-2">
        <div class="panel">
          <h3>Inbox</h3>
          <table>
            <thead><tr><th>From</th><th>Subject</th><th>Lang</th><th></th></tr></thead>
            <tbody>
              ${res.messages.map((m) => `
                <tr>
                  <td>${this.escape(String(m['sender_username'] || 'System'))}</td>
                  <td>${this.escape(String(m['pmsg_subject']))}</td>
                  <td>${this.escape(String(m['pmsg_source_lang']))}</td>
                  <td><button class="btn btn-secondary btn-read-msg" data-mid="${m['pmsg_id']}">Read</button></td>
                </tr>
              `).join('') || '<tr><td colspan="4">Inbox empty.</td></tr>'}
            </tbody>
          </table>
          <hr style="margin:1rem 0;border:none;border-top:1px solid var(--border-stone)" />
          <h4>Send Message</h4>
          <div class="field"><label>Recipient User ID</label><input id="msg-to" type="number" class="input" /></div>
          <div class="field"><label>Subject</label><input id="msg-subj" class="input" /></div>
          <div class="field"><label>Body</label><textarea id="msg-body" rows="3" class="input"></textarea></div>
          <button class="btn" id="btn-send-msg">Send</button>
        </div>

        <div class="panel">
          <h3>Message Viewer</h3>
          ${!detail ? '<p style="color:var(--text-muted)">Select a message to read (auto-translation triggers on demand).</p>' : `
            ${detail.is_translated ? `
              <div class="translation-banner">
                <span>${this.i18n.t('messages.translated_from')} <strong>${this.escape(detail.source_lang.toUpperCase())}</strong></span>
                <button class="btn btn-secondary" id="btn-toggle-orig">
                  ${this.showOriginalMessage ? this.i18n.t('messages.show_translated') : this.i18n.t('messages.show_original')}
                </button>
              </div>
            ` : ''}
            <h4>${this.escape(this.showOriginalMessage ? detail.original_subject : detail.subject)}</h4>
            <p style="white-space:pre-wrap">${this.escape(this.showOriginalMessage ? detail.original_body : detail.body)}</p>
            ${detail.reward_token ? (detail.reward_claimed
              ? `<p><strong>${this.i18n.t('messages.already_claimed')}</strong></p>`
              : `<button class="btn" id="btn-claim-rw" data-tok="${this.escape(detail.reward_token)}">${this.i18n.t('messages.claim_reward')}</button>`) : ''}
          `}
        </div>
      </div>
    `;

    container.querySelectorAll<HTMLButtonElement>('.btn-read-msg').forEach((b) => {
      b.addEventListener('click', async () => {
        try {
          this.selectedMessage = await this.api.request<MessageDetail>('GET', `/messages/${b.dataset.mid}?lang=${encodeURIComponent(this.i18n.currentLocale())}`);
          this.showOriginalMessage = false;
          this.render();
        } catch (err) {
          this.toast((err as Error).message, true);
        }
      });
    });

    container.querySelector('#btn-toggle-orig')?.addEventListener('click', () => {
      this.showOriginalMessage = !this.showOriginalMessage;
      this.render();
    });

    container.querySelector('#btn-claim-rw')?.addEventListener('click', (e) => {
      const token = (e.currentTarget as HTMLButtonElement).dataset.tok!;
      void this.runAction(async () => {
        await this.api.request('POST', '/rewards/claim', { token });
        if (this.selectedMessage) {
          this.selectedMessage.reward_claimed = true;
        }
      }, 'Reward claimed!');
    });

    container.querySelector('#btn-send-msg')?.addEventListener('click', () => {
      void this.runAction(() => this.api.request('POST', '/messages', {
        recipient_user_id: Number((document.getElementById('msg-to') as HTMLInputElement).value),
        subject: (document.getElementById('msg-subj') as HTMLInputElement).value,
        body: (document.getElementById('msg-body') as HTMLTextAreaElement).value,
        source_lang: this.i18n.currentLocale(),
      }), 'Message sent.');
    });
  }

  private async renderRankingsTab(container: HTMLElement): Promise<void> {
    const res = await this.api.request<{ rankings: Array<Record<string, unknown>> }>('GET', '/rankings');
    container.innerHTML = `
      <div class="panel">
        <h3>Realm Rankings</h3>
        <table>
          <thead><tr><th>#</th><th>Ruler</th><th>Rank</th><th>Score</th><th>Economy</th><th>Military</th><th>Tiles</th><th>Population</th></tr></thead>
          <tbody>
            ${res.rankings.map((r) => `
              <tr>
                <td>${r['rksn_rank_position']}</td>
                <td>${this.escape(String(r['usac_username']))}</td>
                <td>${this.escape(String(r['uspr_rank_key']))}</td>
                <td><strong>${r['rksn_total_score']}</strong></td>
                <td>${r['rksn_economy_score']}</td>
                <td>${r['rksn_military_score']}</td>
                <td>${r['rksn_territory_count']}</td>
                <td>${r['rksn_population']}</td>
              </tr>
            `).join('') || '<tr><td colspan="8">Rankings will appear after the first periodic snapshot.</td></tr>'}
          </tbody>
        </table>
      </div>
    `;
  }

  private renderProfileTab(container: HTMLElement): void {
    const p = this.session!.profile;
    container.innerHTML = `
      <div class="grid-2">
        <div class="panel">
          <h3>${this.i18n.t('profile.language')}</h3>
          <select id="prof-lang" class="input">
            <option value="en"${this.i18n.currentLocale() === 'en' ? ' selected' : ''}>English (en.json)</option>
            <option value="de"${this.i18n.currentLocale() === 'de' ? ' selected' : ''}>Deutsch (de.json)</option>
          </select>
        </div>
        <div class="panel">
          <h3>${this.i18n.t('profile.avatar_upload')}</h3>
          ${p.uspr_avatar_media_id ? `<img src="/api/media/${p.uspr_avatar_media_id}" alt="Avatar" style="width:96px;height:96px;object-fit:cover;border-radius:8px;border:2px solid var(--accent-gold);margin-bottom:0.75rem" />` : ''}
          <input id="avatar-file" type="file" accept="image/png,image/jpeg,image/webp" class="input" />
          <button class="btn" id="btn-upload-avatar" style="margin-top:0.65rem">Upload Avatar</button>
        </div>
      </div>
    `;

    container.querySelector('#prof-lang')?.addEventListener('change', async (e) => {
      await this.i18n.load((e.target as HTMLSelectElement).value);
      this.render();
    });

    container.querySelector('#btn-upload-avatar')?.addEventListener('click', async () => {
      const input = document.getElementById('avatar-file') as HTMLInputElement;
      const file = input.files?.[0];
      if (!file) {
        this.toast('Select an image file first.', true);
        return;
      }
      await this.runAction(() => this.api.uploadMedia(file, 'avatar'), 'Avatar stored in database BLOB!');
    });
  }

  private async runAction(fn: () => Promise<unknown>, successMsg: string): Promise<void> {
    try {
      await fn();
      await this.refreshSession();
      this.render();
      this.toast(successMsg);
    } catch (err) {
      this.toast((err as Error).message, true);
    }
  }

  private navButton(tab: TabKey, labelKey: string): string {
    return `<button class="nav-btn${this.activeTab === tab ? ' active' : ''}" data-tab="${tab}">${this.i18n.t(labelKey)}</button>`;
  }

  private escape(val: string): string {
    return val.replace(/[&<>"']/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch] || ch));
  }
}

const appRoot = document.getElementById('app');
if (appRoot) {
  void new EverrondApp(appRoot).boot();
}

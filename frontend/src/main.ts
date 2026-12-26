import './styles/main.css';
import { ApiClient } from './api/client';
import { I18n } from './i18n/i18n';
import { HexMapCanvas } from './components/HexMapCanvas';
import { HexTile, MessageDetail, QueueItem, SettlementSnapshot, UserSession } from './types/game';

type TabKey = 'settlement' | 'town_hall' | 'map' | 'military' | 'market' | 'factions' | 'quests' | 'messages' | 'rankings' | 'profile';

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
  private activeMapCanvas: HexMapCanvas | null = null;
  private accelerateTarget: QueueItem | null = null;
  private hudCollapsed = false;

  private serverOffsetSec = 0;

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

    // 1-second lightweight live countdown ticker (updates countdown spans in place without losing focus)
    window.setInterval(() => this.tickLiveCountdowns(), 1000);

    // 15-second seamless PARTIAL DOM refresh: updates ONLY topbar status, resource strip, Ruler HUD, and map ruler position (zero full-page redraw!)
    window.setInterval(() => {
      if (this.session) {
        void this.refreshLiveHudOnly();
      }
    }, 15000);

    this.render();
  }

  private async refreshLiveHudOnly(): Promise<void> {
    try {
      await this.refreshSession();
      if (!this.session || !this.settlement) {
        return;
      }

      const statusHost = document.getElementById('world-status-bar');
      if (statusHost) {
        statusHost.innerHTML = this.buildWorldStatusHtml();
        this.bindLogoutButton();
      }

      const resHost = document.getElementById('resource-strip');
      if (resHost) {
        resHost.innerHTML = this.buildResourceStripHtml();
      }

      const hudHost = document.getElementById('ruler-hud-host');
      if (hudHost) {
        this.renderRulerHud(hudHost);
      }

      if (this.activeMapCanvas) {
        this.activeMapCanvas.setRulerPosition(this.session.ruler_position ?? null);
      }

      this.tickLiveCountdowns();
    } catch {
      // Ignore transient polling failures
    }
  }

  private nowServerSec(): number {
    return Math.floor(Date.now() / 1000) + this.serverOffsetSec;
  }

  private async refreshSession(): Promise<void> {
    this.session = await this.api.request<UserSession>('GET', '/auth/me');
    if (this.session.server_time) {
      this.serverOffsetSec = this.session.server_time - Math.floor(Date.now() / 1000);
    }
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

  private formatDuration(totalSeconds: number): string {
    const sec = Math.max(0, Math.floor(totalSeconds));
    const h = Math.floor(sec / 3600);
    const m = Math.floor((sec % 3600) / 60);
    const s = sec % 60;
    if (h > 0) {
      return `${h}h ${String(m).padStart(2, '0')}m ${String(s).padStart(2, '0')}s`;
    }
    return `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
  }

  private tickLiveCountdowns(): void {
    const now = this.nowServerSec();
    document.querySelectorAll<HTMLElement>('[data-countdown-until]').forEach((el) => {
      const target = Number(el.dataset.countdownUntil || 0);
      const rem = Math.max(0, target - now);
      el.textContent = rem > 0 ? this.formatDuration(rem) : '00:00';
    });
  }

  private buildWorldStatusHtml(): string {
    const s = this.settlement!;
    const p = this.session!.profile;
    const clock = s.world_clock;
    return `
      <span class="status-chip">${this.escape(this.session!.username)} (${this.escape(this.i18n.t(`rank.${p.uspr_rank_key}`, p.uspr_rank_key))})</span>
      <span class="status-chip">${this.i18n.t('clock.season')}: ${this.escape(this.i18n.t(`season.${clock.season}`, clock.season))} | ${this.i18n.t('clock.weather')}: ${this.escape(this.i18n.t(`weather.${clock.weather}`, clock.weather))}</span>
      <span class="status-chip">${this.i18n.t('settlement.pocket_gold')}: <strong>${s.gold_pocket.toFixed(1)}</strong></span>
      <span class="status-chip">${this.i18n.t('settlement.vault_gold')}: <strong>${s.gold_vault.toFixed(1)}</strong></span>
      <span class="status-chip">${this.i18n.t('settlement.tick_bank')}: <strong>${p.uspr_tick_minutes}</strong></span>
      <button class="btn btn-secondary" id="btn-logout">${this.i18n.t('auth.logout')}</button>
    `;
  }

  private buildResourceStripHtml(): string {
    const s = this.settlement!;
    return `
      <span class="res-pill"><strong>${this.i18n.t('settlement.population')}:</strong> ${s.population.toFixed(0)}/${s.housing_capacity}</span>
      <span class="res-pill"><strong>${this.i18n.t('settlement.happiness')}:</strong> ${s.happiness}%</span>
      <span class="res-pill"><strong>${this.i18n.t('settlement.water')}:</strong> ${s.water_satisfaction}%</span>
      ${Object.entries(s.resources).map(([k, v]) => `
        <span class="res-pill${v.paused ? ' paused' : ''}" title="${v.paused ? 'Storage full - production paused' : ''}">
          <strong>${this.escape(this.i18n.t(`resource.${k}`, k))}:</strong> ${v.amount.toFixed(0)}/${v.cap.toFixed(0)}
        </span>
      `).join('')}
    `;
  }

  private bindLogoutButton(): void {
    this.root.querySelector('#btn-logout')?.addEventListener('click', () => {
      this.api.setToken(null);
      this.session = null;
      this.settlement = null;
      this.render();
    });
  }

  private render(): void {
    if (this.activeMapCanvas) {
      this.activeMapCanvas.destroy();
      this.activeMapCanvas = null;
    }

    if (!this.session || !this.settlement) {
      this.renderAuth();
      return;
    }

    this.root.innerHTML = `
      <header class="topbar">
        <div>
          <h1 class="brand-title">${this.i18n.t('app.title')}</h1>
        </div>
        <div class="world-status" id="world-status-bar">
          ${this.buildWorldStatusHtml()}
        </div>
      </header>
      <nav class="nav-bar" id="main-nav">
        ${this.navButton('settlement', 'nav.settlement')}
        ${this.navButton('town_hall', 'nav.town_hall')}
        ${this.navButton('map', 'nav.map')}
        ${this.navButton('military', 'nav.military')}
        ${this.navButton('market', 'nav.market')}
        ${this.navButton('factions', 'nav.factions')}
        ${this.navButton('quests', 'nav.quests')}
        ${this.navButton('messages', 'nav.messages')}
        ${this.navButton('rankings', 'nav.rankings')}
        ${this.navButton('profile', 'nav.profile')}
      </nav>
      <section class="resource-strip" id="resource-strip">
        ${this.buildResourceStripHtml()}
      </section>
      <main class="main-container" id="tab-content"></main>
      <div id="ruler-hud-host"></div>
      <div id="modal-host"></div>
    `;

    this.bindLogoutButton();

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
      case 'town_hall':
        this.renderTownHallTab(content);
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

    this.renderRulerHud(this.root.querySelector('#ruler-hud-host') as HTMLElement);
    this.renderAccelerateModal(this.root.querySelector('#modal-host') as HTMLElement);
    this.tickLiveCountdowns();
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
    const houseLvl = s.buildings['house']?.level ?? 0;

    container.innerHTML = `
      ${houseLvl <= 0 ? `<div class="notice-banner">${this.i18n.t('settlement.no_house_hint')}</div>` : ''}

      <div class="panel">
        <div class="panel-header">
          <h3>${this.i18n.t('settlement.build_queue')} (${s.building_queue.length}/10)</h3>
        </div>
        ${s.building_queue.length === 0 ? `<p style="color:var(--text-muted)">${this.i18n.t('settlement.queue_empty')}</p>` : `
          <table>
            <thead><tr><th>${this.i18n.t('settlement.buildings_heading').split(' ')[0]}</th><th>${this.i18n.t('settlement.level')}</th><th>${this.i18n.t('modal.accel_remaining')}</th><th></th></tr></thead>
            <tbody>
              ${s.building_queue.map((q) => `
                <tr>
                  <td><strong>${this.escape(this.i18n.t(`building.${q.bdqu_building_key}`, q.bdqu_building_key))}</strong></td>
                  <td>${this.i18n.t('settlement.level')} ${q.bdqu_target_level}</td>
                  <td><span data-countdown-until="${q.bdqu_finish_at}">--:--</span></td>
                  <td style="display:flex;gap:0.4rem;justify-content:flex-end">
                    <button class="btn btn-xs btn-accel-q" data-qid="${q.bdqu_id}">${this.i18n.t('settlement.accelerate')}</button>
                    <button class="btn btn-xs btn-danger btn-cancel-q" data-qid="${q.bdqu_id}">${this.i18n.t('settlement.cancel_refund')}</button>
                  </td>
                </tr>
              `).join('')}
            </tbody>
          </table>
        `}
      </div>

      <div class="panel">
        <div class="panel-header"><h3>${this.i18n.t('settlement.buildings_heading')}</h3></div>
        <div class="grid-3">
          ${Object.entries(buildingDefs).map(([bKey, def]) => {
            const state = s.buildings[bKey] || { level: 0, wage_percent: 100, active_recipe: null, active_workers: 0 };
            const isExtraction = Boolean(def['is_extraction']);
            const recipes = (def['recipes'] as Record<string, unknown> | undefined) || null;
            const bLabel = this.i18n.t(`building.${bKey}`, bKey);
            return `
              <div style="border:1px solid var(--border-stone);border-radius:6px;padding:0.8rem;background:#fffdf8">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:0.45rem">
                  <strong>${this.escape(bLabel)}</strong>
                  <span>${this.i18n.t('settlement.level')} ${state.level}</span>
                </div>
                ${isExtraction ? `
                  <div class="field">
                    <label>${this.i18n.t('settlement.wage_slider')}: ${state.wage_percent}% (${this.i18n.t('settlement.workers')}: ${state.active_workers})</label>
                    <div style="display:flex;gap:0.4rem">
                      <input type="range" min="0" max="150" step="10" value="${state.wage_percent}" class="wage-range" data-bkey="${bKey}" style="flex:1" />
                      <button class="btn btn-secondary btn-set-wage" data-bkey="${bKey}">${this.i18n.t('settlement.set')}</button>
                    </div>
                  </div>
                ` : ''}
                ${recipes ? `
                  <div class="field">
                    <label>${this.i18n.t('settlement.recipe')}</label>
                    <div style="display:flex;gap:0.4rem">
                      <select class="recipe-select" data-bkey="${bKey}">
                        ${Object.keys(recipes).map((rk) => `<option value="${rk}"${state.active_recipe === rk ? ' selected' : ''}>${this.escape(this.i18n.t(`recipe.${rk}`, rk))}</option>`).join('')}
                      </select>
                      <button class="btn btn-secondary btn-set-recipe" data-bkey="${bKey}">${this.i18n.t('settlement.set')}</button>
                    </div>
                  </div>
                ` : ''}
                <button class="btn btn-upgrade" data-bkey="${bKey}" style="width:100%">${this.i18n.t('settlement.upgrade')} -> ${this.i18n.t('settlement.level')} ${state.level + 1}</button>
              </div>
            `;
          }).join('')}
        </div>
      </div>
    `;

    container.querySelectorAll<HTMLButtonElement>('.btn-upgrade').forEach((b) => {
      b.addEventListener('click', () => {
        const bKey = b.dataset.bkey!;
        void this.runAction(
          () => this.api.request('POST', `/settlements/${s.id}/buildings/upgrade`, { building_key: bKey }),
          `${this.i18n.t(`building.${bKey}`, bKey)} -> ${this.i18n.t('settlement.build_queue')}`,
        );
      });
    });

    container.querySelectorAll<HTMLButtonElement>('.btn-accel-q').forEach((b) => {
      b.addEventListener('click', () => {
        const qid = Number(b.dataset.qid);
        const item = s.building_queue.find((q) => q.bdqu_id === qid) || null;
        this.accelerateTarget = item;
        this.renderAccelerateModal(this.root.querySelector('#modal-host') as HTMLElement);
      });
    });

    container.querySelectorAll<HTMLButtonElement>('.btn-cancel-q').forEach((b) => {
      b.addEventListener('click', () => {
        const qid = Number(b.dataset.qid);
        void this.runAction(() => this.api.request('DELETE', `/settlements/${s.id}/buildings/queue/${qid}`), this.i18n.t('settlement.cancel_refund'));
      });
    });

    container.querySelectorAll<HTMLButtonElement>('.btn-set-wage').forEach((b) => {
      b.addEventListener('click', () => {
        const bKey = b.dataset.bkey!;
        const slider = container.querySelector<HTMLInputElement>(`.wage-range[data-bkey="${bKey}"]`);
        const wage = Number(slider?.value || 100);
        void this.runAction(() => this.api.request('POST', `/settlements/${s.id}/buildings/wage`, { building_key: bKey, wage_percent: wage }), `${this.i18n.t('settlement.wage_slider')}: ${wage}%`);
      });
    });

    container.querySelectorAll<HTMLButtonElement>('.btn-set-recipe').forEach((b) => {
      b.addEventListener('click', () => {
        const bKey = b.dataset.bkey!;
        const sel = container.querySelector<HTMLSelectElement>(`.recipe-select[data-bkey="${bKey}"]`);
        const recipe = sel?.value || '';
        void this.runAction(() => this.api.request('POST', `/settlements/${s.id}/buildings/recipe`, { building_key: bKey, recipe_key: recipe }), this.i18n.t(`recipe.${recipe}`, recipe));
      });
    });
  }

  private renderTownHallTab(container: HTMLElement): void {
    const s = this.settlement!;
    const ticksAvail = this.session!.profile.uspr_tick_minutes;

    container.innerHTML = `
      <div class="panel">
        <div class="panel-header">
          <h2>${this.i18n.t('townhall.title')}</h2>
        </div>
        <div class="grid-2">
          <div>
            <h3>${this.i18n.t('townhall.treasury_section')}</h3>
            <div class="field">
              <label>${this.i18n.t('settlement.tax_rate')} (${s.tax_rate}%)</label>
              <div style="display:flex;gap:0.5rem">
                <input id="tax-input" type="number" min="0" max="40" value="${s.tax_rate}" class="input" />
                <button class="btn" id="btn-save-tax">${this.i18n.t('settlement.save')}</button>
              </div>
            </div>
            <div class="field">
              <label>${this.i18n.t('settlement.vault_gold')} (${this.i18n.t('settlement.pocket_gold')}: ${s.gold_pocket.toFixed(1)} | ${this.i18n.t('settlement.vault_gold')}: ${s.gold_vault.toFixed(1)})</label>
              <div style="display:flex;gap:0.5rem;flex-wrap:wrap">
                <input id="vault-amt" type="number" min="1" value="50" class="input" style="max-width:140px" />
                <button class="btn" id="btn-vault-dep">${this.i18n.t('settlement.vault_deposit')}</button>
                <button class="btn btn-secondary" id="btn-vault-wd">${this.i18n.t('settlement.vault_withdraw')}</button>
              </div>
            </div>
          </div>

          <div>
            <h3>${this.i18n.t('townhall.tick_section')}</h3>
            <p style="font-size:0.88rem;color:var(--text-muted)">${this.i18n.t('townhall.tick_explain')}</p>
            <div class="field">
              <label>${this.i18n.t('settlement.tick_bank')}: <strong>${ticksAvail}</strong></label>
              <div style="display:flex;gap:0.5rem;flex-wrap:wrap">
                <input id="tick-mins" type="number" min="5" max="${Math.max(5, ticksAvail)}" value="${Math.min(60, Math.max(5, ticksAvail))}" class="input" style="max-width:120px" />
                <button class="btn" id="btn-tick-prod">${this.i18n.t('settlement.spend_ticks_prod')}</button>
                <button class="btn btn-secondary" id="btn-tick-build">${this.i18n.t('settlement.spend_ticks_build')}</button>
              </div>
            </div>
          </div>
        </div>
      </div>
    `;

    container.querySelector('#btn-save-tax')?.addEventListener('click', () => {
      const rate = Number((document.getElementById('tax-input') as HTMLInputElement).value);
      void this.runAction(() => this.api.request('POST', `/settlements/${s.id}/tax`, { tax_rate: rate }), `${this.i18n.t('settlement.tax_rate')}: ${rate}%`);
    });

    container.querySelector('#btn-vault-dep')?.addEventListener('click', () => {
      const amount = Number((document.getElementById('vault-amt') as HTMLInputElement).value);
      void this.runAction(() => this.api.request('POST', `/settlements/${s.id}/vault/deposit`, { amount }), this.i18n.t('settlement.vault_deposit'));
    });

    container.querySelector('#btn-vault-wd')?.addEventListener('click', () => {
      const amount = Number((document.getElementById('vault-amt') as HTMLInputElement).value);
      void this.runAction(() => this.api.request('POST', `/settlements/${s.id}/vault/withdraw`, { amount }), this.i18n.t('settlement.vault_withdraw'));
    });

    container.querySelector('#btn-tick-prod')?.addEventListener('click', () => {
      const minutes = Number((document.getElementById('tick-mins') as HTMLInputElement).value);
      void this.runAction(() => this.api.request('POST', `/settlements/${s.id}/ticks/spend`, { minutes, target: 'production' }), this.i18n.t('settlement.spend_ticks_prod'));
    });

    container.querySelector('#btn-tick-build')?.addEventListener('click', () => {
      const minutes = Number((document.getElementById('tick-mins') as HTMLInputElement).value);
      void this.runAction(() => this.api.request('POST', `/settlements/${s.id}/ticks/spend`, { minutes, target: 'construction' }), this.i18n.t('settlement.spend_ticks_build'));
    });
  }

  private renderAccelerateModal(host: HTMLElement): void {
    const q = this.accelerateTarget;
    if (!q || !this.session || !this.settlement) {
      host.innerHTML = '';
      return;
    }

    const avail = this.session.profile.uspr_tick_minutes;
    const remSec = Math.max(0, q.bdqu_finish_at - this.nowServerSec());
    const remMin = Math.max(1, Math.ceil(remSec / 60));
    const defaultSpend = Math.min(avail, remMin);
    const bName = this.i18n.t(`building.${q.bdqu_building_key}`, q.bdqu_building_key);

    host.innerHTML = `
      <div class="modal-backdrop" id="accel-backdrop">
        <div class="modal-card">
          <h3>${this.i18n.t('modal.accel_title')}</h3>
          <p><strong>${this.escape(bName)}</strong> (${this.i18n.t('settlement.level')} ${q.bdqu_target_level})</p>
          <p style="font-size:0.9rem">
            ${this.i18n.t('modal.accel_remaining')}: <strong data-countdown-until="${q.bdqu_finish_at}">${this.formatDuration(remSec)}</strong><br/>
            ${this.i18n.t('modal.accel_available')}: <strong>${avail} min</strong>
          </p>
          <div class="field">
            <label for="accel-min-input">${this.i18n.t('modal.accel_minutes_label')}</label>
            <input id="accel-min-input" type="number" min="1" max="${Math.max(1, avail)}" value="${Math.max(1, defaultSpend)}" class="input" />
          </div>
          <div style="display:flex;gap:0.4rem;flex-wrap:wrap;margin-bottom:0.9rem">
            <button class="btn btn-xs btn-secondary accel-preset" data-val="5">5m</button>
            <button class="btn btn-xs btn-secondary accel-preset" data-val="15">15m</button>
            <button class="btn btn-xs btn-secondary accel-preset" data-val="60">60m</button>
            <button class="btn btn-xs btn-secondary accel-preset" data-val="${Math.min(avail, remMin)}">Max (${Math.min(avail, remMin)}m)</button>
          </div>
          <div style="display:flex;gap:0.6rem;justify-content:flex-end">
            <button class="btn btn-secondary" id="btn-accel-close">${this.i18n.t('modal.close')}</button>
            <button class="btn" id="btn-accel-confirm" ${avail <= 0 ? 'disabled' : ''}>${this.i18n.t('modal.accel_confirm')}</button>
          </div>
        </div>
      </div>
    `;

    host.querySelectorAll<HTMLButtonElement>('.accel-preset').forEach((btn) => {
      btn.addEventListener('click', () => {
        const v = Math.max(1, Math.min(avail, Number(btn.dataset.val || 1)));
        (document.getElementById('accel-min-input') as HTMLInputElement).value = String(v);
      });
    });

    const closeModal = (): void => {
      this.accelerateTarget = null;
      host.innerHTML = '';
    };

    host.querySelector('#btn-accel-close')?.addEventListener('click', closeModal);
    host.querySelector('#accel-backdrop')?.addEventListener('click', (e) => {
      if (e.target === e.currentTarget) {
        closeModal();
      }
    });

    host.querySelector('#btn-accel-confirm')?.addEventListener('click', async () => {
      const minutes = Number((document.getElementById('accel-min-input') as HTMLInputElement).value);
      const sid = this.settlement!.id;
      this.accelerateTarget = null;
      await this.runAction(
        () => this.api.request('POST', `/settlements/${sid}/ticks/spend`, { minutes, target: 'construction' }),
        `${this.i18n.t('settlement.accelerate')}: -${minutes} min`,
      );
    });
  }

  private renderRulerHud(host: HTMLElement): void {
    if (!this.session) {
      host.innerHTML = '';
      return;
    }

    const tasks = this.session.ruler_tasks || [];
    const marches = this.session.active_marches || [];
    const now = this.nowServerSec();

    host.innerHTML = `
      <aside class="ruler-hud">
        <div class="ruler-hud-header">
          <span>${this.i18n.t('ruler.hud_title')} (${tasks.length}/10)</span>
          <button class="btn btn-xs btn-secondary" id="btn-toggle-hud">${this.hudCollapsed ? '+' : '−'}</button>
        </div>
        ${this.hudCollapsed ? '' : `
          <div class="ruler-hud-body">
            ${tasks.length === 0 && marches.length === 0 ? `<div style="color:#c8baa2">${this.i18n.t('ruler.idle')}</div>` : ''}
            ${tasks.map((t, idx) => {
              const phase = t.phase ?? (t.started_at > now ? 'queued' : (t.travel_until > now ? (t.task_type === 'expand_outpost' ? 'traveling' : 'active') : 'building'));
              const phaseLabel = phase === 'queued'
                ? this.i18n.t('ruler.phase_queued')
                : (phase === 'traveling'
                  ? this.i18n.t('ruler.phase_travel')
                  : (phase === 'building' ? this.i18n.t('ruler.phase_building') : this.i18n.t('ruler.phase_work')));
              const countdownTarget = phase === 'queued'
                ? t.started_at
                : (phase === 'traveling' ? t.travel_until : t.finish_at);
              const taskLabel = this.i18n.t(`ruler.task.${t.task_type}`, t.task_type);
              const qCoord = t.payload['q'];
              const rCoord = t.payload['r'];
              const coordTxt = qCoord !== undefined && rCoord !== undefined ? ` (${qCoord}, ${rCoord})` : '';
              return `
                <div class="ruler-task-row">
                  <div>
                    <div><strong>#${idx + 1} ${this.escape(taskLabel)}${coordTxt}</strong></div>
                    <div style="font-size:0.78rem;color:#d6c6a9">
                      ${this.escape(phaseLabel)}: <span data-countdown-until="${countdownTarget}">${this.formatDuration(countdownTarget - now)}</span>
                      ${phase === 'traveling' ? ` (Total: <span data-countdown-until="${t.finish_at}">${this.formatDuration(t.finish_at - now)}</span>)` : ''}
                    </div>
                  </div>
                  <button class="btn btn-xs btn-danger btn-cancel-rtask" data-tid="${t.id}">${this.i18n.t('ruler.cancel')}</button>
                </div>
              `;
            }).join('')}
            ${marches.map((m) => `
              <div class="ruler-task-row">
                <div>
                  <div><strong>${this.i18n.t('ruler.task.attack')} -> ${this.escape(m.target_username || '?')}</strong> (${m.target_q ?? '?'}, ${m.target_r ?? '?'})</div>
                  <div style="font-size:0.78rem;color:#d6c6a9">
                    <span data-countdown-until="${m.arrive_at}">${this.formatDuration(m.arrive_at - now)}</span>
                  </div>
                </div>
                <button class="btn btn-xs btn-danger btn-cancel-march" data-mid="${m.id}">${this.i18n.t('ruler.cancel')}</button>
              </div>
            `).join('')}
          </div>
        `}
      </aside>
    `;

    host.querySelector('#btn-toggle-hud')?.addEventListener('click', () => {
      this.hudCollapsed = !this.hudCollapsed;
      this.renderRulerHud(host);
    });

    host.querySelectorAll<HTMLButtonElement>('.btn-cancel-rtask').forEach((btn) => {
      btn.addEventListener('click', () => {
        const id = Number(btn.dataset.tid);
        void this.runAction(() => this.api.request('POST', `/ruler/activity/${id}/cancel`), this.i18n.t('ruler.cancel'));
      });
    });

    host.querySelectorAll<HTMLButtonElement>('.btn-cancel-march').forEach((btn) => {
      btn.addEventListener('click', () => {
        const id = Number(btn.dataset.mid);
        void this.runAction(() => this.api.request('POST', `/military/marches/${id}/cancel`), this.i18n.t('ruler.cancel'));
      });
    });
  }

  private async renderMapTab(container: HTMLElement): Promise<void> {
    const cap = this.session!.settlements[0];
    const capQ = cap?.mpti_q ?? 100;
    const capR = cap?.mpti_r ?? 100;
    const rulerPos = this.session!.ruler_position ?? null;
    const expDur = this.session!.next_expansion_durations;

    container.innerHTML = `
      <div class="panel" style="margin-bottom:0.5rem">
        <div class="panel-header">
          <h3>${this.i18n.t('map.title')}</h3>
          <div style="display:flex;gap:0.4rem;flex-wrap:wrap">
            <button class="btn btn-secondary" id="map-center-cap">${this.i18n.t('map.center_capital')} (${capQ}, ${capR})</button>
            ${rulerPos ? `<button class="btn btn-secondary" id="map-center-ruler">${this.i18n.t('map.center_ruler')} (${rulerPos.q}, ${rulerPos.r})</button>` : ''}
            <button class="btn btn-secondary" id="map-zoom-in">+ Zoom</button>
            <button class="btn btn-secondary" id="map-zoom-out">- Zoom</button>
          </div>
        </div>
        <p style="font-size:0.84rem;color:var(--text-muted);margin:0 0 0.5rem">${this.i18n.t('map.stealth_notice')} ${this.i18n.t('map.adjacent_only_notice')}</p>
        <div id="map-canvas-host"></div>
        <div id="tile-inspector" style="margin-top:0.75rem;padding-top:0.65rem;border-top:1px solid var(--border-stone)">
          ${this.i18n.t('map.click_hint')}
        </div>
      </div>
    `;

    const host = container.querySelector('#map-canvas-host') as HTMLElement;
    const inspector = container.querySelector('#tile-inspector') as HTMLElement;

    const loadRegion = async (cq: number, cr: number, recenter: boolean): Promise<void> => {
      const res = await this.api.request<{ tiles: HexTile[] }>('GET', `/map/viewport?min_q=${cq - 26}&max_q=${cq + 26}&min_r=${cr - 18}&max_r=${cr + 18}`);
      mapCanvas.setTiles(res.tiles, recenter ? cq : undefined, recenter ? cr : undefined);
      mapCanvas.setRulerPosition(this.session?.ruler_position ?? null);
    };

    const mapCanvas = new HexMapCanvas(
      host,
      (tile) => {
        const terrainLabel = this.i18n.t(`terrain.${tile.terrain}`, tile.terrain);
        const oreLabel = tile.ore_type ? this.i18n.t(`resource.${tile.ore_type}`, tile.ore_type) : null;
        const buildDurTxt = expDur ? this.formatDuration(expDur.build_seconds) : '4h 00m';

        inspector.innerHTML = `
          <div>
            <strong>Hex (${tile.q}, ${tile.r})</strong> — <em>${this.escape(terrainLabel)}</em>
            | Fertility: ${tile.fertility} | Forest: ${tile.forest_density} | Water: ${tile.water_access}
            ${tile.has_river ? ' | <strong>River</strong>' : ''}
            ${tile.is_coastal ? ' | <strong>Coast</strong>' : ''}
            ${oreLabel ? ` | Ore: <strong>${this.escape(oreLabel)}</strong> (${tile.ore_richness})` : ''}
            | Owner: <strong>${tile.owner_username ? this.escape(tile.owner_username) : '—'}</strong> (${this.escape(tile.tile_role)})
          </div>
          ${tile.can_claim_adjacent ? `
            <div style="margin-top:0.65rem;display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap">
              <button class="btn" id="btn-claim-tile">${this.i18n.t('map.claim_outpost')}</button>
              <span style="font-size:0.84rem;color:var(--text-muted)">${this.i18n.t('map.expansion_time_info')}: ${buildDurTxt}</span>
            </div>
          ` : (tile.owner_user_id === null && tile.terrain !== 'sea' && tile.terrain !== 'border_mountain'
            ? `<p style="margin:0.5rem 0 0;font-size:0.84rem;color:var(--accent-crimson)">${this.i18n.t('map.adjacent_only_notice')}</p>`
            : '')}
        `;
        inspector.querySelector('#btn-claim-tile')?.addEventListener('click', () => {
          void this.runAction(
            () => this.api.request('POST', '/map/claim', { tile_id: tile.id, role: 'outpost' }),
            this.i18n.t('ruler.task.expand_outpost'),
          );
        });
      },
      (cq, cr) => {
        void loadRegion(cq, cr, false);
      },
      {
        rulerLabel: (): string => this.i18n.t('ruler.marker', 'Ruler'),
        formatOwnerTooltip: (tile: HexTile): string => {
          const avatarUrl = tile.owner_avatar_media_id ? `/api/media/${tile.owner_avatar_media_id}` : '/icon.svg';
          const roleKey = tile.is_capital ? 'map.tooltip_role_capital' : (tile.tile_role === 'city' ? 'map.tooltip_role_city' : 'map.tooltip_role_outpost');
          const rankLabel = tile.owner_rank ? this.i18n.t(`rank.${tile.owner_rank}`, tile.owner_rank) : '';
          const tag = tile.owner_faction_tag ? `[${this.escape(tile.owner_faction_tag)}] ` : '';
          return `
            <div class="map-tooltip-head">
              <img class="map-tooltip-avatar" src="${avatarUrl}" alt="" />
              <div>
                <div style="font-weight:700;color:#f3d792">${tag}${this.escape(tile.owner_username || '')}</div>
                <div style="font-size:0.76rem;color:#d6c6a9">${this.escape(rankLabel)} · ${this.i18n.t(roleKey)}</div>
              </div>
            </div>
            <div>${this.i18n.t('map.tooltip_points')}: <strong>${tile.owner_score ?? 0}</strong></div>
            <div>${this.i18n.t('map.tooltip_home')}: <strong>(${tile.owner_capital_q ?? tile.q}, ${tile.owner_capital_r ?? tile.r})</strong></div>
          `;
        },
      },
    );

    this.activeMapCanvas = mapCanvas;

    container.querySelector('#map-zoom-in')?.addEventListener('click', () => mapCanvas.adjustZoom(0.22));
    container.querySelector('#map-zoom-out')?.addEventListener('click', () => mapCanvas.adjustZoom(-0.22));
    container.querySelector('#map-center-cap')?.addEventListener('click', () => void loadRegion(capQ, capR, true));
    container.querySelector('#map-center-ruler')?.addEventListener('click', () => {
      const rp = this.session?.ruler_position;
      if (rp) {
        void loadRegion(rp.q, rp.r, true);
      }
    });

    await loadRegion(capQ, capR, true);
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
            <label>Unit</label>
            <select id="mil-unit">${Object.keys(troops).map((k) => `<option value="${k}">${this.escape(this.i18n.t(`troop.${k}`, k))}</option>`).join('')}</select>
          </div>
          <div class="field">
            <label>Count</label>
            <input id="mil-count" type="number" min="1" value="10" class="input" />
          </div>
          <button class="btn" id="btn-train">${this.i18n.t('military.barracks')}</button>
          <h4 style="margin-top:1rem">Active Army</h4>
          <ul>${s.troops.map((t) => `<li>${this.escape(this.i18n.t(`troop.${t.strp_unit_key}`, t.strp_unit_key))}: ${t.strp_available} (${t.strp_garrisoned} garrisoned)</li>`).join('') || '<li>—</li>'}</ul>
          <h4>${this.i18n.t('military.infirmary')}</h4>
          <ul>${s.infirmary.map((i) => `<li>${this.escape(this.i18n.t(`troop.${i.trinf_unit_key}`, i.trinf_unit_key))} x${i.trinf_count} — <span data-countdown-until="${i.trinf_recover_at}"></span></li>`).join('') || '<li>—</li>'}</ul>
        </div>
        <div class="panel">
          <h3>${this.i18n.t('military.defenses')}</h3>
          <div class="field">
            <label>Defense</label>
            <select id="def-key">${Object.keys(defenses).map((k) => `<option value="${k}">${this.escape(this.i18n.t(`defense.${k}`, k))}</option>`).join('')}</select>
          </div>
          <div class="field">
            <label>Target Tile ID (${s.tile_id})</label>
            <input id="def-tile" type="number" value="${s.tile_id}" class="input" />
          </div>
          <button class="btn" id="btn-build-def">${this.i18n.t('settlement.upgrade')}</button>
          <hr style="margin:1.2rem 0;border:none;border-top:1px solid var(--border-stone)" />
          <h3>${this.i18n.t('military.attack')}</h3>
          <div class="field">
            <label>Target Tile ID</label>
            <input id="att-tile" type="number" class="input" />
          </div>
          <div class="field">
            <label>Unit &amp; Count</label>
            <div style="display:flex;gap:0.5rem">
              <select id="att-unit">${Object.keys(troops).map((k) => `<option value="${k}">${this.escape(this.i18n.t(`troop.${k}`, k))}</option>`).join('')}</select>
              <input id="att-count" type="number" min="1" value="5" class="input" />
            </div>
          </div>
          <button class="btn btn-danger" id="btn-dispatch-att">${this.i18n.t('military.attack')}</button>
        </div>
      </div>
      <div class="panel">
        <h3>${this.i18n.t('military.reports')}</h3>
        ${reportsRes.reports.length === 0 ? '<p style="color:var(--text-muted)">—</p>' : `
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
      void this.runAction(() => this.api.request('POST', '/military/train', { settlement_id: s.id, unit_key, count }), `+${count} ${this.i18n.t(`troop.${unit_key}`, unit_key)}`);
    });

    container.querySelector('#btn-build-def')?.addEventListener('click', () => {
      const defense_key = (document.getElementById('def-key') as HTMLSelectElement).value;
      const tile_id = Number((document.getElementById('def-tile') as HTMLInputElement).value);
      void this.runAction(() => this.api.request('POST', '/military/defense', { settlement_id: s.id, tile_id, defense_key }), this.i18n.t(`defense.${defense_key}`, defense_key));
    });

    container.querySelector('#btn-dispatch-att')?.addEventListener('click', () => {
      const target_tile_id = Number((document.getElementById('att-tile') as HTMLInputElement).value);
      const u = (document.getElementById('att-unit') as HTMLSelectElement).value;
      const c = Number((document.getElementById('att-count') as HTMLInputElement).value);
      void this.runAction(() => this.api.request('POST', '/military/attack', { settlement_id: s.id, target_tile_id, units: { [u]: c } }), this.i18n.t('military.attack'));
    });
  }

  private async renderMarketTab(container: HTMLElement): Promise<void> {
    const s = this.settlement!;
    const res = await this.api.request<{ offers: Array<Record<string, unknown>> }>('GET', '/market/offers');

    container.innerHTML = `
      <div class="grid-2">
        <div class="panel">
          <h3>${this.i18n.t('market.offers')}</h3>
          <div class="field"><label>Resource</label><input id="mk-res" value="grain" class="input" /></div>
          <div class="field"><label>Quantity</label><input id="mk-qty" type="number" value="50" class="input" /></div>
          <div class="field"><label>Unit Price (Gold, +/- 30%)</label><input id="mk-price" type="number" step="0.5" value="4" class="input" /></div>
          <div class="field">
            <label>Offer Type</label>
            <select id="mk-type"><option value="trade">Standard Trade</option><option value="sparsocken">${this.i18n.t('market.sparsocken')}</option></select>
          </div>
          <button class="btn" id="btn-create-offer">Post Offer</button>
        </div>
        <div class="panel">
          <h3>${this.i18n.t('market.offline_trader')}</h3>
          <div class="field"><label>Offline Player User ID</label><input id="tr-uid" type="number" class="input" /></div>
          <button class="btn" id="btn-send-trader">${this.i18n.t('market.offline_trader')}</button>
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
                <td>${this.escape(this.i18n.t(`resource.${String(o['mkof_resource_key'])}`, String(o['mkof_resource_key'])))}</td>
                <td>${(Number(o['mkof_quantity']) / 1000).toFixed(1)}</td>
                <td>${(Number(o['mkof_unit_price_gold']) / 1000).toFixed(2)}</td>
                <td>
                  ${o['mkof_offer_type'] === 'trade'
                    ? `<button class="btn btn-buy-offer" data-oid="${o['mkof_id']}">Buy</button>`
                    : `<button class="btn btn-secondary btn-park-spar" data-oid="${o['mkof_id']}">Park Gold</button>
                       <button class="btn btn-reclaim-spar" data-oid="${o['mkof_id']}">Reclaim</button>`}
                </td>
              </tr>
            `).join('') || '<tr><td colspan="6">—</td></tr>'}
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
      }), 'Offer posted.');
    });

    container.querySelector('#btn-send-trader')?.addEventListener('click', () => {
      const target_user_id = Number((document.getElementById('tr-uid') as HTMLInputElement).value);
      void this.runAction(() => this.api.request('POST', '/traders/offline', { settlement_id: s.id, target_user_id }), 'Offline trader returned!');
    });

    container.querySelectorAll<HTMLButtonElement>('.btn-buy-offer').forEach((b) => {
      b.addEventListener('click', () => void this.runAction(() => this.api.request('POST', '/market/accept', { settlement_id: s.id, offer_id: Number(b.dataset.oid) }), 'Trade completed.'));
    });
    container.querySelectorAll<HTMLButtonElement>('.btn-park-spar').forEach((b) => {
      b.addEventListener('click', () => void this.runAction(() => this.api.request('POST', '/market/sparsocken/park', { settlement_id: s.id, offer_id: Number(b.dataset.oid) }), 'Gold parked.'));
    });
    container.querySelectorAll<HTMLButtonElement>('.btn-reclaim-spar').forEach((b) => {
      b.addEventListener('click', () => void this.runAction(() => this.api.request('POST', '/market/sparsocken/reclaim', { settlement_id: s.id, offer_id: Number(b.dataset.oid) }), 'Gold reclaimed.'));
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
          <button class="btn" id="btn-propose-fac">${this.i18n.t('faction.propose')}</button>
          <div style="margin-top:1rem;display:flex;gap:0.5rem;flex-wrap:wrap">
            <button class="btn btn-danger" id="btn-leave-fac">${this.i18n.t('faction.leave')}</button>
            <button class="btn btn-secondary" id="btn-dissolve-fac">${this.i18n.t('faction.vote_dissolve')}</button>
          </div>
        </div>
        <div class="panel">
          <h3>${this.i18n.t('nav.factions')}</h3>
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
              `).join('') || '<tr><td colspan="5">—</td></tr>'}
            </tbody>
          </table>
        </div>
      </div>
    `;

    container.querySelector('#btn-propose-fac')?.addEventListener('click', () => {
      void this.runAction(() => this.api.request('POST', '/factions', {
        name: (document.getElementById('fac-name') as HTMLInputElement).value,
        tag: (document.getElementById('fac-tag') as HTMLInputElement).value,
      }), 'Faction proposed.');
    });
    container.querySelector('#btn-leave-fac')?.addEventListener('click', () => void this.runAction(() => this.api.request('POST', '/factions/leave'), 'Left faction.'));
    container.querySelector('#btn-dissolve-fac')?.addEventListener('click', () => void this.runAction(() => this.api.request('POST', '/factions/vote-dissolve'), 'Vote recorded.'));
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
          <h3>${this.i18n.t('nav.quests')}</h3>
          ${Object.entries(techs).map(([tk, def]) => `
            <div style="display:flex;justify-content:space-between;align-items:center;padding:0.45rem 0;border-bottom:1px solid var(--border-stone)">
              <span><strong>${this.escape(this.i18n.t(`research.${tk}`, String(def['name'] || tk)))}</strong></span>
              <button class="btn btn-start-tech" data-tk="${tk}">${this.i18n.t('settlement.upgrade')}</button>
            </div>
          `).join('')}
        </div>
        <div class="panel">
          <h3>${this.i18n.t('ruler.hud_title')}</h3>
          <div style="display:flex;gap:0.5rem;flex-wrap:wrap;margin-bottom:1rem">
            <button class="btn btn-secondary" id="act-smith">${this.i18n.t('ruler.task.visit_legendary_smith')} (10m)</button>
            <button class="btn btn-secondary" id="act-church">${this.i18n.t('ruler.task.visit_church')} (15m)</button>
            <button class="btn btn-secondary" id="act-dipl">${this.i18n.t('ruler.task.diplomacy_mission')} (20m)</button>
          </div>
          ${qRes.quests.map((q) => `
            <div style="border:1px solid var(--border-stone);padding:0.7rem;border-radius:5px;margin-bottom:0.6rem">
              <strong>${this.escape(String(q['qdef_title_key']))}</strong>
              <div style="margin-top:0.4rem"><button class="btn btn-adv-quest" data-qid="${q['qdef_id']}">Advance Quest Step</button></div>
            </div>
          `).join('') || '<p>—</p>'}
        </div>
      </div>
    `;

    container.querySelectorAll<HTMLButtonElement>('.btn-start-tech').forEach((b) => {
      b.addEventListener('click', () => void this.runAction(() => this.api.request('POST', '/research/start', { settlement_id: s.id, tech_key: b.dataset.tk }), 'Research started!'));
    });
    container.querySelector('#act-smith')?.addEventListener('click', () => void this.runAction(() => this.api.request('POST', '/ruler/activity', { activity: 'visit_legendary_smith' }), this.i18n.t('ruler.task.visit_legendary_smith')));
    container.querySelector('#act-church')?.addEventListener('click', () => void this.runAction(() => this.api.request('POST', '/ruler/activity', { activity: 'visit_church' }), this.i18n.t('ruler.task.visit_church')));
    container.querySelector('#act-dipl')?.addEventListener('click', () => void this.runAction(() => this.api.request('POST', '/ruler/activity', { activity: 'diplomacy_mission' }), this.i18n.t('ruler.task.diplomacy_mission')));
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
          <h3>${this.i18n.t('nav.messages')}</h3>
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
              `).join('') || '<tr><td colspan="4">—</td></tr>'}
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
      }, this.i18n.t('messages.claim_reward'));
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
        <h3>${this.i18n.t('nav.rankings')}</h3>
        <table>
          <thead><tr><th>#</th><th>Ruler</th><th>Rank</th><th>Score</th><th>Economy</th><th>Military</th><th>Tiles</th><th>Population</th></tr></thead>
          <tbody>
            ${res.rankings.map((r) => `
              <tr>
                <td>${r['rksn_rank_position']}</td>
                <td>${this.escape(String(r['usac_username']))}</td>
                <td>${this.escape(this.i18n.t(`rank.${String(r['uspr_rank_key'])}`, String(r['uspr_rank_key'])))}</td>
                <td><strong>${r['rksn_total_score']}</strong></td>
                <td>${r['rksn_economy_score']}</td>
                <td>${r['rksn_military_score']}</td>
                <td>${r['rksn_territory_count']}</td>
                <td>${r['rksn_population']}</td>
              </tr>
            `).join('') || '<tr><td colspan="8">—</td></tr>'}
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
          <button class="btn" id="btn-upload-avatar" style="margin-top:0.65rem">${this.i18n.t('profile.avatar_upload')}</button>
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

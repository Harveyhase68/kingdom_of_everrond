var g=Object.defineProperty;var f=(h,t,s)=>t in h?g(h,t,{enumerable:!0,configurable:!0,writable:!0,value:s}):h[t]=s;var c=(h,t,s)=>f(h,typeof t!="symbol"?t+"":t,s);(function(){const t=document.createElement("link").relList;if(t&&t.supports&&t.supports("modulepreload"))return;for(const n of document.querySelectorAll('link[rel="modulepreload"]'))i(n);new MutationObserver(n=>{for(const r of n)if(r.type==="childList")for(const e of r.addedNodes)e.tagName==="LINK"&&e.rel==="modulepreload"&&i(e)}).observe(document,{childList:!0,subtree:!0});function s(n){const r={};return n.integrity&&(r.integrity=n.integrity),n.referrerPolicy&&(r.referrerPolicy=n.referrerPolicy),n.crossOrigin==="use-credentials"?r.credentials="include":n.crossOrigin==="anonymous"?r.credentials="omit":r.credentials="same-origin",r}function i(n){if(n.ep)return;n.ep=!0;const r=s(n);fetch(n.href,r)}})();class y{constructor(){c(this,"token");this.token=localStorage.getItem("everrond_token")}setToken(t){this.token=t,t?localStorage.setItem("everrond_token",t):localStorage.removeItem("everrond_token")}hasToken(){return this.token!==null&&this.token.length>0}async request(t,s,i){var o;const n={Accept:"application/json"};this.token&&(n.Authorization=`Bearer ${this.token}`),i!==void 0&&(n["Content-Type"]="application/json");const r=await fetch(`/api${s}`,{method:t,headers:n,body:i!==void 0?JSON.stringify(i):void 0}),e=await r.json();if(!r.ok||!e.ok)throw new Error(((o=e.error)==null?void 0:o.message)||`HTTP ${r.status}`);return e.data??{}}async uploadMedia(t,s){var o;const i=new FormData;i.append("file",t),i.append("category",s);const n={};this.token&&(n.Authorization=`Bearer ${this.token}`);const r=await fetch("/api/media/upload",{method:"POST",headers:n,body:i}),e=await r.json();if(!r.ok||!e.ok||!e.data)throw new Error(((o=e.error)==null?void 0:o.message)||"Upload failed");return e.data}}class ${constructor(t){c(this,"locale");c(this,"dict",{});this.api=t,this.locale=localStorage.getItem("everrond_locale")||"en"}currentLocale(){return this.locale}async load(t){const s=(t||this.locale||"en").toLowerCase();this.locale=s,localStorage.setItem("everrond_locale",s);try{const i=await this.api.request("GET",`/locales/${encodeURIComponent(s)}`);this.dict=i.messages||{}}catch{this.dict={}}}t(t,s){return this.dict[t]||s||t}}const k={sea:"#35607c",plains:"#9bb36b",forest:"#4f7a46",hills:"#a69668",mountain:"#7c7872",border_mountain:"#433f3b"};class _{constructor(t,s,i){c(this,"canvas");c(this,"ctx");c(this,"tiles",[]);c(this,"selected",null);c(this,"offsetX",0);c(this,"offsetY",0);c(this,"zoom",1);c(this,"hexRadius",22);c(this,"dragging",!1);c(this,"lastX",0);c(this,"lastY",0);c(this,"movedDistance",0);this.onSelectTile=s,this.onViewportPan=i,this.canvas=document.createElement("canvas"),this.canvas.className="hex-map-canvas",this.canvas.width=Math.max(640,t.clientWidth||800),this.canvas.height=460,t.appendChild(this.canvas);const n=this.canvas.getContext("2d");if(!n)throw new Error("2D Canvas context unavailable");this.ctx=n,this.bindEvents()}setTiles(t,s,i){if(this.tiles=t,s!==void 0&&i!==void 0){const{x:n,y:r}=this.axialToPixel(s,i,this.hexRadius*this.zoom);this.offsetX=this.canvas.width/2-n,this.offsetY=this.canvas.height/2-r}this.render()}adjustZoom(t){this.zoom=Math.max(.55,Math.min(2.4,this.zoom+t)),this.render()}render(){const t=this.ctx;t.clearRect(0,0,this.canvas.width,this.canvas.height),t.fillStyle="#243c4d",t.fillRect(0,0,this.canvas.width,this.canvas.height);const s=this.hexRadius*this.zoom;for(const i of this.tiles){const{x:n,y:r}=this.axialToPixel(i.q,i.r,s),e=n+this.offsetX,o=r+this.offsetY;e<-s*2||e>this.canvas.width+s*2||o<-s*2||o>this.canvas.height+s*2||this.drawHex(e,o,s,k[i.terrain]||"#8b8378",i)}}drawHex(t,s,i,n,r){const e=this.ctx;e.beginPath();for(let o=0;o<6;o++){const l=Math.PI/180*(60*o-30),a=t+i*Math.cos(l),d=s+i*Math.sin(l);o===0?e.moveTo(a,d):e.lineTo(a,d)}e.closePath(),e.fillStyle=n,e.fill(),r.has_river&&(e.strokeStyle="#5da9d6",e.lineWidth=Math.max(2,i*.16),e.beginPath(),e.moveTo(t,s-i*.72),e.lineTo(t,s+i*.72),e.stroke()),r.owner_user_id!==null?(e.strokeStyle=r.is_own?"#f4d35e":"#c94a38",e.lineWidth=r.is_own?2.4:2):(e.strokeStyle="rgba(32, 24, 16, 0.28)",e.lineWidth=1),e.stroke(),this.selected&&this.selected.id===r.id&&(e.strokeStyle="#ffffff",e.lineWidth=3,e.stroke()),r.tile_role==="city"?(e.fillStyle=r.is_own?"#f4d35e":"#f2ded8",e.strokeStyle="#241b12",e.lineWidth=1.5,e.fillRect(t-i*.35,s-i*.3,i*.7,i*.6),e.strokeRect(t-i*.35,s-i*.3,i*.7,i*.6)):r.tile_role==="outpost"&&(e.fillStyle=r.is_own?"#f4d35e":"#e07a5f",e.beginPath(),e.arc(t,s,i*.26,0,Math.PI*2),e.fill())}axialToPixel(t,s,i){const n=i*Math.sqrt(3)*(t+s/2),r=i*(3/2)*s;return{x:n,y:r}}bindEvents(){this.canvas.addEventListener("mousedown",t=>{this.dragging=!0,this.lastX=t.clientX,this.lastY=t.clientY,this.movedDistance=0}),window.addEventListener("mousemove",t=>{if(!this.dragging)return;const s=t.clientX-this.lastX,i=t.clientY-this.lastY;this.lastX=t.clientX,this.lastY=t.clientY,this.offsetX+=s,this.offsetY+=i,this.movedDistance+=Math.hypot(s,i),this.render()}),window.addEventListener("mouseup",()=>{if(this.dragging&&(this.dragging=!1,this.movedDistance>60)){const t=this.pickCenterCoord();t&&this.onViewportPan(t.q,t.r)}}),this.canvas.addEventListener("wheel",t=>{t.preventDefault(),this.adjustZoom(t.deltaY<0?.14:-.14)},{passive:!1}),this.canvas.addEventListener("click",t=>{if(this.movedDistance>8)return;const s=this.canvas.getBoundingClientRect(),i=t.clientX-s.left,n=t.clientY-s.top,r=this.hexRadius*this.zoom;let e=null,o=r*1.1;for(const l of this.tiles){const{x:a,y:d}=this.axialToPixel(l.q,l.r,r),u=Math.hypot(i-(a+this.offsetX),n-(d+this.offsetY));u<o&&(o=u,e=l)}e&&(this.selected=e,this.render(),this.onSelectTile(e))})}pickCenterCoord(){const t=this.hexRadius*this.zoom,s=this.canvas.width/2,i=this.canvas.height/2;let n=null,r=1/0;for(const e of this.tiles){const{x:o,y:l}=this.axialToPixel(e.q,e.r,t),a=Math.hypot(s-(o+this.offsetX),i-(l+this.offsetY));a<r&&(r=a,n=e)}return n?{q:n.q,r:n.r}:null}}class S{constructor(t){c(this,"api",new y);c(this,"i18n",new $(this.api));c(this,"root");c(this,"session",null);c(this,"settlement",null);c(this,"rules",{});c(this,"activeTab","settlement");c(this,"authMode","login");c(this,"selectedMessage",null);c(this,"showOriginalMessage",!1);this.root=t}async boot(){"serviceWorker"in navigator&&navigator.serviceWorker.register("/sw.js").catch(()=>{}),await this.i18n.load();try{this.rules=await this.api.request("GET","/rules")}catch{this.rules={}}if(this.api.hasToken())try{await this.refreshSession()}catch{this.api.setToken(null)}this.render()}async refreshSession(){this.session=await this.api.request("GET","/auth/me");const t=this.session.settlements[0];t&&(this.settlement=await this.api.request("GET",`/settlements/${t.setl_id}`))}toast(t,s=!1){const i=document.querySelector(".toast");i&&i.remove();const n=document.createElement("div");n.className=`toast${s?" error":""}`,n.textContent=t,document.body.appendChild(n),window.setTimeout(()=>n.remove(),4200)}render(){var r;if(!this.session||!this.settlement){this.renderAuth();return}const t=this.settlement,s=this.session.profile,i=t.world_clock;this.root.innerHTML=`
      <header class="topbar">
        <div>
          <h1 class="brand-title">${this.i18n.t("app.title")}</h1>
        </div>
        <div class="world-status">
          <span class="status-chip">${this.escape(this.session.username)} (${this.escape(s.uspr_rank_key)})</span>
          <span class="status-chip">Season: ${this.escape(i.season)} | Weather: ${this.escape(i.weather)}</span>
          <span class="status-chip">${this.i18n.t("settlement.pocket_gold")}: <strong>${t.gold_pocket.toFixed(1)}</strong></span>
          <span class="status-chip">${this.i18n.t("settlement.vault_gold")}: <strong>${t.gold_vault.toFixed(1)}</strong></span>
          <span class="status-chip">${this.i18n.t("settlement.tick_bank")}: <strong>${s.uspr_tick_minutes}</strong></span>
          <button class="btn btn-secondary" id="btn-logout">${this.i18n.t("auth.logout")}</button>
        </div>
      </header>
      <nav class="nav-bar" id="main-nav">
        ${this.navButton("settlement","nav.settlement")}
        ${this.navButton("map","nav.map")}
        ${this.navButton("military","nav.military")}
        ${this.navButton("market","nav.market")}
        ${this.navButton("factions","nav.factions")}
        ${this.navButton("quests","nav.quests")}
        ${this.navButton("messages","nav.messages")}
        ${this.navButton("rankings","nav.rankings")}
        ${this.navButton("profile","nav.profile")}
      </nav>
      <section class="resource-strip">
        <span class="res-pill"><strong>${this.i18n.t("settlement.population")}:</strong> ${t.population.toFixed(0)}/${t.housing_capacity}</span>
        <span class="res-pill"><strong>${this.i18n.t("settlement.happiness")}:</strong> ${t.happiness}%</span>
        <span class="res-pill"><strong>${this.i18n.t("settlement.water")}:</strong> ${t.water_satisfaction}%</span>
        ${Object.entries(t.resources).map(([e,o])=>`
          <span class="res-pill${o.paused?" paused":""}" title="${o.paused?"Storage full - production paused":""}">
            <strong>${this.escape(e)}:</strong> ${o.amount.toFixed(0)}/${o.cap.toFixed(0)}
          </span>
        `).join("")}
      </section>
      <main class="main-container" id="tab-content"></main>
    `,(r=this.root.querySelector("#btn-logout"))==null||r.addEventListener("click",()=>{this.api.setToken(null),this.session=null,this.settlement=null,this.render()}),this.root.querySelectorAll("#main-nav .nav-btn").forEach(e=>{e.addEventListener("click",()=>{this.activeTab=e.dataset.tab,this.render()})});const n=this.root.querySelector("#tab-content");switch(this.activeTab){case"settlement":this.renderSettlementTab(n);break;case"map":this.renderMapTab(n);break;case"military":this.renderMilitaryTab(n);break;case"market":this.renderMarketTab(n);break;case"factions":this.renderFactionsTab(n);break;case"quests":this.renderQuestsTab(n);break;case"messages":this.renderMessagesTab(n);break;case"rankings":this.renderRankingsTab(n);break;case"profile":this.renderProfileTab(n);break}}renderAuth(){var t,s,i;this.root.innerHTML=`
      <header class="topbar">
        <h1 class="brand-title">${this.i18n.t("app.title")}</h1>
        <div>
          <select id="auth-lang" class="input" style="width:auto">
            <option value="en"${this.i18n.currentLocale()==="en"?" selected":""}>English</option>
            <option value="de"${this.i18n.currentLocale()==="de"?" selected":""}>Deutsch</option>
          </select>
        </div>
      </header>
      <div class="auth-wrapper">
        <div class="panel">
          <h2>${this.authMode==="login"?this.i18n.t("auth.login"):this.i18n.t("auth.register")}</h2>
          <p style="color:var(--text-muted)">${this.i18n.t("app.tagline")}</p>
          <form id="auth-form">
            <div class="field">
              <label for="f-user">${this.i18n.t("auth.username")}</label>
              <input id="f-user" class="input" required minlength="3" maxlength="32" />
            </div>
            <div class="field">
              <label for="f-pass">${this.i18n.t("auth.password")}</label>
              <input id="f-pass" type="password" class="input" required minlength="8" />
            </div>
            ${this.authMode==="register"?`
              <div class="field">
                <label for="f-email">${this.i18n.t("auth.email_optional")}</label>
                <input id="f-email" type="email" class="input" />
              </div>
              <div class="field">
                <label style="display:flex;gap:0.5rem;align-items:center">
                  <input id="f-multi" type="checkbox" />
                  <span>${this.i18n.t("auth.declare_multi")}</span>
                </label>
              </div>
            `:""}
            <div style="display:flex;gap:0.65rem;margin-top:1rem">
              <button class="btn" type="submit">${this.authMode==="login"?this.i18n.t("auth.login"):this.i18n.t("auth.register")}</button>
              <button class="btn btn-secondary" type="button" id="toggle-auth-mode">
                ${this.authMode==="login"?this.i18n.t("auth.register"):this.i18n.t("auth.login")}
              </button>
            </div>
          </form>
        </div>
      </div>
    `,(t=this.root.querySelector("#auth-lang"))==null||t.addEventListener("change",async n=>{const r=n.target.value;await this.i18n.load(r),this.render()}),(s=this.root.querySelector("#toggle-auth-mode"))==null||s.addEventListener("click",()=>{this.authMode=this.authMode==="login"?"register":"login",this.render()}),(i=this.root.querySelector("#auth-form"))==null||i.addEventListener("submit",async n=>{var o,l;n.preventDefault();const r=document.getElementById("f-user").value,e=document.getElementById("f-pass").value;try{if(this.authMode==="login"){const a=await this.api.request("POST","/auth/login",{username:r,password:e});this.api.setToken(a.token)}else{const a=((o=document.getElementById("f-email"))==null?void 0:o.value)||"",d=((l=document.getElementById("f-multi"))==null?void 0:l.checked)||!1,u=await this.api.request("POST","/auth/register",{username:r,password:e,email:a,declare_multi_account:d,locale:this.i18n.currentLocale()});if(u.multi_pending_approval){this.toast("Shared-IP account created! Verify your email and await GM approval.");return}this.api.setToken(u.token)}await this.refreshSession(),this.render()}catch(a){this.toast(a.message,!0)}})}renderSettlementTab(t){var n,r,e,o,l;const s=this.settlement,i=this.rules.buildings||{};t.innerHTML=`
      <div class="grid-2">
        <div class="panel">
          <div class="panel-header">
            <h3>${this.escape(s.name)} — Vault, Taxes &amp; Tick Bank</h3>
          </div>
          <div class="grid-2">
            <div>
              <div class="field">
                <label>${this.i18n.t("settlement.tax_rate")} (${s.tax_rate}%)</label>
                <div style="display:flex;gap:0.5rem">
                  <input id="tax-input" type="number" min="0" max="40" value="${s.tax_rate}" class="input" />
                  <button class="btn" id="btn-save-tax">Save</button>
                </div>
              </div>
              <div class="field">
                <label>Castle Vault (Pocket: ${s.gold_pocket.toFixed(1)} | Vault: ${s.gold_vault.toFixed(1)})</label>
                <div style="display:flex;gap:0.5rem">
                  <input id="vault-amt" type="number" min="1" value="50" class="input" />
                  <button class="btn" id="btn-vault-dep">${this.i18n.t("settlement.vault_deposit")}</button>
                  <button class="btn btn-secondary" id="btn-vault-wd">${this.i18n.t("settlement.vault_withdraw")}</button>
                </div>
              </div>
            </div>
            <div>
              <div class="field">
                <label>${this.i18n.t("settlement.tick_bank")}: ${this.session.profile.uspr_tick_minutes} min</label>
                <div style="display:flex;gap:0.5rem">
                  <input id="tick-mins" type="number" min="15" value="60" class="input" />
                  <button class="btn" id="btn-tick-prod">${this.i18n.t("settlement.spend_ticks_prod")}</button>
                  <button class="btn btn-secondary" id="btn-tick-build">${this.i18n.t("settlement.spend_ticks_build")}</button>
                </div>
              </div>
            </div>
          </div>
        </div>

        <div class="panel">
          <div class="panel-header">
            <h3>${this.i18n.t("settlement.build_queue")} (${s.building_queue.length}/10)</h3>
          </div>
          ${s.building_queue.length===0?'<p style="color:var(--text-muted)">Queue is empty.</p>':`
            <table>
              <thead><tr><th>Building</th><th>Level</th><th>Finishes</th><th></th></tr></thead>
              <tbody>
                ${s.building_queue.map(a=>`
                  <tr>
                    <td>${this.escape(a.bdqu_building_key)}</td>
                    <td>Lvl ${a.bdqu_target_level}</td>
                    <td>${new Date(a.bdqu_finish_at*1e3).toLocaleTimeString()}</td>
                    <td><button class="btn btn-danger btn-cancel-q" data-qid="${a.bdqu_id}">${this.i18n.t("settlement.cancel_refund")}</button></td>
                  </tr>
                `).join("")}
              </tbody>
            </table>
          `}
        </div>
      </div>

      <div class="panel">
        <div class="panel-header"><h3>Buildings (Unlimited Level Scaling)</h3></div>
        <div class="grid-3">
          ${Object.entries(i).map(([a,d])=>{const u=s.buildings[a]||{level:0,wage_percent:100,active_recipe:null,active_workers:0},p=!!d.is_extraction,v=d.recipes||null;return`
              <div style="border:1px solid var(--border-stone);border-radius:6px;padding:0.8rem;background:#fffdf8">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:0.45rem">
                  <strong>${this.escape(a)}</strong>
                  <span>Lvl ${u.level}</span>
                </div>
                ${p?`
                  <div class="field">
                    <label>${this.i18n.t("settlement.wage_slider")}: ${u.wage_percent}% (Workers: ${u.active_workers})</label>
                    <div style="display:flex;gap:0.4rem">
                      <input type="range" min="0" max="150" step="10" value="${u.wage_percent}" class="wage-range" data-bkey="${a}" style="flex:1" />
                      <button class="btn btn-secondary btn-set-wage" data-bkey="${a}">Set</button>
                    </div>
                  </div>
                `:""}
                ${v?`
                  <div class="field">
                    <label>${this.i18n.t("settlement.recipe")}</label>
                    <div style="display:flex;gap:0.4rem">
                      <select class="recipe-select" data-bkey="${a}">
                        ${Object.keys(v).map(m=>`<option value="${m}"${u.active_recipe===m?" selected":""}>${m}</option>`).join("")}
                      </select>
                      <button class="btn btn-secondary btn-set-recipe" data-bkey="${a}">Set</button>
                    </div>
                  </div>
                `:""}
                <button class="btn btn-upgrade" data-bkey="${a}" style="width:100%">${this.i18n.t("settlement.upgrade")} -> Lvl ${u.level+1}</button>
              </div>
            `}).join("")}
        </div>
      </div>
    `,(n=t.querySelector("#btn-save-tax"))==null||n.addEventListener("click",async()=>{const a=Number(document.getElementById("tax-input").value);await this.runAction(()=>this.api.request("POST",`/settlements/${s.id}/tax`,{tax_rate:a}),"Tax rate updated.")}),(r=t.querySelector("#btn-vault-dep"))==null||r.addEventListener("click",async()=>{const a=Number(document.getElementById("vault-amt").value);await this.runAction(()=>this.api.request("POST",`/settlements/${s.id}/vault/deposit`,{amount:a}),"Deposited into Castle Vault.")}),(e=t.querySelector("#btn-vault-wd"))==null||e.addEventListener("click",async()=>{const a=Number(document.getElementById("vault-amt").value);await this.runAction(()=>this.api.request("POST",`/settlements/${s.id}/vault/withdraw`,{amount:a}),"Withdrawn to pocket.")}),(o=t.querySelector("#btn-tick-prod"))==null||o.addEventListener("click",async()=>{const a=Number(document.getElementById("tick-mins").value);await this.runAction(()=>this.api.request("POST",`/settlements/${s.id}/ticks/spend`,{minutes:a,target:"production"}),"Production burst applied.")}),(l=t.querySelector("#btn-tick-build"))==null||l.addEventListener("click",async()=>{const a=Number(document.getElementById("tick-mins").value);await this.runAction(()=>this.api.request("POST",`/settlements/${s.id}/ticks/spend`,{minutes:a,target:"construction"}),"Construction queue accelerated.")}),t.querySelectorAll(".btn-upgrade").forEach(a=>{a.addEventListener("click",()=>{const d=a.dataset.bkey;this.runAction(()=>this.api.request("POST",`/settlements/${s.id}/buildings/upgrade`,{building_key:d}),`Queued ${d} upgrade.`)})}),t.querySelectorAll(".btn-cancel-q").forEach(a=>{a.addEventListener("click",()=>{const d=Number(a.dataset.qid);this.runAction(()=>this.api.request("DELETE",`/settlements/${s.id}/buildings/queue/${d}`),"Construction cancelled (60% refunded).")})}),t.querySelectorAll(".btn-set-wage").forEach(a=>{a.addEventListener("click",()=>{const d=a.dataset.bkey,u=t.querySelector(`.wage-range[data-bkey="${d}"]`),p=Number((u==null?void 0:u.value)||100);this.runAction(()=>this.api.request("POST",`/settlements/${s.id}/buildings/wage`,{building_key:d,wage_percent:p}),`Wage set to ${p}%.`)})}),t.querySelectorAll(".btn-set-recipe").forEach(a=>{a.addEventListener("click",()=>{const d=a.dataset.bkey,u=t.querySelector(`.recipe-select[data-bkey="${d}"]`),p=(u==null?void 0:u.value)||"";this.runAction(()=>this.api.request("POST",`/settlements/${s.id}/buildings/recipe`,{building_key:d,recipe_key:p}),`Recipe updated to ${p}.`)})})}async renderMapTab(t){var e,o;t.innerHTML=`
      <div class="panel">
        <div class="panel-header">
          <h3>Interactive Hex World Map (Pan &amp; Zoom)</h3>
          <div style="display:flex;gap:0.4rem">
            <button class="btn btn-secondary" id="map-zoom-in">+ Zoom</button>
            <button class="btn btn-secondary" id="map-zoom-out">- Zoom</button>
          </div>
        </div>
        <p style="font-size:0.86rem;color:var(--text-muted)">${this.i18n.t("map.stealth_notice")}</p>
        <div id="map-canvas-host"></div>
        <div id="tile-inspector" style="margin-top:0.9rem;padding-top:0.75rem;border-top:1px solid var(--border-stone)">
          Click any hex tile to inspect terrain, rivers, ore veins, or claim an adjacent outpost.
        </div>
      </div>
    `;const s=t.querySelector("#map-canvas-host"),i=t.querySelector("#tile-inspector"),n=async(l,a,d)=>{const u=await this.api.request("GET",`/map/viewport?min_q=${l-15}&max_q=${l+15}&min_r=${a-12}&max_r=${a+12}`);r.setTiles(u.tiles,d?l:void 0,d?a:void 0)},r=new _(s,l=>{var a;i.innerHTML=`
          <strong>Hex (${l.q}, ${l.r})</strong> — Terrain: <em>${this.escape(l.terrain)}</em>
          | Fertility: ${l.fertility} | Forest: ${l.forest_density} | Water: ${l.water_access}
          ${l.has_river?"| <strong>River</strong>":""}
          ${l.is_coastal?"| <strong>Coast</strong>":""}
          ${l.ore_type?`| Ore: <strong>${this.escape(l.ore_type)}</strong> (${l.ore_richness})`:""}
          | Owner: <strong>${l.owner_username?this.escape(l.owner_username):"Unclaimed"}</strong> (${this.escape(l.tile_role)})
          ${l.owner_user_id===null&&l.terrain!=="sea"&&l.terrain!=="border_mountain"?`<div style="margin-top:0.5rem"><button class="btn" id="btn-claim-tile">${this.i18n.t("map.claim_outpost")}</button></div>`:""}
        `,(a=i.querySelector("#btn-claim-tile"))==null||a.addEventListener("click",()=>{this.runAction(()=>this.api.request("POST","/map/claim",{tile_id:l.id,role:"outpost"}),"Adjacent outpost claimed!")})},(l,a)=>{n(l,a,!1)});(e=t.querySelector("#map-zoom-in"))==null||e.addEventListener("click",()=>r.adjustZoom(.2)),(o=t.querySelector("#map-zoom-out"))==null||o.addEventListener("click",()=>r.adjustZoom(-.2)),await n(100,100,!0)}async renderMilitaryTab(t){var e,o,l;const s=this.settlement,i=this.rules.troops||{},n=this.rules.defenses||{},r=await this.api.request("GET","/military/reports");t.innerHTML=`
      <div class="grid-2">
        <div class="panel">
          <h3>${this.i18n.t("military.barracks")}</h3>
          <div class="field">
            <label>Unit Type</label>
            <select id="mil-unit">${Object.keys(i).map(a=>`<option value="${a}">${a}</option>`).join("")}</select>
          </div>
          <div class="field">
            <label>Count</label>
            <input id="mil-count" type="number" min="1" value="10" class="input" />
          </div>
          <button class="btn" id="btn-train">Recruit Troops</button>
          <h4 style="margin-top:1rem">Active Army</h4>
          <ul>${s.troops.map(a=>`<li>${this.escape(a.strp_unit_key)}: ${a.strp_available} available (${a.strp_garrisoned} garrisoned)</li>`).join("")||"<li>No troops trained yet.</li>"}</ul>
          <h4>${this.i18n.t("military.infirmary")}</h4>
          <ul>${s.infirmary.map(a=>`<li>${this.escape(a.trinf_unit_key)} x${a.trinf_count} — returns ${new Date(a.trinf_recover_at*1e3).toLocaleString()}</li>`).join("")||"<li>No wounded troops.</li>"}</ul>
        </div>
        <div class="panel">
          <h3>${this.i18n.t("military.defenses")}</h3>
          <div class="field">
            <label>Defense Structure</label>
            <select id="def-key">${Object.keys(n).map(a=>`<option value="${a}">${a}</option>`).join("")}</select>
          </div>
          <div class="field">
            <label>Target Tile ID (default: your capital tile ${s.tile_id})</label>
            <input id="def-tile" type="number" value="${s.tile_id}" class="input" />
          </div>
          <button class="btn" id="btn-build-def">Build / Upgrade Defense</button>
          <hr style="margin:1.2rem 0;border:none;border-top:1px solid var(--border-stone)" />
          <h3>${this.i18n.t("military.attack")}</h3>
          <div class="field">
            <label>Target Tile ID</label>
            <input id="att-tile" type="number" class="input" />
          </div>
          <div class="field">
            <label>Unit &amp; Count</label>
            <div style="display:flex;gap:0.5rem">
              <select id="att-unit">${Object.keys(i).map(a=>`<option value="${a}">${a}</option>`).join("")}</select>
              <input id="att-count" type="number" min="1" value="5" class="input" />
            </div>
          </div>
          <button class="btn btn-danger" id="btn-dispatch-att">Send Attack March</button>
        </div>
      </div>
      <div class="panel">
        <h3>${this.i18n.t("military.reports")}</h3>
        ${r.reports.length===0?'<p style="color:var(--text-muted)">No battle reports yet.</p>':`
          <table><thead><tr><th>Winner</th><th>Looted Pocket Gold</th><th>Outpost Captured</th><th>Date</th></tr></thead>
          <tbody>${r.reports.map(a=>`
            <tr>
              <td>${this.escape(String(a.btlr_winner))}</td>
              <td>${(Number(a.btlr_looted_gold)/1e3).toFixed(1)}</td>
              <td>${Number(a.btlr_outpost_captured)===1?"Yes":"No"}</td>
              <td>${new Date(Number(a.btlr_occurred_at)*1e3).toLocaleString()}</td>
            </tr>
          `).join("")}</tbody></table>
        `}
      </div>
    `,(e=t.querySelector("#btn-train"))==null||e.addEventListener("click",()=>{const a=document.getElementById("mil-unit").value,d=Number(document.getElementById("mil-count").value);this.runAction(()=>this.api.request("POST","/military/train",{settlement_id:s.id,unit_key:a,count:d}),`Recruited ${d} ${a}.`)}),(o=t.querySelector("#btn-build-def"))==null||o.addEventListener("click",()=>{const a=document.getElementById("def-key").value,d=Number(document.getElementById("def-tile").value);this.runAction(()=>this.api.request("POST","/military/defense",{settlement_id:s.id,tile_id:d,defense_key:a}),`Built ${a}.`)}),(l=t.querySelector("#btn-dispatch-att"))==null||l.addEventListener("click",()=>{const a=Number(document.getElementById("att-tile").value),d=document.getElementById("att-unit").value,u=Number(document.getElementById("att-count").value);this.runAction(()=>this.api.request("POST","/military/attack",{settlement_id:s.id,target_tile_id:a,units:{[d]:u}}),"Attack march dispatched!")})}async renderMarketTab(t){var n,r;const s=this.settlement,i=await this.api.request("GET","/market/offers");t.innerHTML=`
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
          <h3>${this.i18n.t("market.offline_trader")}</h3>
          <div class="field"><label>Offline Player User ID (7+ days inactive)</label><input id="tr-uid" type="number" class="input" /></div>
          <button class="btn" id="btn-send-trader">Send Daily Trader (5-10% resources)</button>
        </div>
      </div>
      <div class="panel">
        <h3>${this.i18n.t("market.offers")}</h3>
        <table>
          <thead><tr><th>Type</th><th>Seller</th><th>Resource</th><th>Qty</th><th>Unit Gold</th><th>Action</th></tr></thead>
          <tbody>
            ${i.offers.map(e=>`
              <tr>
                <td>${this.escape(String(e.mkof_offer_type))}</td>
                <td>${this.escape(String(e.seller_username))}</td>
                <td>${this.escape(String(e.mkof_resource_key))}</td>
                <td>${(Number(e.mkof_quantity)/1e3).toFixed(1)}</td>
                <td>${(Number(e.mkof_unit_price_gold)/1e3).toFixed(2)}</td>
                <td>
                  ${e.mkof_offer_type==="trade"?`<button class="btn btn-buy-offer" data-oid="${e.mkof_id}">Buy</button>`:`<button class="btn btn-secondary btn-park-spar" data-oid="${e.mkof_id}">Park Gold</button>
                       <button class="btn btn-reclaim-spar" data-oid="${e.mkof_id}">Reclaim</button>`}
                </td>
              </tr>
            `).join("")||'<tr><td colspan="6">No active market offers.</td></tr>'}
          </tbody>
        </table>
      </div>
    `,(n=t.querySelector("#btn-create-offer"))==null||n.addEventListener("click",()=>{this.runAction(()=>this.api.request("POST","/market/offers",{settlement_id:s.id,resource_key:document.getElementById("mk-res").value,quantity:Number(document.getElementById("mk-qty").value),unit_price_gold:Number(document.getElementById("mk-price").value),offer_type:document.getElementById("mk-type").value}),"Market offer posted.")}),(r=t.querySelector("#btn-send-trader"))==null||r.addEventListener("click",()=>{const e=Number(document.getElementById("tr-uid").value);this.runAction(()=>this.api.request("POST","/traders/offline",{settlement_id:s.id,target_user_id:e}),"Offline trader returned with resources!")}),t.querySelectorAll(".btn-buy-offer").forEach(e=>{e.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/market/accept",{settlement_id:s.id,offer_id:Number(e.dataset.oid)}),"Trade completed."))}),t.querySelectorAll(".btn-park-spar").forEach(e=>{e.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/market/sparsocken/park",{settlement_id:s.id,offer_id:Number(e.dataset.oid)}),"Gold parked in Faction Sparsocken."))}),t.querySelectorAll(".btn-reclaim-spar").forEach(e=>{e.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/market/sparsocken/reclaim",{settlement_id:s.id,offer_id:Number(e.dataset.oid)}),"Gold reclaimed from Sparsocken."))})}async renderFactionsTab(t){var i,n,r;const s=await this.api.request("GET","/factions");t.innerHTML=`
      <div class="grid-2">
        <div class="panel">
          <h3>${this.i18n.t("faction.propose")}</h3>
          <div class="field"><label>Name</label><input id="fac-name" class="input" /></div>
          <div class="field"><label>Tag (2-10 chars)</label><input id="fac-tag" class="input" /></div>
          <button class="btn" id="btn-propose-fac">Propose Faction</button>
          <div style="margin-top:1rem;display:flex;gap:0.5rem;flex-wrap:wrap">
            <button class="btn btn-danger" id="btn-leave-fac">${this.i18n.t("faction.leave")}</button>
            <button class="btn btn-secondary" id="btn-dissolve-fac">${this.i18n.t("faction.vote_dissolve")}</button>
          </div>
        </div>
        <div class="panel">
          <h3>Active &amp; Forming Factions</h3>
          <table>
            <thead><tr><th>Tag</th><th>Name</th><th>Status</th><th>Members</th><th></th></tr></thead>
            <tbody>
              ${s.factions.map(e=>`
                <tr>
                  <td>[${this.escape(String(e.fact_tag))}]</td>
                  <td>${this.escape(String(e.fact_name))}</td>
                  <td>${this.escape(String(e.fact_status))}</td>
                  <td>${e.member_count}/5+</td>
                  <td><button class="btn btn-join-fac" data-fid="${e.fact_id}">${this.i18n.t("faction.join")}</button></td>
                </tr>
              `).join("")||'<tr><td colspan="5">No factions yet.</td></tr>'}
            </tbody>
          </table>
        </div>
      </div>
    `,(i=t.querySelector("#btn-propose-fac"))==null||i.addEventListener("click",()=>{this.runAction(()=>this.api.request("POST","/factions",{name:document.getElementById("fac-name").value,tag:document.getElementById("fac-tag").value}),"Faction proposed! Needs 5 founding members to activate.")}),(n=t.querySelector("#btn-leave-fac"))==null||n.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/factions/leave"),"Left faction (7d cooldown / 14d non-aggression).")),(r=t.querySelector("#btn-dissolve-fac"))==null||r.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/factions/vote-dissolve"),"Dissolution vote recorded.")),t.querySelectorAll(".btn-join-fac").forEach(e=>{e.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST",`/factions/${e.dataset.fid}/join`),"Joined faction!"))})}async renderQuestsTab(t){var r,e;const s=this.settlement,i=await this.api.request("GET","/quests"),n=this.rules.research||{};t.innerHTML=`
      <div class="grid-2">
        <div class="panel">
          <h3>Research &amp; Expansion Skill Tree</h3>
          ${Object.entries(n).map(([o,l])=>`
            <div style="display:flex;justify-content:space-between;align-items:center;padding:0.45rem 0;border-bottom:1px solid var(--border-stone)">
              <span><strong>${this.escape(String(l.name||o))}</strong></span>
              <button class="btn btn-start-tech" data-tk="${o}">Start Research</button>
            </div>
          `).join("")}
        </div>
        <div class="panel">
          <h3>Ruler Activities &amp; Quests</h3>
          <div style="display:flex;gap:0.5rem;margin-bottom:1rem">
            <button class="btn btn-secondary" id="act-smith">Visit Legendary Smith (10m)</button>
            <button class="btn btn-secondary" id="act-church">Visit Church (15m)</button>
          </div>
          ${i.quests.map(o=>`
            <div style="border:1px solid var(--border-stone);padding:0.7rem;border-radius:5px;margin-bottom:0.6rem">
              <strong>${this.escape(String(o.qdef_title_key))}</strong>
              <div style="margin-top:0.4rem"><button class="btn btn-adv-quest" data-qid="${o.qdef_id}">Advance Quest Step</button></div>
            </div>
          `).join("")||"<p>No active quests.</p>"}
        </div>
      </div>
    `,t.querySelectorAll(".btn-start-tech").forEach(o=>{o.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/research/start",{settlement_id:s.id,tech_key:o.dataset.tk}),"Research started!"))}),(r=t.querySelector("#act-smith"))==null||r.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/ruler/activity",{activity:"visit_legendary_smith"}),"Ruler departed for the Legendary Smith.")),(e=t.querySelector("#act-church"))==null||e.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/ruler/activity",{activity:"visit_church"}),"Ruler entered the Church (15m).")),t.querySelectorAll(".btn-adv-quest").forEach(o=>{o.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST",`/quests/${o.dataset.qid}/advance`),"Quest step advanced!"))})}async renderMessagesTab(t){var n,r,e;const s=await this.api.request("GET","/messages"),i=this.selectedMessage;t.innerHTML=`
      <div class="grid-2">
        <div class="panel">
          <h3>Inbox</h3>
          <table>
            <thead><tr><th>From</th><th>Subject</th><th>Lang</th><th></th></tr></thead>
            <tbody>
              ${s.messages.map(o=>`
                <tr>
                  <td>${this.escape(String(o.sender_username||"System"))}</td>
                  <td>${this.escape(String(o.pmsg_subject))}</td>
                  <td>${this.escape(String(o.pmsg_source_lang))}</td>
                  <td><button class="btn btn-secondary btn-read-msg" data-mid="${o.pmsg_id}">Read</button></td>
                </tr>
              `).join("")||'<tr><td colspan="4">Inbox empty.</td></tr>'}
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
          ${i?`
            ${i.is_translated?`
              <div class="translation-banner">
                <span>${this.i18n.t("messages.translated_from")} <strong>${this.escape(i.source_lang.toUpperCase())}</strong></span>
                <button class="btn btn-secondary" id="btn-toggle-orig">
                  ${this.showOriginalMessage?this.i18n.t("messages.show_translated"):this.i18n.t("messages.show_original")}
                </button>
              </div>
            `:""}
            <h4>${this.escape(this.showOriginalMessage?i.original_subject:i.subject)}</h4>
            <p style="white-space:pre-wrap">${this.escape(this.showOriginalMessage?i.original_body:i.body)}</p>
            ${i.reward_token?i.reward_claimed?`<p><strong>${this.i18n.t("messages.already_claimed")}</strong></p>`:`<button class="btn" id="btn-claim-rw" data-tok="${this.escape(i.reward_token)}">${this.i18n.t("messages.claim_reward")}</button>`:""}
          `:'<p style="color:var(--text-muted)">Select a message to read (auto-translation triggers on demand).</p>'}
        </div>
      </div>
    `,t.querySelectorAll(".btn-read-msg").forEach(o=>{o.addEventListener("click",async()=>{try{this.selectedMessage=await this.api.request("GET",`/messages/${o.dataset.mid}?lang=${encodeURIComponent(this.i18n.currentLocale())}`),this.showOriginalMessage=!1,this.render()}catch(l){this.toast(l.message,!0)}})}),(n=t.querySelector("#btn-toggle-orig"))==null||n.addEventListener("click",()=>{this.showOriginalMessage=!this.showOriginalMessage,this.render()}),(r=t.querySelector("#btn-claim-rw"))==null||r.addEventListener("click",o=>{const l=o.currentTarget.dataset.tok;this.runAction(async()=>{await this.api.request("POST","/rewards/claim",{token:l}),this.selectedMessage&&(this.selectedMessage.reward_claimed=!0)},"Reward claimed!")}),(e=t.querySelector("#btn-send-msg"))==null||e.addEventListener("click",()=>{this.runAction(()=>this.api.request("POST","/messages",{recipient_user_id:Number(document.getElementById("msg-to").value),subject:document.getElementById("msg-subj").value,body:document.getElementById("msg-body").value,source_lang:this.i18n.currentLocale()}),"Message sent.")})}async renderRankingsTab(t){const s=await this.api.request("GET","/rankings");t.innerHTML=`
      <div class="panel">
        <h3>Realm Rankings</h3>
        <table>
          <thead><tr><th>#</th><th>Ruler</th><th>Rank</th><th>Score</th><th>Economy</th><th>Military</th><th>Tiles</th><th>Population</th></tr></thead>
          <tbody>
            ${s.rankings.map(i=>`
              <tr>
                <td>${i.rksn_rank_position}</td>
                <td>${this.escape(String(i.usac_username))}</td>
                <td>${this.escape(String(i.uspr_rank_key))}</td>
                <td><strong>${i.rksn_total_score}</strong></td>
                <td>${i.rksn_economy_score}</td>
                <td>${i.rksn_military_score}</td>
                <td>${i.rksn_territory_count}</td>
                <td>${i.rksn_population}</td>
              </tr>
            `).join("")||'<tr><td colspan="8">Rankings will appear after the first periodic snapshot.</td></tr>'}
          </tbody>
        </table>
      </div>
    `}renderProfileTab(t){var i,n;const s=this.session.profile;t.innerHTML=`
      <div class="grid-2">
        <div class="panel">
          <h3>${this.i18n.t("profile.language")}</h3>
          <select id="prof-lang" class="input">
            <option value="en"${this.i18n.currentLocale()==="en"?" selected":""}>English (en.json)</option>
            <option value="de"${this.i18n.currentLocale()==="de"?" selected":""}>Deutsch (de.json)</option>
          </select>
        </div>
        <div class="panel">
          <h3>${this.i18n.t("profile.avatar_upload")}</h3>
          ${s.uspr_avatar_media_id?`<img src="/api/media/${s.uspr_avatar_media_id}" alt="Avatar" style="width:96px;height:96px;object-fit:cover;border-radius:8px;border:2px solid var(--accent-gold);margin-bottom:0.75rem" />`:""}
          <input id="avatar-file" type="file" accept="image/png,image/jpeg,image/webp" class="input" />
          <button class="btn" id="btn-upload-avatar" style="margin-top:0.65rem">Upload Avatar</button>
        </div>
      </div>
    `,(i=t.querySelector("#prof-lang"))==null||i.addEventListener("change",async r=>{await this.i18n.load(r.target.value),this.render()}),(n=t.querySelector("#btn-upload-avatar"))==null||n.addEventListener("click",async()=>{var o;const e=(o=document.getElementById("avatar-file").files)==null?void 0:o[0];if(!e){this.toast("Select an image file first.",!0);return}await this.runAction(()=>this.api.uploadMedia(e,"avatar"),"Avatar stored in database BLOB!")})}async runAction(t,s){try{await t(),await this.refreshSession(),this.render(),this.toast(s)}catch(i){this.toast(i.message,!0)}}navButton(t,s){return`<button class="nav-btn${this.activeTab===t?" active":""}" data-tab="${t}">${this.i18n.t(s)}</button>`}escape(t){return t.replace(/[&<>"']/g,s=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"})[s]||s)}}const b=document.getElementById("app");b&&new S(b).boot();

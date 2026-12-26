var $=Object.defineProperty;var _=(m,t,s)=>t in m?$(m,t,{enumerable:!0,configurable:!0,writable:!0,value:s}):m[t]=s;var c=(m,t,s)=>_(m,typeof t!="symbol"?t+"":t,s);(function(){const t=document.createElement("link").relList;if(t&&t.supports&&t.supports("modulepreload"))return;for(const n of document.querySelectorAll('link[rel="modulepreload"]'))i(n);new MutationObserver(n=>{for(const a of n)if(a.type==="childList")for(const e of a.addedNodes)e.tagName==="LINK"&&e.rel==="modulepreload"&&i(e)}).observe(document,{childList:!0,subtree:!0});function s(n){const a={};return n.integrity&&(a.integrity=n.integrity),n.referrerPolicy&&(a.referrerPolicy=n.referrerPolicy),n.crossOrigin==="use-credentials"?a.credentials="include":n.crossOrigin==="anonymous"?a.credentials="omit":a.credentials="same-origin",a}function i(n){if(n.ep)return;n.ep=!0;const a=s(n);fetch(n.href,a)}})();class k{constructor(){c(this,"token");this.token=localStorage.getItem("everrond_token")}setToken(t){this.token=t,t?localStorage.setItem("everrond_token",t):localStorage.removeItem("everrond_token")}hasToken(){return this.token!==null&&this.token.length>0}async request(t,s,i){var o;const n={Accept:"application/json"};this.token&&(n.Authorization=`Bearer ${this.token}`),i!==void 0&&(n["Content-Type"]="application/json");const a=await fetch(`/api${s}`,{method:t,headers:n,body:i!==void 0?JSON.stringify(i):void 0}),e=await a.json();if(!a.ok||!e.ok)throw new Error(((o=e.error)==null?void 0:o.message)||`HTTP ${a.status}`);return e.data??{}}async uploadMedia(t,s){var o;const i=new FormData;i.append("file",t),i.append("category",s);const n={};this.token&&(n.Authorization=`Bearer ${this.token}`);const a=await fetch("/api/media/upload",{method:"POST",headers:n,body:i}),e=await a.json();if(!a.ok||!e.ok||!e.data)throw new Error(((o=e.error)==null?void 0:o.message)||"Upload failed");return e.data}}class w{constructor(t){c(this,"locale");c(this,"dict",{});this.api=t,this.locale=localStorage.getItem("everrond_locale")||"en"}currentLocale(){return this.locale}async load(t){const s=(t||this.locale||"en").toLowerCase();this.locale=s,localStorage.setItem("everrond_locale",s);try{const i=await this.api.request("GET",`/locales/${encodeURIComponent(s)}`);this.dict=i.messages||{}}catch{this.dict={}}}t(t,s){return this.dict[t]||s||t}}const S={sea:"#35607c",plains:"#9bb36b",forest:"#4f7a46",hills:"#a69668",mountain:"#7c7872",border_mountain:"#433f3b"};class q{constructor(t,s,i,n){c(this,"stage");c(this,"canvas");c(this,"tooltip");c(this,"ctx");c(this,"tiles",[]);c(this,"selected",null);c(this,"hovered",null);c(this,"offsetX",0);c(this,"offsetY",0);c(this,"zoom",1);c(this,"hexRadius",24);c(this,"dragging",!1);c(this,"lastX",0);c(this,"lastY",0);c(this,"movedDistance",0);c(this,"onMouseMoveBound");c(this,"onMouseUpBound");this.onSelectTile=s,this.onViewportPan=i,this.tooltipFormatter=n,this.stage=document.createElement("div"),this.stage.className="map-stage",this.canvas=document.createElement("canvas"),this.canvas.className="hex-map-canvas",this.canvas.width=Math.max(640,t.clientWidth||840),this.canvas.height=480,this.tooltip=document.createElement("div"),this.tooltip.className="map-tooltip",this.tooltip.style.display="none",this.stage.appendChild(this.canvas),this.stage.appendChild(this.tooltip),t.appendChild(this.stage);const a=this.canvas.getContext("2d");if(!a)throw new Error("2D Canvas context unavailable");this.ctx=a,this.onMouseMoveBound=e=>this.handleWindowMouseMove(e),this.onMouseUpBound=()=>this.handleWindowMouseUp(),this.bindEvents()}destroy(){window.removeEventListener("mousemove",this.onMouseMoveBound),window.removeEventListener("mouseup",this.onMouseUpBound)}setTiles(t,s,i){this.tiles=t,s!==void 0&&i!==void 0?this.centerOn(s,i):this.render()}centerOn(t,s){const{x:i,y:n}=this.oddRToPixel(t,s,this.hexRadius*this.zoom);this.offsetX=this.canvas.width/2-i,this.offsetY=this.canvas.height/2-n,this.render()}adjustZoom(t,s,i){const n=this.zoom,a=Math.max(.55,Math.min(2.6,n+t));if(Math.abs(a-n)<1e-4)return;const e=s??this.canvas.width/2,o=i??this.canvas.height/2,l=a/n;this.offsetX=e-(e-this.offsetX)*l,this.offsetY=o-(o-this.offsetY)*l,this.zoom=a,this.render()}render(){const t=this.ctx;t.clearRect(0,0,this.canvas.width,this.canvas.height),t.fillStyle="#243c4d",t.fillRect(0,0,this.canvas.width,this.canvas.height);const s=this.hexRadius*this.zoom;for(const i of this.tiles){const{x:n,y:a}=this.oddRToPixel(i.q,i.r,s),e=n+this.offsetX,o=a+this.offsetY;e<-s*2||e>this.canvas.width+s*2||o<-s*2||o>this.canvas.height+s*2||this.drawHex(e,o,s,S[i.terrain]||"#8b8378",i)}}drawHex(t,s,i,n,a){const e=this.ctx;e.beginPath();for(let o=0;o<6;o++){const l=Math.PI/180*(60*o-30),r=t+i*Math.cos(l),h=s+i*Math.sin(l);o===0?e.moveTo(r,h):e.lineTo(r,h)}e.closePath(),e.fillStyle=n,e.fill(),a.has_river&&(e.strokeStyle="#5da9d6",e.lineWidth=Math.max(2,i*.16),e.beginPath(),e.moveTo(t,s-i*.72),e.lineTo(t,s+i*.72),e.stroke()),a.owner_user_id!==null?(e.strokeStyle=a.is_own?"#f4d35e":"#c94a38",e.lineWidth=a.is_own?2.5:2,e.setLineDash([])):a.can_claim_adjacent?(e.strokeStyle="rgba(244, 211, 94, 0.85)",e.lineWidth=1.6,e.setLineDash([4,3])):(e.strokeStyle="rgba(32, 24, 16, 0.25)",e.lineWidth=1,e.setLineDash([])),e.stroke(),e.setLineDash([]),this.hovered&&this.hovered.id===a.id&&(e.strokeStyle="rgba(255, 255, 255, 0.65)",e.lineWidth=2,e.stroke()),this.selected&&this.selected.id===a.id&&(e.strokeStyle="#ffffff",e.lineWidth=3,e.stroke()),a.tile_role==="city"?(e.fillStyle=a.is_own?"#f4d35e":"#f2ded8",e.strokeStyle="#241b12",e.lineWidth=1.5,e.fillRect(t-i*.36,s-i*.3,i*.72,i*.6),e.strokeRect(t-i*.36,s-i*.3,i*.72,i*.6)):a.tile_role==="outpost"&&(e.fillStyle=a.is_own?"#f4d35e":"#e07a5f",e.strokeStyle="#241b12",e.lineWidth=1.2,e.beginPath(),e.arc(t,s,i*.28,0,Math.PI*2),e.fill(),e.stroke())}oddRToPixel(t,s,i){const n=i*Math.sqrt(3)*(t+(s&1)*.5),a=i*1.5*s;return{x:n,y:a}}canvasCoordsFromEvent(t){const s=this.canvas.getBoundingClientRect(),i=this.canvas.width/Math.max(1,s.width),n=this.canvas.height/Math.max(1,s.height);return{x:(t.clientX-s.left)*i,y:(t.clientY-s.top)*n}}findTileAtPixel(t,s){const i=this.hexRadius*this.zoom;let n=null,a=i*1.05;for(const e of this.tiles){const{x:o,y:l}=this.oddRToPixel(e.q,e.r,i),r=Math.hypot(t-(o+this.offsetX),s-(l+this.offsetY));r<a&&(a=r,n=e)}return n}updateHoverTooltip(t){if(!t||t.owner_user_id===null||t.tile_role==="wild"){this.tooltip.style.display="none";return}const s=this.hexRadius*this.zoom,{x:i,y:n}=this.oddRToPixel(t.q,t.r,s),a=this.canvas.getBoundingClientRect(),e=a.width/Math.max(1,this.canvas.width),o=a.height/Math.max(1,this.canvas.height),l=(i+this.offsetX)*e,r=(n+this.offsetY-s*1.15)*o;this.tooltip.innerHTML=this.tooltipFormatter.formatOwnerTooltip(t),this.tooltip.style.display="block",this.tooltip.style.left=`${Math.max(12,Math.min(a.width-230,l-105))}px`,this.tooltip.style.top=`${Math.max(8,r-this.tooltip.offsetHeight-8)}px`}bindEvents(){this.canvas.addEventListener("mousedown",t=>{this.dragging=!0,this.lastX=t.clientX,this.lastY=t.clientY,this.movedDistance=0,this.tooltip.style.display="none"}),window.addEventListener("mousemove",this.onMouseMoveBound),window.addEventListener("mouseup",this.onMouseUpBound),this.canvas.addEventListener("mousemove",t=>{var n;if(this.dragging)return;const s=this.canvasCoordsFromEvent(t),i=this.findTileAtPixel(s.x,s.y);(i==null?void 0:i.id)!==((n=this.hovered)==null?void 0:n.id)&&(this.hovered=i,this.render()),this.updateHoverTooltip(i)}),this.canvas.addEventListener("mouseleave",()=>{this.hovered=null,this.tooltip.style.display="none",this.render()}),this.canvas.addEventListener("wheel",t=>{t.preventDefault();const s=this.canvasCoordsFromEvent(t),i=t.deltaY<0?.16:-.16;this.adjustZoom(i,s.x,s.y),this.updateHoverTooltip(this.hovered)},{passive:!1}),this.canvas.addEventListener("click",t=>{if(this.movedDistance>8)return;const s=this.canvasCoordsFromEvent(t),i=this.findTileAtPixel(s.x,s.y);i&&(this.selected=i,this.render(),this.onSelectTile(i))})}handleWindowMouseMove(t){if(!this.dragging)return;const s=t.clientX-this.lastX,i=t.clientY-this.lastY;this.lastX=t.clientX,this.lastY=t.clientY,this.offsetX+=s,this.offsetY+=i,this.movedDistance+=Math.hypot(s,i),this.render()}handleWindowMouseUp(){if(this.dragging&&(this.dragging=!1,this.movedDistance>60)){const t=this.pickCenterCoord();t&&this.onViewportPan(t.q,t.r)}}pickCenterCoord(){const t=this.hexRadius*this.zoom,s=this.canvas.width/2,i=this.canvas.height/2;let n=null,a=1/0;for(const e of this.tiles){const{x:o,y:l}=this.oddRToPixel(e.q,e.r,t),r=Math.hypot(s-(o+this.offsetX),i-(l+this.offsetY));r<a&&(a=r,n=e)}return n?{q:n.q,r:n.r}:null}}class x{constructor(t){c(this,"api",new k);c(this,"i18n",new w(this.api));c(this,"root");c(this,"session",null);c(this,"settlement",null);c(this,"rules",{});c(this,"activeTab","settlement");c(this,"authMode","login");c(this,"selectedMessage",null);c(this,"showOriginalMessage",!1);c(this,"activeMapCanvas",null);c(this,"accelerateTarget",null);c(this,"hudCollapsed",!1);c(this,"serverOffsetSec",0);this.root=t}async boot(){"serviceWorker"in navigator&&navigator.serviceWorker.register("/sw.js").catch(()=>{}),await this.i18n.load();try{this.rules=await this.api.request("GET","/rules")}catch{this.rules={}}if(this.api.hasToken())try{await this.refreshSession()}catch{this.api.setToken(null)}window.setInterval(()=>this.tickLiveCountdowns(),1e3),window.setInterval(()=>{var s;const t=(s=document.activeElement)==null?void 0:s.tagName;this.session&&this.activeTab!=="map"&&!this.accelerateTarget&&t!=="INPUT"&&t!=="TEXTAREA"&&t!=="SELECT"&&this.refreshSession().then(()=>this.render()).catch(()=>{})},3e4),this.render()}nowServerSec(){return Math.floor(Date.now()/1e3)+this.serverOffsetSec}async refreshSession(){this.session=await this.api.request("GET","/auth/me"),this.session.server_time&&(this.serverOffsetSec=this.session.server_time-Math.floor(Date.now()/1e3));const t=this.session.settlements[0];t&&(this.settlement=await this.api.request("GET",`/settlements/${t.setl_id}`))}toast(t,s=!1){const i=document.querySelector(".toast");i&&i.remove();const n=document.createElement("div");n.className=`toast${s?" error":""}`,n.textContent=t,document.body.appendChild(n),window.setTimeout(()=>n.remove(),4200)}formatDuration(t){const s=Math.max(0,Math.floor(t)),i=Math.floor(s/3600),n=Math.floor(s%3600/60),a=s%60;return i>0?`${i}h ${String(n).padStart(2,"0")}m ${String(a).padStart(2,"0")}s`:`${String(n).padStart(2,"0")}:${String(a).padStart(2,"0")}`}tickLiveCountdowns(){const t=this.nowServerSec();document.querySelectorAll("[data-countdown-until]").forEach(s=>{const i=Number(s.dataset.countdownUntil||0),n=Math.max(0,i-t);s.textContent=n>0?this.formatDuration(n):"00:00"})}render(){var a;if(this.activeMapCanvas&&(this.activeMapCanvas.destroy(),this.activeMapCanvas=null),!this.session||!this.settlement){this.renderAuth();return}const t=this.settlement,s=this.session.profile,i=t.world_clock;this.root.innerHTML=`
      <header class="topbar">
        <div>
          <h1 class="brand-title">${this.i18n.t("app.title")}</h1>
        </div>
        <div class="world-status">
          <span class="status-chip">${this.escape(this.session.username)} (${this.escape(this.i18n.t(`rank.${s.uspr_rank_key}`,s.uspr_rank_key))})</span>
          <span class="status-chip">${this.i18n.t("clock.season")}: ${this.escape(this.i18n.t(`season.${i.season}`,i.season))} | ${this.i18n.t("clock.weather")}: ${this.escape(this.i18n.t(`weather.${i.weather}`,i.weather))}</span>
          <span class="status-chip">${this.i18n.t("settlement.pocket_gold")}: <strong>${t.gold_pocket.toFixed(1)}</strong></span>
          <span class="status-chip">${this.i18n.t("settlement.vault_gold")}: <strong>${t.gold_vault.toFixed(1)}</strong></span>
          <span class="status-chip">${this.i18n.t("settlement.tick_bank")}: <strong>${s.uspr_tick_minutes}</strong></span>
          <button class="btn btn-secondary" id="btn-logout">${this.i18n.t("auth.logout")}</button>
        </div>
      </header>
      <nav class="nav-bar" id="main-nav">
        ${this.navButton("settlement","nav.settlement")}
        ${this.navButton("town_hall","nav.town_hall")}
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
            <strong>${this.escape(this.i18n.t(`resource.${e}`,e))}:</strong> ${o.amount.toFixed(0)}/${o.cap.toFixed(0)}
          </span>
        `).join("")}
      </section>
      <main class="main-container" id="tab-content"></main>
      <div id="ruler-hud-host"></div>
      <div id="modal-host"></div>
    `,(a=this.root.querySelector("#btn-logout"))==null||a.addEventListener("click",()=>{this.api.setToken(null),this.session=null,this.settlement=null,this.render()}),this.root.querySelectorAll("#main-nav .nav-btn").forEach(e=>{e.addEventListener("click",()=>{this.activeTab=e.dataset.tab,this.render()})});const n=this.root.querySelector("#tab-content");switch(this.activeTab){case"settlement":this.renderSettlementTab(n);break;case"town_hall":this.renderTownHallTab(n);break;case"map":this.renderMapTab(n);break;case"military":this.renderMilitaryTab(n);break;case"market":this.renderMarketTab(n);break;case"factions":this.renderFactionsTab(n);break;case"quests":this.renderQuestsTab(n);break;case"messages":this.renderMessagesTab(n);break;case"rankings":this.renderRankingsTab(n);break;case"profile":this.renderProfileTab(n);break}this.renderRulerHud(this.root.querySelector("#ruler-hud-host")),this.renderAccelerateModal(this.root.querySelector("#modal-host")),this.tickLiveCountdowns()}renderAuth(){var t,s,i;this.root.innerHTML=`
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
    `,(t=this.root.querySelector("#auth-lang"))==null||t.addEventListener("change",async n=>{const a=n.target.value;await this.i18n.load(a),this.render()}),(s=this.root.querySelector("#toggle-auth-mode"))==null||s.addEventListener("click",()=>{this.authMode=this.authMode==="login"?"register":"login",this.render()}),(i=this.root.querySelector("#auth-form"))==null||i.addEventListener("submit",async n=>{var o,l;n.preventDefault();const a=document.getElementById("f-user").value,e=document.getElementById("f-pass").value;try{if(this.authMode==="login"){const r=await this.api.request("POST","/auth/login",{username:a,password:e});this.api.setToken(r.token)}else{const r=((o=document.getElementById("f-email"))==null?void 0:o.value)||"",h=((l=document.getElementById("f-multi"))==null?void 0:l.checked)||!1,p=await this.api.request("POST","/auth/register",{username:a,password:e,email:r,declare_multi_account:h,locale:this.i18n.currentLocale()});if(p.multi_pending_approval){this.toast("Shared-IP account created! Verify your email and await GM approval.");return}this.api.setToken(p.token)}await this.refreshSession(),this.render()}catch(r){this.toast(r.message,!0)}})}renderSettlementTab(t){var a;const s=this.settlement,i=this.rules.buildings||{},n=((a=s.buildings.house)==null?void 0:a.level)??0;t.innerHTML=`
      ${n<=0?`<div class="notice-banner">${this.i18n.t("settlement.no_house_hint")}</div>`:""}

      <div class="panel">
        <div class="panel-header">
          <h3>${this.i18n.t("settlement.build_queue")} (${s.building_queue.length}/10)</h3>
        </div>
        ${s.building_queue.length===0?`<p style="color:var(--text-muted)">${this.i18n.t("settlement.queue_empty")}</p>`:`
          <table>
            <thead><tr><th>${this.i18n.t("settlement.buildings_heading").split(" ")[0]}</th><th>${this.i18n.t("settlement.level")}</th><th>${this.i18n.t("modal.accel_remaining")}</th><th></th></tr></thead>
            <tbody>
              ${s.building_queue.map(e=>`
                <tr>
                  <td><strong>${this.escape(this.i18n.t(`building.${e.bdqu_building_key}`,e.bdqu_building_key))}</strong></td>
                  <td>${this.i18n.t("settlement.level")} ${e.bdqu_target_level}</td>
                  <td><span data-countdown-until="${e.bdqu_finish_at}">--:--</span></td>
                  <td style="display:flex;gap:0.4rem;justify-content:flex-end">
                    <button class="btn btn-xs btn-accel-q" data-qid="${e.bdqu_id}">${this.i18n.t("settlement.accelerate")}</button>
                    <button class="btn btn-xs btn-danger btn-cancel-q" data-qid="${e.bdqu_id}">${this.i18n.t("settlement.cancel_refund")}</button>
                  </td>
                </tr>
              `).join("")}
            </tbody>
          </table>
        `}
      </div>

      <div class="panel">
        <div class="panel-header"><h3>${this.i18n.t("settlement.buildings_heading")}</h3></div>
        <div class="grid-3">
          ${Object.entries(i).map(([e,o])=>{const l=s.buildings[e]||{level:0,wage_percent:100,active_recipe:null,active_workers:0},r=!!o.is_extraction,h=o.recipes||null,p=this.i18n.t(`building.${e}`,e);return`
              <div style="border:1px solid var(--border-stone);border-radius:6px;padding:0.8rem;background:#fffdf8">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:0.45rem">
                  <strong>${this.escape(p)}</strong>
                  <span>${this.i18n.t("settlement.level")} ${l.level}</span>
                </div>
                ${r?`
                  <div class="field">
                    <label>${this.i18n.t("settlement.wage_slider")}: ${l.wage_percent}% (${this.i18n.t("settlement.workers")}: ${l.active_workers})</label>
                    <div style="display:flex;gap:0.4rem">
                      <input type="range" min="0" max="150" step="10" value="${l.wage_percent}" class="wage-range" data-bkey="${e}" style="flex:1" />
                      <button class="btn btn-secondary btn-set-wage" data-bkey="${e}">${this.i18n.t("settlement.set")}</button>
                    </div>
                  </div>
                `:""}
                ${h?`
                  <div class="field">
                    <label>${this.i18n.t("settlement.recipe")}</label>
                    <div style="display:flex;gap:0.4rem">
                      <select class="recipe-select" data-bkey="${e}">
                        ${Object.keys(h).map(u=>`<option value="${u}"${l.active_recipe===u?" selected":""}>${this.escape(this.i18n.t(`recipe.${u}`,u))}</option>`).join("")}
                      </select>
                      <button class="btn btn-secondary btn-set-recipe" data-bkey="${e}">${this.i18n.t("settlement.set")}</button>
                    </div>
                  </div>
                `:""}
                <button class="btn btn-upgrade" data-bkey="${e}" style="width:100%">${this.i18n.t("settlement.upgrade")} -> ${this.i18n.t("settlement.level")} ${l.level+1}</button>
              </div>
            `}).join("")}
        </div>
      </div>
    `,t.querySelectorAll(".btn-upgrade").forEach(e=>{e.addEventListener("click",()=>{const o=e.dataset.bkey;this.runAction(()=>this.api.request("POST",`/settlements/${s.id}/buildings/upgrade`,{building_key:o}),`${this.i18n.t(`building.${o}`,o)} -> ${this.i18n.t("settlement.build_queue")}`)})}),t.querySelectorAll(".btn-accel-q").forEach(e=>{e.addEventListener("click",()=>{const o=Number(e.dataset.qid),l=s.building_queue.find(r=>r.bdqu_id===o)||null;this.accelerateTarget=l,this.renderAccelerateModal(this.root.querySelector("#modal-host"))})}),t.querySelectorAll(".btn-cancel-q").forEach(e=>{e.addEventListener("click",()=>{const o=Number(e.dataset.qid);this.runAction(()=>this.api.request("DELETE",`/settlements/${s.id}/buildings/queue/${o}`),this.i18n.t("settlement.cancel_refund"))})}),t.querySelectorAll(".btn-set-wage").forEach(e=>{e.addEventListener("click",()=>{const o=e.dataset.bkey,l=t.querySelector(`.wage-range[data-bkey="${o}"]`),r=Number((l==null?void 0:l.value)||100);this.runAction(()=>this.api.request("POST",`/settlements/${s.id}/buildings/wage`,{building_key:o,wage_percent:r}),`${this.i18n.t("settlement.wage_slider")}: ${r}%`)})}),t.querySelectorAll(".btn-set-recipe").forEach(e=>{e.addEventListener("click",()=>{const o=e.dataset.bkey,l=t.querySelector(`.recipe-select[data-bkey="${o}"]`),r=(l==null?void 0:l.value)||"";this.runAction(()=>this.api.request("POST",`/settlements/${s.id}/buildings/recipe`,{building_key:o,recipe_key:r}),this.i18n.t(`recipe.${r}`,r))})})}renderTownHallTab(t){var n,a,e,o,l;const s=this.settlement,i=this.session.profile.uspr_tick_minutes;t.innerHTML=`
      <div class="panel">
        <div class="panel-header">
          <h2>${this.i18n.t("townhall.title")}</h2>
        </div>
        <div class="grid-2">
          <div>
            <h3>${this.i18n.t("townhall.treasury_section")}</h3>
            <div class="field">
              <label>${this.i18n.t("settlement.tax_rate")} (${s.tax_rate}%)</label>
              <div style="display:flex;gap:0.5rem">
                <input id="tax-input" type="number" min="0" max="40" value="${s.tax_rate}" class="input" />
                <button class="btn" id="btn-save-tax">${this.i18n.t("settlement.save")}</button>
              </div>
            </div>
            <div class="field">
              <label>${this.i18n.t("settlement.vault_gold")} (${this.i18n.t("settlement.pocket_gold")}: ${s.gold_pocket.toFixed(1)} | ${this.i18n.t("settlement.vault_gold")}: ${s.gold_vault.toFixed(1)})</label>
              <div style="display:flex;gap:0.5rem;flex-wrap:wrap">
                <input id="vault-amt" type="number" min="1" value="50" class="input" style="max-width:140px" />
                <button class="btn" id="btn-vault-dep">${this.i18n.t("settlement.vault_deposit")}</button>
                <button class="btn btn-secondary" id="btn-vault-wd">${this.i18n.t("settlement.vault_withdraw")}</button>
              </div>
            </div>
          </div>

          <div>
            <h3>${this.i18n.t("townhall.tick_section")}</h3>
            <p style="font-size:0.88rem;color:var(--text-muted)">${this.i18n.t("townhall.tick_explain")}</p>
            <div class="field">
              <label>${this.i18n.t("settlement.tick_bank")}: <strong>${i}</strong></label>
              <div style="display:flex;gap:0.5rem;flex-wrap:wrap">
                <input id="tick-mins" type="number" min="5" max="${Math.max(5,i)}" value="${Math.min(60,Math.max(5,i))}" class="input" style="max-width:120px" />
                <button class="btn" id="btn-tick-prod">${this.i18n.t("settlement.spend_ticks_prod")}</button>
                <button class="btn btn-secondary" id="btn-tick-build">${this.i18n.t("settlement.spend_ticks_build")}</button>
              </div>
            </div>
          </div>
        </div>
      </div>
    `,(n=t.querySelector("#btn-save-tax"))==null||n.addEventListener("click",()=>{const r=Number(document.getElementById("tax-input").value);this.runAction(()=>this.api.request("POST",`/settlements/${s.id}/tax`,{tax_rate:r}),`${this.i18n.t("settlement.tax_rate")}: ${r}%`)}),(a=t.querySelector("#btn-vault-dep"))==null||a.addEventListener("click",()=>{const r=Number(document.getElementById("vault-amt").value);this.runAction(()=>this.api.request("POST",`/settlements/${s.id}/vault/deposit`,{amount:r}),this.i18n.t("settlement.vault_deposit"))}),(e=t.querySelector("#btn-vault-wd"))==null||e.addEventListener("click",()=>{const r=Number(document.getElementById("vault-amt").value);this.runAction(()=>this.api.request("POST",`/settlements/${s.id}/vault/withdraw`,{amount:r}),this.i18n.t("settlement.vault_withdraw"))}),(o=t.querySelector("#btn-tick-prod"))==null||o.addEventListener("click",()=>{const r=Number(document.getElementById("tick-mins").value);this.runAction(()=>this.api.request("POST",`/settlements/${s.id}/ticks/spend`,{minutes:r,target:"production"}),this.i18n.t("settlement.spend_ticks_prod"))}),(l=t.querySelector("#btn-tick-build"))==null||l.addEventListener("click",()=>{const r=Number(document.getElementById("tick-mins").value);this.runAction(()=>this.api.request("POST",`/settlements/${s.id}/ticks/spend`,{minutes:r,target:"construction"}),this.i18n.t("settlement.spend_ticks_build"))})}renderAccelerateModal(t){var r,h,p;const s=this.accelerateTarget;if(!s||!this.session||!this.settlement){t.innerHTML="";return}const i=this.session.profile.uspr_tick_minutes,n=Math.max(0,s.bdqu_finish_at-this.nowServerSec()),a=Math.max(1,Math.ceil(n/60)),e=Math.min(i,a),o=this.i18n.t(`building.${s.bdqu_building_key}`,s.bdqu_building_key);t.innerHTML=`
      <div class="modal-backdrop" id="accel-backdrop">
        <div class="modal-card">
          <h3>${this.i18n.t("modal.accel_title")}</h3>
          <p><strong>${this.escape(o)}</strong> (${this.i18n.t("settlement.level")} ${s.bdqu_target_level})</p>
          <p style="font-size:0.9rem">
            ${this.i18n.t("modal.accel_remaining")}: <strong data-countdown-until="${s.bdqu_finish_at}">${this.formatDuration(n)}</strong><br/>
            ${this.i18n.t("modal.accel_available")}: <strong>${i} min</strong>
          </p>
          <div class="field">
            <label for="accel-min-input">${this.i18n.t("modal.accel_minutes_label")}</label>
            <input id="accel-min-input" type="number" min="1" max="${Math.max(1,i)}" value="${Math.max(1,e)}" class="input" />
          </div>
          <div style="display:flex;gap:0.4rem;flex-wrap:wrap;margin-bottom:0.9rem">
            <button class="btn btn-xs btn-secondary accel-preset" data-val="5">5m</button>
            <button class="btn btn-xs btn-secondary accel-preset" data-val="15">15m</button>
            <button class="btn btn-xs btn-secondary accel-preset" data-val="60">60m</button>
            <button class="btn btn-xs btn-secondary accel-preset" data-val="${Math.min(i,a)}">Max (${Math.min(i,a)}m)</button>
          </div>
          <div style="display:flex;gap:0.6rem;justify-content:flex-end">
            <button class="btn btn-secondary" id="btn-accel-close">${this.i18n.t("modal.close")}</button>
            <button class="btn" id="btn-accel-confirm" ${i<=0?"disabled":""}>${this.i18n.t("modal.accel_confirm")}</button>
          </div>
        </div>
      </div>
    `,t.querySelectorAll(".accel-preset").forEach(u=>{u.addEventListener("click",()=>{const d=Math.max(1,Math.min(i,Number(u.dataset.val||1)));document.getElementById("accel-min-input").value=String(d)})});const l=()=>{this.accelerateTarget=null,t.innerHTML=""};(r=t.querySelector("#btn-accel-close"))==null||r.addEventListener("click",l),(h=t.querySelector("#accel-backdrop"))==null||h.addEventListener("click",u=>{u.target===u.currentTarget&&l()}),(p=t.querySelector("#btn-accel-confirm"))==null||p.addEventListener("click",async()=>{const u=Number(document.getElementById("accel-min-input").value),d=this.settlement.id;this.accelerateTarget=null,await this.runAction(()=>this.api.request("POST",`/settlements/${d}/ticks/spend`,{minutes:u,target:"construction"}),`${this.i18n.t("settlement.accelerate")}: -${u} min`)})}renderRulerHud(t){var a;if(!this.session){t.innerHTML="";return}const s=this.session.ruler_tasks||[],i=this.session.active_marches||[],n=this.nowServerSec();t.innerHTML=`
      <aside class="ruler-hud">
        <div class="ruler-hud-header">
          <span>${this.i18n.t("ruler.hud_title")}</span>
          <button class="btn btn-xs btn-secondary" id="btn-toggle-hud">${this.hudCollapsed?"+":"−"}</button>
        </div>
        ${this.hudCollapsed?"":`
          <div class="ruler-hud-body">
            ${s.length===0&&i.length===0?`<div style="color:#c8baa2">${this.i18n.t("ruler.idle")}</div>`:""}
            ${s.map(e=>{const o=e.travel_until>n,l=o?this.i18n.t("ruler.phase_travel"):this.i18n.t("ruler.phase_work"),r=o?e.travel_until:e.finish_at,h=this.i18n.t(`ruler.task.${e.task_type}`,e.task_type),p=e.payload.q,u=e.payload.r,d=p!==void 0&&u!==void 0?` (${p}, ${u})`:"";return`
                <div class="ruler-task-row">
                  <div>
                    <div><strong>${this.escape(h)}${d}</strong></div>
                    <div style="font-size:0.78rem;color:#d6c6a9">
                      ${this.escape(l)}: <span data-countdown-until="${r}">${this.formatDuration(r-n)}</span>
                      ${o?` (Total: <span data-countdown-until="${e.finish_at}">${this.formatDuration(e.finish_at-n)}</span>)`:""}
                    </div>
                  </div>
                  <button class="btn btn-xs btn-danger btn-cancel-rtask" data-tid="${e.id}">${this.i18n.t("ruler.cancel")}</button>
                </div>
              `}).join("")}
            ${i.map(e=>`
              <div class="ruler-task-row">
                <div>
                  <div><strong>${this.i18n.t("ruler.task.attack")} -> ${this.escape(e.target_username||"?")}</strong> (${e.target_q??"?"}, ${e.target_r??"?"})</div>
                  <div style="font-size:0.78rem;color:#d6c6a9">
                    <span data-countdown-until="${e.arrive_at}">${this.formatDuration(e.arrive_at-n)}</span>
                  </div>
                </div>
                <button class="btn btn-xs btn-danger btn-cancel-march" data-mid="${e.id}">${this.i18n.t("ruler.cancel")}</button>
              </div>
            `).join("")}
          </div>
        `}
      </aside>
    `,(a=t.querySelector("#btn-toggle-hud"))==null||a.addEventListener("click",()=>{this.hudCollapsed=!this.hudCollapsed,this.renderRulerHud(t)}),t.querySelectorAll(".btn-cancel-rtask").forEach(e=>{e.addEventListener("click",()=>{const o=Number(e.dataset.tid);this.runAction(()=>this.api.request("POST",`/ruler/activity/${o}/cancel`),this.i18n.t("ruler.cancel"))})}),t.querySelectorAll(".btn-cancel-march").forEach(e=>{e.addEventListener("click",()=>{const o=Number(e.dataset.mid);this.runAction(()=>this.api.request("POST",`/military/marches/${o}/cancel`),this.i18n.t("ruler.cancel"))})})}async renderMapTab(t){var h,p,u;const s=this.session.settlements[0],i=(s==null?void 0:s.mpti_q)??100,n=(s==null?void 0:s.mpti_r)??100,a=this.session.next_expansion_durations;t.innerHTML=`
      <div class="panel">
        <div class="panel-header">
          <h3>${this.i18n.t("map.title")}</h3>
          <div style="display:flex;gap:0.4rem;flex-wrap:wrap">
            <button class="btn btn-secondary" id="map-center-cap">${this.i18n.t("map.center_capital")} (${i}, ${n})</button>
            <button class="btn btn-secondary" id="map-zoom-in">+ Zoom</button>
            <button class="btn btn-secondary" id="map-zoom-out">- Zoom</button>
          </div>
        </div>
        <p style="font-size:0.86rem;color:var(--text-muted);margin-bottom:0.35rem">${this.i18n.t("map.stealth_notice")}</p>
        <p style="font-size:0.84rem;color:var(--text-muted);margin-top:0">${this.i18n.t("map.adjacent_only_notice")}</p>
        <div id="map-canvas-host"></div>
        <div id="tile-inspector" style="margin-top:0.9rem;padding-top:0.75rem;border-top:1px solid var(--border-stone)">
          ${this.i18n.t("map.click_hint")}
        </div>
      </div>
    `;const e=t.querySelector("#map-canvas-host"),o=t.querySelector("#tile-inspector"),l=async(d,v,b)=>{const g=await this.api.request("GET",`/map/viewport?min_q=${d-16}&max_q=${d+16}&min_r=${v-12}&max_r=${v+12}`);r.setTiles(g.tiles,b?d:void 0,b?v:void 0)},r=new q(e,d=>{var f;const v=this.i18n.t(`terrain.${d.terrain}`,d.terrain),b=d.ore_type?this.i18n.t(`resource.${d.ore_type}`,d.ore_type):null,g=a?this.formatDuration(a.build_seconds):"4h 00m";o.innerHTML=`
          <div>
            <strong>Hex (${d.q}, ${d.r})</strong> — <em>${this.escape(v)}</em>
            | Fertility: ${d.fertility} | Forest: ${d.forest_density} | Water: ${d.water_access}
            ${d.has_river?" | <strong>River</strong>":""}
            ${d.is_coastal?" | <strong>Coast</strong>":""}
            ${b?` | Ore: <strong>${this.escape(b)}</strong> (${d.ore_richness})`:""}
            | Owner: <strong>${d.owner_username?this.escape(d.owner_username):"—"}</strong> (${this.escape(d.tile_role)})
          </div>
          ${d.can_claim_adjacent?`
            <div style="margin-top:0.65rem;display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap">
              <button class="btn" id="btn-claim-tile">${this.i18n.t("map.claim_outpost")}</button>
              <span style="font-size:0.84rem;color:var(--text-muted)">${this.i18n.t("map.expansion_time_info")}: ${g}</span>
            </div>
          `:d.owner_user_id===null&&d.terrain!=="sea"&&d.terrain!=="border_mountain"?`<p style="margin:0.5rem 0 0;font-size:0.84rem;color:var(--accent-crimson)">${this.i18n.t("map.adjacent_only_notice")}</p>`:""}
        `,(f=o.querySelector("#btn-claim-tile"))==null||f.addEventListener("click",()=>{this.runAction(()=>this.api.request("POST","/map/claim",{tile_id:d.id,role:"outpost"}),this.i18n.t("ruler.task.expand_outpost"))})},(d,v)=>{l(d,v,!1)},{formatOwnerTooltip:d=>{const v=d.owner_avatar_media_id?`/api/media/${d.owner_avatar_media_id}`:"/icon.svg",b=d.is_capital?"map.tooltip_role_capital":d.tile_role==="city"?"map.tooltip_role_city":"map.tooltip_role_outpost",g=d.owner_rank?this.i18n.t(`rank.${d.owner_rank}`,d.owner_rank):"",f=d.owner_faction_tag?`[${this.escape(d.owner_faction_tag)}] `:"";return`
            <div class="map-tooltip-head">
              <img class="map-tooltip-avatar" src="${v}" alt="" />
              <div>
                <div style="font-weight:700;color:#f3d792">${f}${this.escape(d.owner_username||"")}</div>
                <div style="font-size:0.76rem;color:#d6c6a9">${this.escape(g)} · ${this.i18n.t(b)}</div>
              </div>
            </div>
            <div>${this.i18n.t("map.tooltip_points")}: <strong>${d.owner_score??0}</strong></div>
            <div>${this.i18n.t("map.tooltip_home")}: <strong>(${d.owner_capital_q??d.q}, ${d.owner_capital_r??d.r})</strong></div>
          `}});this.activeMapCanvas=r,(h=t.querySelector("#map-zoom-in"))==null||h.addEventListener("click",()=>r.adjustZoom(.22)),(p=t.querySelector("#map-zoom-out"))==null||p.addEventListener("click",()=>r.adjustZoom(-.22)),(u=t.querySelector("#map-center-cap"))==null||u.addEventListener("click",()=>void l(i,n,!0)),await l(i,n,!0)}async renderMilitaryTab(t){var e,o,l;const s=this.settlement,i=this.rules.troops||{},n=this.rules.defenses||{},a=await this.api.request("GET","/military/reports");t.innerHTML=`
      <div class="grid-2">
        <div class="panel">
          <h3>${this.i18n.t("military.barracks")}</h3>
          <div class="field">
            <label>Unit</label>
            <select id="mil-unit">${Object.keys(i).map(r=>`<option value="${r}">${this.escape(this.i18n.t(`troop.${r}`,r))}</option>`).join("")}</select>
          </div>
          <div class="field">
            <label>Count</label>
            <input id="mil-count" type="number" min="1" value="10" class="input" />
          </div>
          <button class="btn" id="btn-train">${this.i18n.t("military.barracks")}</button>
          <h4 style="margin-top:1rem">Active Army</h4>
          <ul>${s.troops.map(r=>`<li>${this.escape(this.i18n.t(`troop.${r.strp_unit_key}`,r.strp_unit_key))}: ${r.strp_available} (${r.strp_garrisoned} garrisoned)</li>`).join("")||"<li>—</li>"}</ul>
          <h4>${this.i18n.t("military.infirmary")}</h4>
          <ul>${s.infirmary.map(r=>`<li>${this.escape(this.i18n.t(`troop.${r.trinf_unit_key}`,r.trinf_unit_key))} x${r.trinf_count} — <span data-countdown-until="${r.trinf_recover_at}"></span></li>`).join("")||"<li>—</li>"}</ul>
        </div>
        <div class="panel">
          <h3>${this.i18n.t("military.defenses")}</h3>
          <div class="field">
            <label>Defense</label>
            <select id="def-key">${Object.keys(n).map(r=>`<option value="${r}">${this.escape(this.i18n.t(`defense.${r}`,r))}</option>`).join("")}</select>
          </div>
          <div class="field">
            <label>Target Tile ID (${s.tile_id})</label>
            <input id="def-tile" type="number" value="${s.tile_id}" class="input" />
          </div>
          <button class="btn" id="btn-build-def">${this.i18n.t("settlement.upgrade")}</button>
          <hr style="margin:1.2rem 0;border:none;border-top:1px solid var(--border-stone)" />
          <h3>${this.i18n.t("military.attack")}</h3>
          <div class="field">
            <label>Target Tile ID</label>
            <input id="att-tile" type="number" class="input" />
          </div>
          <div class="field">
            <label>Unit &amp; Count</label>
            <div style="display:flex;gap:0.5rem">
              <select id="att-unit">${Object.keys(i).map(r=>`<option value="${r}">${this.escape(this.i18n.t(`troop.${r}`,r))}</option>`).join("")}</select>
              <input id="att-count" type="number" min="1" value="5" class="input" />
            </div>
          </div>
          <button class="btn btn-danger" id="btn-dispatch-att">${this.i18n.t("military.attack")}</button>
        </div>
      </div>
      <div class="panel">
        <h3>${this.i18n.t("military.reports")}</h3>
        ${a.reports.length===0?'<p style="color:var(--text-muted)">—</p>':`
          <table><thead><tr><th>Winner</th><th>Looted Pocket Gold</th><th>Outpost Captured</th><th>Date</th></tr></thead>
          <tbody>${a.reports.map(r=>`
            <tr>
              <td>${this.escape(String(r.btlr_winner))}</td>
              <td>${(Number(r.btlr_looted_gold)/1e3).toFixed(1)}</td>
              <td>${Number(r.btlr_outpost_captured)===1?"Yes":"No"}</td>
              <td>${new Date(Number(r.btlr_occurred_at)*1e3).toLocaleString()}</td>
            </tr>
          `).join("")}</tbody></table>
        `}
      </div>
    `,(e=t.querySelector("#btn-train"))==null||e.addEventListener("click",()=>{const r=document.getElementById("mil-unit").value,h=Number(document.getElementById("mil-count").value);this.runAction(()=>this.api.request("POST","/military/train",{settlement_id:s.id,unit_key:r,count:h}),`+${h} ${this.i18n.t(`troop.${r}`,r)}`)}),(o=t.querySelector("#btn-build-def"))==null||o.addEventListener("click",()=>{const r=document.getElementById("def-key").value,h=Number(document.getElementById("def-tile").value);this.runAction(()=>this.api.request("POST","/military/defense",{settlement_id:s.id,tile_id:h,defense_key:r}),this.i18n.t(`defense.${r}`,r))}),(l=t.querySelector("#btn-dispatch-att"))==null||l.addEventListener("click",()=>{const r=Number(document.getElementById("att-tile").value),h=document.getElementById("att-unit").value,p=Number(document.getElementById("att-count").value);this.runAction(()=>this.api.request("POST","/military/attack",{settlement_id:s.id,target_tile_id:r,units:{[h]:p}}),this.i18n.t("military.attack"))})}async renderMarketTab(t){var n,a;const s=this.settlement,i=await this.api.request("GET","/market/offers");t.innerHTML=`
      <div class="grid-2">
        <div class="panel">
          <h3>${this.i18n.t("market.offers")}</h3>
          <div class="field"><label>Resource</label><input id="mk-res" value="grain" class="input" /></div>
          <div class="field"><label>Quantity</label><input id="mk-qty" type="number" value="50" class="input" /></div>
          <div class="field"><label>Unit Price (Gold, +/- 30%)</label><input id="mk-price" type="number" step="0.5" value="4" class="input" /></div>
          <div class="field">
            <label>Offer Type</label>
            <select id="mk-type"><option value="trade">Standard Trade</option><option value="sparsocken">${this.i18n.t("market.sparsocken")}</option></select>
          </div>
          <button class="btn" id="btn-create-offer">Post Offer</button>
        </div>
        <div class="panel">
          <h3>${this.i18n.t("market.offline_trader")}</h3>
          <div class="field"><label>Offline Player User ID</label><input id="tr-uid" type="number" class="input" /></div>
          <button class="btn" id="btn-send-trader">${this.i18n.t("market.offline_trader")}</button>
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
                <td>${this.escape(this.i18n.t(`resource.${String(e.mkof_resource_key)}`,String(e.mkof_resource_key)))}</td>
                <td>${(Number(e.mkof_quantity)/1e3).toFixed(1)}</td>
                <td>${(Number(e.mkof_unit_price_gold)/1e3).toFixed(2)}</td>
                <td>
                  ${e.mkof_offer_type==="trade"?`<button class="btn btn-buy-offer" data-oid="${e.mkof_id}">Buy</button>`:`<button class="btn btn-secondary btn-park-spar" data-oid="${e.mkof_id}">Park Gold</button>
                       <button class="btn btn-reclaim-spar" data-oid="${e.mkof_id}">Reclaim</button>`}
                </td>
              </tr>
            `).join("")||'<tr><td colspan="6">—</td></tr>'}
          </tbody>
        </table>
      </div>
    `,(n=t.querySelector("#btn-create-offer"))==null||n.addEventListener("click",()=>{this.runAction(()=>this.api.request("POST","/market/offers",{settlement_id:s.id,resource_key:document.getElementById("mk-res").value,quantity:Number(document.getElementById("mk-qty").value),unit_price_gold:Number(document.getElementById("mk-price").value),offer_type:document.getElementById("mk-type").value}),"Offer posted.")}),(a=t.querySelector("#btn-send-trader"))==null||a.addEventListener("click",()=>{const e=Number(document.getElementById("tr-uid").value);this.runAction(()=>this.api.request("POST","/traders/offline",{settlement_id:s.id,target_user_id:e}),"Offline trader returned!")}),t.querySelectorAll(".btn-buy-offer").forEach(e=>{e.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/market/accept",{settlement_id:s.id,offer_id:Number(e.dataset.oid)}),"Trade completed."))}),t.querySelectorAll(".btn-park-spar").forEach(e=>{e.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/market/sparsocken/park",{settlement_id:s.id,offer_id:Number(e.dataset.oid)}),"Gold parked."))}),t.querySelectorAll(".btn-reclaim-spar").forEach(e=>{e.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/market/sparsocken/reclaim",{settlement_id:s.id,offer_id:Number(e.dataset.oid)}),"Gold reclaimed."))})}async renderFactionsTab(t){var i,n,a;const s=await this.api.request("GET","/factions");t.innerHTML=`
      <div class="grid-2">
        <div class="panel">
          <h3>${this.i18n.t("faction.propose")}</h3>
          <div class="field"><label>Name</label><input id="fac-name" class="input" /></div>
          <div class="field"><label>Tag (2-10 chars)</label><input id="fac-tag" class="input" /></div>
          <button class="btn" id="btn-propose-fac">${this.i18n.t("faction.propose")}</button>
          <div style="margin-top:1rem;display:flex;gap:0.5rem;flex-wrap:wrap">
            <button class="btn btn-danger" id="btn-leave-fac">${this.i18n.t("faction.leave")}</button>
            <button class="btn btn-secondary" id="btn-dissolve-fac">${this.i18n.t("faction.vote_dissolve")}</button>
          </div>
        </div>
        <div class="panel">
          <h3>${this.i18n.t("nav.factions")}</h3>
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
              `).join("")||'<tr><td colspan="5">—</td></tr>'}
            </tbody>
          </table>
        </div>
      </div>
    `,(i=t.querySelector("#btn-propose-fac"))==null||i.addEventListener("click",()=>{this.runAction(()=>this.api.request("POST","/factions",{name:document.getElementById("fac-name").value,tag:document.getElementById("fac-tag").value}),"Faction proposed.")}),(n=t.querySelector("#btn-leave-fac"))==null||n.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/factions/leave"),"Left faction.")),(a=t.querySelector("#btn-dissolve-fac"))==null||a.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/factions/vote-dissolve"),"Vote recorded.")),t.querySelectorAll(".btn-join-fac").forEach(e=>{e.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST",`/factions/${e.dataset.fid}/join`),"Joined faction!"))})}async renderQuestsTab(t){var a,e,o;const s=this.settlement,i=await this.api.request("GET","/quests"),n=this.rules.research||{};t.innerHTML=`
      <div class="grid-2">
        <div class="panel">
          <h3>${this.i18n.t("nav.quests")}</h3>
          ${Object.entries(n).map(([l,r])=>`
            <div style="display:flex;justify-content:space-between;align-items:center;padding:0.45rem 0;border-bottom:1px solid var(--border-stone)">
              <span><strong>${this.escape(this.i18n.t(`research.${l}`,String(r.name||l)))}</strong></span>
              <button class="btn btn-start-tech" data-tk="${l}">${this.i18n.t("settlement.upgrade")}</button>
            </div>
          `).join("")}
        </div>
        <div class="panel">
          <h3>${this.i18n.t("ruler.hud_title")}</h3>
          <div style="display:flex;gap:0.5rem;flex-wrap:wrap;margin-bottom:1rem">
            <button class="btn btn-secondary" id="act-smith">${this.i18n.t("ruler.task.visit_legendary_smith")} (10m)</button>
            <button class="btn btn-secondary" id="act-church">${this.i18n.t("ruler.task.visit_church")} (15m)</button>
            <button class="btn btn-secondary" id="act-dipl">${this.i18n.t("ruler.task.diplomacy_mission")} (20m)</button>
          </div>
          ${i.quests.map(l=>`
            <div style="border:1px solid var(--border-stone);padding:0.7rem;border-radius:5px;margin-bottom:0.6rem">
              <strong>${this.escape(String(l.qdef_title_key))}</strong>
              <div style="margin-top:0.4rem"><button class="btn btn-adv-quest" data-qid="${l.qdef_id}">Advance Quest Step</button></div>
            </div>
          `).join("")||"<p>—</p>"}
        </div>
      </div>
    `,t.querySelectorAll(".btn-start-tech").forEach(l=>{l.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/research/start",{settlement_id:s.id,tech_key:l.dataset.tk}),"Research started!"))}),(a=t.querySelector("#act-smith"))==null||a.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/ruler/activity",{activity:"visit_legendary_smith"}),this.i18n.t("ruler.task.visit_legendary_smith"))),(e=t.querySelector("#act-church"))==null||e.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/ruler/activity",{activity:"visit_church"}),this.i18n.t("ruler.task.visit_church"))),(o=t.querySelector("#act-dipl"))==null||o.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/ruler/activity",{activity:"diplomacy_mission"}),this.i18n.t("ruler.task.diplomacy_mission"))),t.querySelectorAll(".btn-adv-quest").forEach(l=>{l.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST",`/quests/${l.dataset.qid}/advance`),"Quest step advanced!"))})}async renderMessagesTab(t){var n,a,e;const s=await this.api.request("GET","/messages"),i=this.selectedMessage;t.innerHTML=`
      <div class="grid-2">
        <div class="panel">
          <h3>${this.i18n.t("nav.messages")}</h3>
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
              `).join("")||'<tr><td colspan="4">—</td></tr>'}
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
    `,t.querySelectorAll(".btn-read-msg").forEach(o=>{o.addEventListener("click",async()=>{try{this.selectedMessage=await this.api.request("GET",`/messages/${o.dataset.mid}?lang=${encodeURIComponent(this.i18n.currentLocale())}`),this.showOriginalMessage=!1,this.render()}catch(l){this.toast(l.message,!0)}})}),(n=t.querySelector("#btn-toggle-orig"))==null||n.addEventListener("click",()=>{this.showOriginalMessage=!this.showOriginalMessage,this.render()}),(a=t.querySelector("#btn-claim-rw"))==null||a.addEventListener("click",o=>{const l=o.currentTarget.dataset.tok;this.runAction(async()=>{await this.api.request("POST","/rewards/claim",{token:l}),this.selectedMessage&&(this.selectedMessage.reward_claimed=!0)},this.i18n.t("messages.claim_reward"))}),(e=t.querySelector("#btn-send-msg"))==null||e.addEventListener("click",()=>{this.runAction(()=>this.api.request("POST","/messages",{recipient_user_id:Number(document.getElementById("msg-to").value),subject:document.getElementById("msg-subj").value,body:document.getElementById("msg-body").value,source_lang:this.i18n.currentLocale()}),"Message sent.")})}async renderRankingsTab(t){const s=await this.api.request("GET","/rankings");t.innerHTML=`
      <div class="panel">
        <h3>${this.i18n.t("nav.rankings")}</h3>
        <table>
          <thead><tr><th>#</th><th>Ruler</th><th>Rank</th><th>Score</th><th>Economy</th><th>Military</th><th>Tiles</th><th>Population</th></tr></thead>
          <tbody>
            ${s.rankings.map(i=>`
              <tr>
                <td>${i.rksn_rank_position}</td>
                <td>${this.escape(String(i.usac_username))}</td>
                <td>${this.escape(this.i18n.t(`rank.${String(i.uspr_rank_key)}`,String(i.uspr_rank_key)))}</td>
                <td><strong>${i.rksn_total_score}</strong></td>
                <td>${i.rksn_economy_score}</td>
                <td>${i.rksn_military_score}</td>
                <td>${i.rksn_territory_count}</td>
                <td>${i.rksn_population}</td>
              </tr>
            `).join("")||'<tr><td colspan="8">—</td></tr>'}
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
          <button class="btn" id="btn-upload-avatar" style="margin-top:0.65rem">${this.i18n.t("profile.avatar_upload")}</button>
        </div>
      </div>
    `,(i=t.querySelector("#prof-lang"))==null||i.addEventListener("change",async a=>{await this.i18n.load(a.target.value),this.render()}),(n=t.querySelector("#btn-upload-avatar"))==null||n.addEventListener("click",async()=>{var o;const e=(o=document.getElementById("avatar-file").files)==null?void 0:o[0];if(!e){this.toast("Select an image file first.",!0);return}await this.runAction(()=>this.api.uploadMedia(e,"avatar"),"Avatar stored in database BLOB!")})}async runAction(t,s){try{await t(),await this.refreshSession(),this.render(),this.toast(s)}catch(i){this.toast(i.message,!0)}}navButton(t,s){return`<button class="nav-btn${this.activeTab===t?" active":""}" data-tab="${t}">${this.i18n.t(s)}</button>`}escape(t){return t.replace(/[&<>"']/g,s=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"})[s]||s)}}const y=document.getElementById("app");y&&new x(y).boot();

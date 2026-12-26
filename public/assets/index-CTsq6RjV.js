var k=Object.defineProperty;var w=(b,t,e)=>t in b?k(b,t,{enumerable:!0,configurable:!0,writable:!0,value:e}):b[t]=e;var c=(b,t,e)=>w(b,typeof t!="symbol"?t+"":t,e);(function(){const t=document.createElement("link").relList;if(t&&t.supports&&t.supports("modulepreload"))return;for(const n of document.querySelectorAll('link[rel="modulepreload"]'))i(n);new MutationObserver(n=>{for(const a of n)if(a.type==="childList")for(const s of a.addedNodes)s.tagName==="LINK"&&s.rel==="modulepreload"&&i(s)}).observe(document,{childList:!0,subtree:!0});function e(n){const a={};return n.integrity&&(a.integrity=n.integrity),n.referrerPolicy&&(a.referrerPolicy=n.referrerPolicy),n.crossOrigin==="use-credentials"?a.credentials="include":n.crossOrigin==="anonymous"?a.credentials="omit":a.credentials="same-origin",a}function i(n){if(n.ep)return;n.ep=!0;const a=e(n);fetch(n.href,a)}})();class S{constructor(){c(this,"token");this.token=localStorage.getItem("everrond_token")}setToken(t){this.token=t,t?localStorage.setItem("everrond_token",t):localStorage.removeItem("everrond_token")}hasToken(){return this.token!==null&&this.token.length>0}async request(t,e,i){var o;const n={Accept:"application/json"};this.token&&(n.Authorization=`Bearer ${this.token}`),i!==void 0&&(n["Content-Type"]="application/json");const a=await fetch(`/api${e}`,{method:t,headers:n,body:i!==void 0?JSON.stringify(i):void 0}),s=await a.json();if(!a.ok||!s.ok)throw new Error(((o=s.error)==null?void 0:o.message)||`HTTP ${a.status}`);return s.data??{}}async uploadMedia(t,e){var o;const i=new FormData;i.append("file",t),i.append("category",e);const n={};this.token&&(n.Authorization=`Bearer ${this.token}`);const a=await fetch("/api/media/upload",{method:"POST",headers:n,body:i}),s=await a.json();if(!a.ok||!s.ok||!s.data)throw new Error(((o=s.error)==null?void 0:o.message)||"Upload failed");return s.data}}class x{constructor(t){c(this,"locale");c(this,"dict",{});this.api=t,this.locale=localStorage.getItem("everrond_locale")||"en"}currentLocale(){return this.locale}async load(t){const e=(t||this.locale||"en").toLowerCase();this.locale=e,localStorage.setItem("everrond_locale",e);try{const i=await this.api.request("GET",`/locales/${encodeURIComponent(e)}`);this.dict=i.messages||{}}catch{this.dict={}}}t(t,e){return this.dict[t]||e||t}}const q={sea:"#35607c",plains:"#9bb36b",forest:"#4f7a46",hills:"#a69668",mountain:"#7c7872",border_mountain:"#433f3b"};class T{constructor(t,e,i,n){c(this,"stage");c(this,"canvas");c(this,"tooltip");c(this,"ctx");c(this,"tiles",[]);c(this,"rulerPos",null);c(this,"selected",null);c(this,"hovered",null);c(this,"offsetX",0);c(this,"offsetY",0);c(this,"zoom",1);c(this,"hexRadius",24);c(this,"dragging",!1);c(this,"lastX",0);c(this,"lastY",0);c(this,"movedDistance",0);c(this,"onMouseMoveBound");c(this,"onMouseUpBound");c(this,"onResizeBound");this.onSelectTile=e,this.onViewportPan=i,this.tooltipFormatter=n,this.stage=document.createElement("div"),this.stage.className="map-stage",this.canvas=document.createElement("canvas"),this.canvas.className="hex-map-canvas",this.tooltip=document.createElement("div"),this.tooltip.className="map-tooltip",this.tooltip.style.display="none",this.stage.appendChild(this.canvas),this.stage.appendChild(this.tooltip),t.appendChild(this.stage);const a=this.canvas.getContext("2d");if(!a)throw new Error("2D Canvas context unavailable");this.ctx=a,this.syncCanvasDimensions(),this.onMouseMoveBound=s=>this.handleWindowMouseMove(s),this.onMouseUpBound=()=>this.handleWindowMouseUp(),this.onResizeBound=()=>{const s=this.pickCenterCoord();this.syncCanvasDimensions(),s?this.centerOn(s.q,s.r):this.render()},this.bindEvents()}destroy(){window.removeEventListener("mousemove",this.onMouseMoveBound),window.removeEventListener("mouseup",this.onMouseUpBound),window.removeEventListener("resize",this.onResizeBound)}setRulerPosition(t){this.rulerPos=t,this.render()}setTiles(t,e,i){this.tiles=t,this.syncCanvasDimensions(),e!==void 0&&i!==void 0?this.centerOn(e,i):this.render()}centerOn(t,e){const{x:i,y:n}=this.oddRToPixel(t,e,this.hexRadius*this.zoom);this.offsetX=this.canvas.width/2-i,this.offsetY=this.canvas.height/2-n,this.render()}adjustZoom(t,e,i){const n=this.zoom,a=Math.max(.55,Math.min(2.6,n+t));if(Math.abs(a-n)<1e-4)return;const s=e??this.canvas.width/2,o=i??this.canvas.height/2,l=a/n;this.offsetX=s-(s-this.offsetX)*l,this.offsetY=o-(o-this.offsetY)*l,this.zoom=a,this.render()}render(){const t=this.ctx;t.clearRect(0,0,this.canvas.width,this.canvas.height),t.fillStyle="#243c4d",t.fillRect(0,0,this.canvas.width,this.canvas.height);const e=this.hexRadius*this.zoom;for(const i of this.tiles){const{x:n,y:a}=this.oddRToPixel(i.q,i.r,e),s=n+this.offsetX,o=a+this.offsetY;s<-e*2||s>this.canvas.width+e*2||o<-e*2||o>this.canvas.height+e*2||this.drawHex(s,o,e,q[i.terrain]||"#8b8378",i)}this.drawRulerOverlay(e)}drawRulerOverlay(t){if(!this.rulerPos)return;const e=this.ctx,i=this.oddRToPixel(this.rulerPos.q,this.rulerPos.r,t);let n=i.x+this.offsetX,a=i.y+this.offsetY;if(this.rulerPos.is_moving&&this.rulerPos.target_q!==null&&this.rulerPos.target_r!==null){const g=this.oddRToPixel(this.rulerPos.target_q,this.rulerPos.target_r,t),$=g.x+this.offsetX,f=g.y+this.offsetY;e.save(),e.strokeStyle="#ffdf70",e.lineWidth=2.6,e.setLineDash([6,4]),e.beginPath(),e.moveTo(n,a),e.lineTo($,f),e.stroke(),e.restore(),n=(n+$)/2,a=(a+f)/2}const s=Math.max(9,t*.46);e.save(),e.beginPath(),e.arc(n,a-t*.15,s,0,Math.PI*2),e.fillStyle="#241a10",e.fill(),e.lineWidth=2.4,e.strokeStyle="#f8d35c",e.stroke();const o=s*1.15,l=s*.72,r=n,h=a-t*.15;e.fillStyle="#f8d35c",e.beginPath(),e.moveTo(r-o*.5,h+l*.45),e.lineTo(r-o*.5,h-l*.25),e.lineTo(r-o*.2,h+l*.08),e.lineTo(r,h-l*.5),e.lineTo(r+o*.2,h+l*.08),e.lineTo(r+o*.5,h-l*.25),e.lineTo(r+o*.5,h+l*.45),e.closePath(),e.fill();const p=this.tooltipFormatter.rulerLabel();e.font='bold 11px "Source Sans 3", sans-serif';const v=e.measureText(p).width+10,y=16,d=r-v/2,m=h+s+3;e.fillStyle="rgba(36, 26, 16, 0.9)",e.fillRect(d,m,v,y),e.strokeStyle="#f8d35c",e.lineWidth=1,e.strokeRect(d,m,v,y),e.fillStyle="#f8e6b4",e.textAlign="center",e.textBaseline="middle",e.fillText(p,r,m+y/2),e.restore()}drawHex(t,e,i,n,a){const s=this.ctx;s.beginPath();for(let o=0;o<6;o++){const l=Math.PI/180*(60*o-30),r=t+i*Math.cos(l),h=e+i*Math.sin(l);o===0?s.moveTo(r,h):s.lineTo(r,h)}s.closePath(),s.fillStyle=n,s.fill(),a.has_river&&(s.strokeStyle="#5da9d6",s.lineWidth=Math.max(2,i*.16),s.beginPath(),s.moveTo(t,e-i*.72),s.lineTo(t,e+i*.72),s.stroke()),a.owner_user_id!==null?(s.strokeStyle=a.is_own?"#f4d35e":"#c94a38",s.lineWidth=a.is_own?2.5:2,s.setLineDash([])):a.can_claim_adjacent?(s.strokeStyle="rgba(244, 211, 94, 0.85)",s.lineWidth=1.6,s.setLineDash([4,3])):(s.strokeStyle="rgba(32, 24, 16, 0.25)",s.lineWidth=1,s.setLineDash([])),s.stroke(),s.setLineDash([]),this.hovered&&this.hovered.id===a.id&&(s.strokeStyle="rgba(255, 255, 255, 0.65)",s.lineWidth=2,s.stroke()),this.selected&&this.selected.id===a.id&&(s.strokeStyle="#ffffff",s.lineWidth=3,s.stroke()),a.tile_role==="city"?(s.fillStyle=a.is_own?"#f4d35e":"#f2ded8",s.strokeStyle="#241b12",s.lineWidth=1.5,s.fillRect(t-i*.36,e-i*.3,i*.72,i*.6),s.strokeRect(t-i*.36,e-i*.3,i*.72,i*.6)):a.tile_role==="outpost"&&(s.fillStyle=a.is_own?"#f4d35e":"#e07a5f",s.strokeStyle="#241b12",s.lineWidth=1.2,s.beginPath(),s.arc(t,e,i*.28,0,Math.PI*2),s.fill(),s.stroke())}syncCanvasDimensions(){const t=this.canvas.getBoundingClientRect(),e=Math.max(640,Math.floor(t.width||this.stage.clientWidth||window.innerWidth-64)),i=Math.max(480,Math.floor(t.height||window.innerHeight-285));(this.canvas.width!==e||this.canvas.height!==i)&&(this.canvas.width=e,this.canvas.height=i)}oddRToPixel(t,e,i){const n=i*Math.sqrt(3)*(t+(e&1)*.5),a=i*1.5*e;return{x:n,y:a}}canvasCoordsFromEvent(t){const e=this.canvas.getBoundingClientRect(),i=this.canvas.width/Math.max(1,e.width),n=this.canvas.height/Math.max(1,e.height);return{x:(t.clientX-e.left)*i,y:(t.clientY-e.top)*n}}findTileAtPixel(t,e){const i=this.hexRadius*this.zoom;let n=null,a=i*1.05;for(const s of this.tiles){const{x:o,y:l}=this.oddRToPixel(s.q,s.r,i),r=Math.hypot(t-(o+this.offsetX),e-(l+this.offsetY));r<a&&(a=r,n=s)}return n}updateHoverTooltip(t){if(!t||t.owner_user_id===null||t.tile_role==="wild"){this.tooltip.style.display="none";return}const e=this.hexRadius*this.zoom,{x:i,y:n}=this.oddRToPixel(t.q,t.r,e),a=this.canvas.getBoundingClientRect(),s=a.width/Math.max(1,this.canvas.width),o=a.height/Math.max(1,this.canvas.height),l=(i+this.offsetX)*s,r=(n+this.offsetY-e*1.15)*o;this.tooltip.innerHTML=this.tooltipFormatter.formatOwnerTooltip(t),this.tooltip.style.display="block",this.tooltip.style.left=`${Math.max(12,Math.min(a.width-230,l-105))}px`,this.tooltip.style.top=`${Math.max(8,r-this.tooltip.offsetHeight-8)}px`}bindEvents(){this.canvas.addEventListener("mousedown",t=>{this.dragging=!0,this.lastX=t.clientX,this.lastY=t.clientY,this.movedDistance=0,this.tooltip.style.display="none"}),window.addEventListener("mousemove",this.onMouseMoveBound),window.addEventListener("mouseup",this.onMouseUpBound),window.addEventListener("resize",this.onResizeBound),this.canvas.addEventListener("mousemove",t=>{var n;if(this.dragging)return;const e=this.canvasCoordsFromEvent(t),i=this.findTileAtPixel(e.x,e.y);(i==null?void 0:i.id)!==((n=this.hovered)==null?void 0:n.id)&&(this.hovered=i,this.render()),this.updateHoverTooltip(i)}),this.canvas.addEventListener("mouseleave",()=>{this.hovered=null,this.tooltip.style.display="none",this.render()}),this.canvas.addEventListener("wheel",t=>{t.preventDefault();const e=this.canvasCoordsFromEvent(t),i=t.deltaY<0?.16:-.16;this.adjustZoom(i,e.x,e.y),this.updateHoverTooltip(this.hovered)},{passive:!1}),this.canvas.addEventListener("click",t=>{if(this.movedDistance>8)return;const e=this.canvasCoordsFromEvent(t),i=this.findTileAtPixel(e.x,e.y);i&&(this.selected=i,this.render(),this.onSelectTile(i))})}handleWindowMouseMove(t){if(!this.dragging)return;const e=t.clientX-this.lastX,i=t.clientY-this.lastY;this.lastX=t.clientX,this.lastY=t.clientY,this.offsetX+=e,this.offsetY+=i,this.movedDistance+=Math.hypot(e,i),this.render()}handleWindowMouseUp(){if(this.dragging&&(this.dragging=!1,this.movedDistance>60)){const t=this.pickCenterCoord();t&&this.onViewportPan(t.q,t.r)}}pickCenterCoord(){const t=this.hexRadius*this.zoom,e=this.canvas.width/2,i=this.canvas.height/2;let n=null,a=1/0;for(const s of this.tiles){const{x:o,y:l}=this.oddRToPixel(s.q,s.r,t),r=Math.hypot(e-(o+this.offsetX),i-(l+this.offsetY));r<a&&(a=r,n=s)}return n?{q:n.q,r:n.r}:null}}class E{constructor(t){c(this,"api",new S);c(this,"i18n",new x(this.api));c(this,"root");c(this,"session",null);c(this,"settlement",null);c(this,"rules",{});c(this,"activeTab","settlement");c(this,"authMode","login");c(this,"selectedMessage",null);c(this,"showOriginalMessage",!1);c(this,"activeMapCanvas",null);c(this,"accelerateTarget",null);c(this,"hudCollapsed",!1);c(this,"serverOffsetSec",0);this.root=t}async boot(){"serviceWorker"in navigator&&navigator.serviceWorker.register("/sw.js").catch(()=>{}),await this.i18n.load();try{this.rules=await this.api.request("GET","/rules")}catch{this.rules={}}if(this.api.hasToken())try{await this.refreshSession()}catch{this.api.setToken(null)}window.setInterval(()=>this.tickLiveCountdowns(),1e3),window.setInterval(()=>{this.session&&this.refreshLiveHudOnly()},15e3),this.render()}async refreshLiveHudOnly(){try{if(await this.refreshSession(),!this.session||!this.settlement)return;const t=document.getElementById("world-status-bar");t&&(t.innerHTML=this.buildWorldStatusHtml(),this.bindLogoutButton());const e=document.getElementById("resource-strip");e&&(e.innerHTML=this.buildResourceStripHtml());const i=document.getElementById("ruler-hud-host");i&&this.renderRulerHud(i),this.activeMapCanvas&&this.activeMapCanvas.setRulerPosition(this.session.ruler_position??null),this.tickLiveCountdowns()}catch{}}nowServerSec(){return Math.floor(Date.now()/1e3)+this.serverOffsetSec}async refreshSession(){this.session=await this.api.request("GET","/auth/me"),this.session.server_time&&(this.serverOffsetSec=this.session.server_time-Math.floor(Date.now()/1e3));const t=this.session.settlements[0];t&&(this.settlement=await this.api.request("GET",`/settlements/${t.setl_id}`))}toast(t,e=!1){const i=document.querySelector(".toast");i&&i.remove();const n=document.createElement("div");n.className=`toast${e?" error":""}`,n.textContent=t,document.body.appendChild(n),window.setTimeout(()=>n.remove(),4200)}formatDuration(t){const e=Math.max(0,Math.floor(t)),i=Math.floor(e/3600),n=Math.floor(e%3600/60),a=e%60;return i>0?`${i}h ${String(n).padStart(2,"0")}m ${String(a).padStart(2,"0")}s`:`${String(n).padStart(2,"0")}:${String(a).padStart(2,"0")}`}tickLiveCountdowns(){const t=this.nowServerSec();document.querySelectorAll("[data-countdown-until]").forEach(e=>{const i=Number(e.dataset.countdownUntil||0),n=Math.max(0,i-t);e.textContent=n>0?this.formatDuration(n):"00:00"})}buildWorldStatusHtml(){const t=this.settlement,e=this.session.profile,i=t.world_clock;return`
      <span class="status-chip">${this.escape(this.session.username)} (${this.escape(this.i18n.t(`rank.${e.uspr_rank_key}`,e.uspr_rank_key))})</span>
      <span class="status-chip">${this.i18n.t("clock.season")}: ${this.escape(this.i18n.t(`season.${i.season}`,i.season))} | ${this.i18n.t("clock.weather")}: ${this.escape(this.i18n.t(`weather.${i.weather}`,i.weather))}</span>
      <span class="status-chip">${this.i18n.t("settlement.pocket_gold")}: <strong>${t.gold_pocket.toFixed(1)}</strong></span>
      <span class="status-chip">${this.i18n.t("settlement.vault_gold")}: <strong>${t.gold_vault.toFixed(1)}</strong></span>
      <span class="status-chip">${this.i18n.t("settlement.tick_bank")}: <strong>${e.uspr_tick_minutes}</strong></span>
      <button class="btn btn-secondary" id="btn-logout">${this.i18n.t("auth.logout")}</button>
    `}buildResourceStripHtml(){const t=this.settlement;return`
      <span class="res-pill"><strong>${this.i18n.t("settlement.population")}:</strong> ${t.population.toFixed(0)}/${t.housing_capacity}</span>
      <span class="res-pill"><strong>${this.i18n.t("settlement.happiness")}:</strong> ${t.happiness}%</span>
      <span class="res-pill"><strong>${this.i18n.t("settlement.water")}:</strong> ${t.water_satisfaction}%</span>
      ${Object.entries(t.resources).map(([e,i])=>`
        <span class="res-pill${i.paused?" paused":""}" title="${i.paused?"Storage full - production paused":""}">
          <strong>${this.escape(this.i18n.t(`resource.${e}`,e))}:</strong> ${i.amount.toFixed(0)}/${i.cap.toFixed(0)}
        </span>
      `).join("")}
    `}bindLogoutButton(){var t;(t=this.root.querySelector("#btn-logout"))==null||t.addEventListener("click",()=>{this.api.setToken(null),this.session=null,this.settlement=null,this.render()})}render(){if(this.activeMapCanvas&&(this.activeMapCanvas.destroy(),this.activeMapCanvas=null),!this.session||!this.settlement){this.renderAuth();return}this.root.innerHTML=`
      <header class="topbar">
        <div>
          <h1 class="brand-title">${this.i18n.t("app.title")}</h1>
        </div>
        <div class="world-status" id="world-status-bar">
          ${this.buildWorldStatusHtml()}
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
      <section class="resource-strip" id="resource-strip">
        ${this.buildResourceStripHtml()}
      </section>
      <main class="main-container" id="tab-content"></main>
      <div id="ruler-hud-host"></div>
      <div id="modal-host"></div>
    `,this.bindLogoutButton(),this.root.querySelectorAll("#main-nav .nav-btn").forEach(e=>{e.addEventListener("click",()=>{this.activeTab=e.dataset.tab,this.render()})});const t=this.root.querySelector("#tab-content");switch(this.activeTab){case"settlement":this.renderSettlementTab(t);break;case"town_hall":this.renderTownHallTab(t);break;case"map":this.renderMapTab(t);break;case"military":this.renderMilitaryTab(t);break;case"market":this.renderMarketTab(t);break;case"factions":this.renderFactionsTab(t);break;case"quests":this.renderQuestsTab(t);break;case"messages":this.renderMessagesTab(t);break;case"rankings":this.renderRankingsTab(t);break;case"profile":this.renderProfileTab(t);break}this.renderRulerHud(this.root.querySelector("#ruler-hud-host")),this.renderAccelerateModal(this.root.querySelector("#modal-host")),this.tickLiveCountdowns()}renderAuth(){var t,e,i;this.root.innerHTML=`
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
    `,(t=this.root.querySelector("#auth-lang"))==null||t.addEventListener("change",async n=>{const a=n.target.value;await this.i18n.load(a),this.render()}),(e=this.root.querySelector("#toggle-auth-mode"))==null||e.addEventListener("click",()=>{this.authMode=this.authMode==="login"?"register":"login",this.render()}),(i=this.root.querySelector("#auth-form"))==null||i.addEventListener("submit",async n=>{var o,l;n.preventDefault();const a=document.getElementById("f-user").value,s=document.getElementById("f-pass").value;try{if(this.authMode==="login"){const r=await this.api.request("POST","/auth/login",{username:a,password:s});this.api.setToken(r.token)}else{const r=((o=document.getElementById("f-email"))==null?void 0:o.value)||"",h=((l=document.getElementById("f-multi"))==null?void 0:l.checked)||!1,p=await this.api.request("POST","/auth/register",{username:a,password:s,email:r,declare_multi_account:h,locale:this.i18n.currentLocale()});if(p.multi_pending_approval){this.toast("Shared-IP account created! Verify your email and await GM approval.");return}this.api.setToken(p.token)}await this.refreshSession(),this.render()}catch(r){this.toast(r.message,!0)}})}renderSettlementTab(t){var a;const e=this.settlement,i=this.rules.buildings||{},n=((a=e.buildings.house)==null?void 0:a.level)??0;t.innerHTML=`
      ${n<=0?`<div class="notice-banner">${this.i18n.t("settlement.no_house_hint")}</div>`:""}

      <div class="panel">
        <div class="panel-header">
          <h3>${this.i18n.t("settlement.build_queue")} (${e.building_queue.length}/10)</h3>
        </div>
        ${e.building_queue.length===0?`<p style="color:var(--text-muted)">${this.i18n.t("settlement.queue_empty")}</p>`:`
          <table>
            <thead><tr><th>${this.i18n.t("settlement.buildings_heading").split(" ")[0]}</th><th>${this.i18n.t("settlement.level")}</th><th>${this.i18n.t("modal.accel_remaining")}</th><th></th></tr></thead>
            <tbody>
              ${e.building_queue.map(s=>`
                <tr>
                  <td><strong>${this.escape(this.i18n.t(`building.${s.bdqu_building_key}`,s.bdqu_building_key))}</strong></td>
                  <td>${this.i18n.t("settlement.level")} ${s.bdqu_target_level}</td>
                  <td><span data-countdown-until="${s.bdqu_finish_at}">--:--</span></td>
                  <td style="display:flex;gap:0.4rem;justify-content:flex-end">
                    <button class="btn btn-xs btn-accel-q" data-qid="${s.bdqu_id}">${this.i18n.t("settlement.accelerate")}</button>
                    <button class="btn btn-xs btn-danger btn-cancel-q" data-qid="${s.bdqu_id}">${this.i18n.t("settlement.cancel_refund")}</button>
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
          ${Object.entries(i).map(([s,o])=>{const l=e.buildings[s]||{level:0,wage_percent:100,active_recipe:null,active_workers:0},r=!!o.is_extraction,h=o.recipes||null,p=this.i18n.t(`building.${s}`,s);return`
              <div style="border:1px solid var(--border-stone);border-radius:6px;padding:0.8rem;background:#fffdf8">
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:0.45rem">
                  <strong>${this.escape(p)}</strong>
                  <span>${this.i18n.t("settlement.level")} ${l.level}</span>
                </div>
                ${r?`
                  <div class="field">
                    <label>${this.i18n.t("settlement.wage_slider")}: ${l.wage_percent}% (${this.i18n.t("settlement.workers")}: ${l.active_workers})</label>
                    <div style="display:flex;gap:0.4rem">
                      <input type="range" min="0" max="150" step="10" value="${l.wage_percent}" class="wage-range" data-bkey="${s}" style="flex:1" />
                      <button class="btn btn-secondary btn-set-wage" data-bkey="${s}">${this.i18n.t("settlement.set")}</button>
                    </div>
                  </div>
                `:""}
                ${h?`
                  <div class="field">
                    <label>${this.i18n.t("settlement.recipe")}</label>
                    <div style="display:flex;gap:0.4rem">
                      <select class="recipe-select" data-bkey="${s}">
                        ${Object.keys(h).map(u=>`<option value="${u}"${l.active_recipe===u?" selected":""}>${this.escape(this.i18n.t(`recipe.${u}`,u))}</option>`).join("")}
                      </select>
                      <button class="btn btn-secondary btn-set-recipe" data-bkey="${s}">${this.i18n.t("settlement.set")}</button>
                    </div>
                  </div>
                `:""}
                <button class="btn btn-upgrade" data-bkey="${s}" style="width:100%">${this.i18n.t("settlement.upgrade")} -> ${this.i18n.t("settlement.level")} ${l.level+1}</button>
              </div>
            `}).join("")}
        </div>
      </div>
    `,t.querySelectorAll(".btn-upgrade").forEach(s=>{s.addEventListener("click",()=>{const o=s.dataset.bkey;this.runAction(()=>this.api.request("POST",`/settlements/${e.id}/buildings/upgrade`,{building_key:o}),`${this.i18n.t(`building.${o}`,o)} -> ${this.i18n.t("settlement.build_queue")}`)})}),t.querySelectorAll(".btn-accel-q").forEach(s=>{s.addEventListener("click",()=>{const o=Number(s.dataset.qid),l=e.building_queue.find(r=>r.bdqu_id===o)||null;this.accelerateTarget=l,this.renderAccelerateModal(this.root.querySelector("#modal-host"))})}),t.querySelectorAll(".btn-cancel-q").forEach(s=>{s.addEventListener("click",()=>{const o=Number(s.dataset.qid);this.runAction(()=>this.api.request("DELETE",`/settlements/${e.id}/buildings/queue/${o}`),this.i18n.t("settlement.cancel_refund"))})}),t.querySelectorAll(".btn-set-wage").forEach(s=>{s.addEventListener("click",()=>{const o=s.dataset.bkey,l=t.querySelector(`.wage-range[data-bkey="${o}"]`),r=Number((l==null?void 0:l.value)||100);this.runAction(()=>this.api.request("POST",`/settlements/${e.id}/buildings/wage`,{building_key:o,wage_percent:r}),`${this.i18n.t("settlement.wage_slider")}: ${r}%`)})}),t.querySelectorAll(".btn-set-recipe").forEach(s=>{s.addEventListener("click",()=>{const o=s.dataset.bkey,l=t.querySelector(`.recipe-select[data-bkey="${o}"]`),r=(l==null?void 0:l.value)||"";this.runAction(()=>this.api.request("POST",`/settlements/${e.id}/buildings/recipe`,{building_key:o,recipe_key:r}),this.i18n.t(`recipe.${r}`,r))})})}renderTownHallTab(t){var n,a,s,o,l;const e=this.settlement,i=this.session.profile.uspr_tick_minutes;t.innerHTML=`
      <div class="panel">
        <div class="panel-header">
          <h2>${this.i18n.t("townhall.title")}</h2>
        </div>
        <div class="grid-2">
          <div>
            <h3>${this.i18n.t("townhall.treasury_section")}</h3>
            <div class="field">
              <label>${this.i18n.t("settlement.tax_rate")} (${e.tax_rate}%)</label>
              <div style="display:flex;gap:0.5rem">
                <input id="tax-input" type="number" min="0" max="40" value="${e.tax_rate}" class="input" />
                <button class="btn" id="btn-save-tax">${this.i18n.t("settlement.save")}</button>
              </div>
            </div>
            <div class="field">
              <label>${this.i18n.t("settlement.vault_gold")} (${this.i18n.t("settlement.pocket_gold")}: ${e.gold_pocket.toFixed(1)} | ${this.i18n.t("settlement.vault_gold")}: ${e.gold_vault.toFixed(1)})</label>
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
    `,(n=t.querySelector("#btn-save-tax"))==null||n.addEventListener("click",()=>{const r=Number(document.getElementById("tax-input").value);this.runAction(()=>this.api.request("POST",`/settlements/${e.id}/tax`,{tax_rate:r}),`${this.i18n.t("settlement.tax_rate")}: ${r}%`)}),(a=t.querySelector("#btn-vault-dep"))==null||a.addEventListener("click",()=>{const r=Number(document.getElementById("vault-amt").value);this.runAction(()=>this.api.request("POST",`/settlements/${e.id}/vault/deposit`,{amount:r}),this.i18n.t("settlement.vault_deposit"))}),(s=t.querySelector("#btn-vault-wd"))==null||s.addEventListener("click",()=>{const r=Number(document.getElementById("vault-amt").value);this.runAction(()=>this.api.request("POST",`/settlements/${e.id}/vault/withdraw`,{amount:r}),this.i18n.t("settlement.vault_withdraw"))}),(o=t.querySelector("#btn-tick-prod"))==null||o.addEventListener("click",()=>{const r=Number(document.getElementById("tick-mins").value);this.runAction(()=>this.api.request("POST",`/settlements/${e.id}/ticks/spend`,{minutes:r,target:"production"}),this.i18n.t("settlement.spend_ticks_prod"))}),(l=t.querySelector("#btn-tick-build"))==null||l.addEventListener("click",()=>{const r=Number(document.getElementById("tick-mins").value);this.runAction(()=>this.api.request("POST",`/settlements/${e.id}/ticks/spend`,{minutes:r,target:"construction"}),this.i18n.t("settlement.spend_ticks_build"))})}renderAccelerateModal(t){var r,h,p;const e=this.accelerateTarget;if(!e||!this.session||!this.settlement){t.innerHTML="";return}const i=this.session.profile.uspr_tick_minutes,n=Math.max(0,e.bdqu_finish_at-this.nowServerSec()),a=Math.max(1,Math.ceil(n/60)),s=Math.min(i,a),o=this.i18n.t(`building.${e.bdqu_building_key}`,e.bdqu_building_key);t.innerHTML=`
      <div class="modal-backdrop" id="accel-backdrop">
        <div class="modal-card">
          <h3>${this.i18n.t("modal.accel_title")}</h3>
          <p><strong>${this.escape(o)}</strong> (${this.i18n.t("settlement.level")} ${e.bdqu_target_level})</p>
          <p style="font-size:0.9rem">
            ${this.i18n.t("modal.accel_remaining")}: <strong data-countdown-until="${e.bdqu_finish_at}">${this.formatDuration(n)}</strong><br/>
            ${this.i18n.t("modal.accel_available")}: <strong>${i} min</strong>
          </p>
          <div class="field">
            <label for="accel-min-input">${this.i18n.t("modal.accel_minutes_label")}</label>
            <input id="accel-min-input" type="number" min="1" max="${Math.max(1,i)}" value="${Math.max(1,s)}" class="input" />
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
    `,t.querySelectorAll(".accel-preset").forEach(u=>{u.addEventListener("click",()=>{const v=Math.max(1,Math.min(i,Number(u.dataset.val||1)));document.getElementById("accel-min-input").value=String(v)})});const l=()=>{this.accelerateTarget=null,t.innerHTML=""};(r=t.querySelector("#btn-accel-close"))==null||r.addEventListener("click",l),(h=t.querySelector("#accel-backdrop"))==null||h.addEventListener("click",u=>{u.target===u.currentTarget&&l()}),(p=t.querySelector("#btn-accel-confirm"))==null||p.addEventListener("click",async()=>{const u=Number(document.getElementById("accel-min-input").value),v=this.settlement.id;this.accelerateTarget=null,await this.runAction(()=>this.api.request("POST",`/settlements/${v}/ticks/spend`,{minutes:u,target:"construction"}),`${this.i18n.t("settlement.accelerate")}: -${u} min`)})}renderRulerHud(t){var a;if(!this.session){t.innerHTML="";return}const e=this.session.ruler_tasks||[],i=this.session.active_marches||[],n=this.nowServerSec();t.innerHTML=`
      <aside class="ruler-hud">
        <div class="ruler-hud-header">
          <span>${this.i18n.t("ruler.hud_title")} (${e.length}/10)</span>
          <button class="btn btn-xs btn-secondary" id="btn-toggle-hud">${this.hudCollapsed?"+":"−"}</button>
        </div>
        ${this.hudCollapsed?"":`
          <div class="ruler-hud-body">
            ${e.length===0&&i.length===0?`<div style="color:#c8baa2">${this.i18n.t("ruler.idle")}</div>`:""}
            ${e.map((s,o)=>{const l=s.phase??(s.started_at>n?"queued":s.travel_until>n?s.task_type==="expand_outpost"?"traveling":"active":"building"),r=l==="queued"?this.i18n.t("ruler.phase_queued"):l==="traveling"?this.i18n.t("ruler.phase_travel"):l==="building"?this.i18n.t("ruler.phase_building"):this.i18n.t("ruler.phase_work"),h=l==="queued"?s.started_at:l==="traveling"?s.travel_until:s.finish_at,p=this.i18n.t(`ruler.task.${s.task_type}`,s.task_type),u=s.payload.q,v=s.payload.r,y=u!==void 0&&v!==void 0?` (${u}, ${v})`:"";return`
                <div class="ruler-task-row">
                  <div>
                    <div><strong>#${o+1} ${this.escape(p)}${y}</strong></div>
                    <div style="font-size:0.78rem;color:#d6c6a9">
                      ${this.escape(r)}: <span data-countdown-until="${h}">${this.formatDuration(h-n)}</span>
                      ${l==="traveling"?` (Total: <span data-countdown-until="${s.finish_at}">${this.formatDuration(s.finish_at-n)}</span>)`:""}
                    </div>
                  </div>
                  <button class="btn btn-xs btn-danger btn-cancel-rtask" data-tid="${s.id}">${this.i18n.t("ruler.cancel")}</button>
                </div>
              `}).join("")}
            ${i.map(s=>`
              <div class="ruler-task-row">
                <div>
                  <div><strong>${this.i18n.t("ruler.task.attack")} -> ${this.escape(s.target_username||"?")}</strong> (${s.target_q??"?"}, ${s.target_r??"?"})</div>
                  <div style="font-size:0.78rem;color:#d6c6a9">
                    <span data-countdown-until="${s.arrive_at}">${this.formatDuration(s.arrive_at-n)}</span>
                  </div>
                </div>
                <button class="btn btn-xs btn-danger btn-cancel-march" data-mid="${s.id}">${this.i18n.t("ruler.cancel")}</button>
              </div>
            `).join("")}
          </div>
        `}
      </aside>
    `,(a=t.querySelector("#btn-toggle-hud"))==null||a.addEventListener("click",()=>{this.hudCollapsed=!this.hudCollapsed,this.renderRulerHud(t)}),t.querySelectorAll(".btn-cancel-rtask").forEach(s=>{s.addEventListener("click",()=>{const o=Number(s.dataset.tid);this.runAction(()=>this.api.request("POST",`/ruler/activity/${o}/cancel`),this.i18n.t("ruler.cancel"))})}),t.querySelectorAll(".btn-cancel-march").forEach(s=>{s.addEventListener("click",()=>{const o=Number(s.dataset.mid);this.runAction(()=>this.api.request("POST",`/military/marches/${o}/cancel`),this.i18n.t("ruler.cancel"))})})}async renderMapTab(t){var p,u,v,y;const e=this.session.settlements[0],i=(e==null?void 0:e.mpti_q)??100,n=(e==null?void 0:e.mpti_r)??100,a=this.session.ruler_position??null,s=this.session.next_expansion_durations;t.innerHTML=`
      <div class="panel" style="margin-bottom:0.5rem">
        <div class="panel-header">
          <h3>${this.i18n.t("map.title")}</h3>
          <div style="display:flex;gap:0.4rem;flex-wrap:wrap">
            <button class="btn btn-secondary" id="map-center-cap">${this.i18n.t("map.center_capital")} (${i}, ${n})</button>
            ${a?`<button class="btn btn-secondary" id="map-center-ruler">${this.i18n.t("map.center_ruler")} (${a.q}, ${a.r})</button>`:""}
            <button class="btn btn-secondary" id="map-zoom-in">+ Zoom</button>
            <button class="btn btn-secondary" id="map-zoom-out">- Zoom</button>
          </div>
        </div>
        <p style="font-size:0.84rem;color:var(--text-muted);margin:0 0 0.5rem">${this.i18n.t("map.stealth_notice")} ${this.i18n.t("map.adjacent_only_notice")}</p>
        <div id="map-canvas-host"></div>
        <div id="tile-inspector" style="margin-top:0.75rem;padding-top:0.65rem;border-top:1px solid var(--border-stone)">
          ${this.i18n.t("map.click_hint")}
        </div>
      </div>
    `;const o=t.querySelector("#map-canvas-host"),l=t.querySelector("#tile-inspector"),r=async(d,m,g)=>{var f;const $=await this.api.request("GET",`/map/viewport?min_q=${d-26}&max_q=${d+26}&min_r=${m-18}&max_r=${m+18}`);h.setTiles($.tiles,g?d:void 0,g?m:void 0),h.setRulerPosition(((f=this.session)==null?void 0:f.ruler_position)??null)},h=new T(o,d=>{var f;const m=this.i18n.t(`terrain.${d.terrain}`,d.terrain),g=d.ore_type?this.i18n.t(`resource.${d.ore_type}`,d.ore_type):null,$=s?this.formatDuration(s.build_seconds):"4h 00m";l.innerHTML=`
          <div>
            <strong>Hex (${d.q}, ${d.r})</strong> — <em>${this.escape(m)}</em>
            | Fertility: ${d.fertility} | Forest: ${d.forest_density} | Water: ${d.water_access}
            ${d.has_river?" | <strong>River</strong>":""}
            ${d.is_coastal?" | <strong>Coast</strong>":""}
            ${g?` | Ore: <strong>${this.escape(g)}</strong> (${d.ore_richness})`:""}
            | Owner: <strong>${d.owner_username?this.escape(d.owner_username):"—"}</strong> (${this.escape(d.tile_role)})
          </div>
          ${d.can_claim_adjacent?`
            <div style="margin-top:0.65rem;display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap">
              <button class="btn" id="btn-claim-tile">${this.i18n.t("map.claim_outpost")}</button>
              <span style="font-size:0.84rem;color:var(--text-muted)">${this.i18n.t("map.expansion_time_info")}: ${$}</span>
            </div>
          `:d.owner_user_id===null&&d.terrain!=="sea"&&d.terrain!=="border_mountain"?`<p style="margin:0.5rem 0 0;font-size:0.84rem;color:var(--accent-crimson)">${this.i18n.t("map.adjacent_only_notice")}</p>`:""}
        `,(f=l.querySelector("#btn-claim-tile"))==null||f.addEventListener("click",()=>{this.runAction(()=>this.api.request("POST","/map/claim",{tile_id:d.id,role:"outpost"}),this.i18n.t("ruler.task.expand_outpost"))})},(d,m)=>{r(d,m,!1)},{rulerLabel:()=>this.i18n.t("ruler.marker","Ruler"),formatOwnerTooltip:d=>{const m=d.owner_avatar_media_id?`/api/media/${d.owner_avatar_media_id}`:"/icon.svg",g=d.is_capital?"map.tooltip_role_capital":d.tile_role==="city"?"map.tooltip_role_city":"map.tooltip_role_outpost",$=d.owner_rank?this.i18n.t(`rank.${d.owner_rank}`,d.owner_rank):"",f=d.owner_faction_tag?`[${this.escape(d.owner_faction_tag)}] `:"";return`
            <div class="map-tooltip-head">
              <img class="map-tooltip-avatar" src="${m}" alt="" />
              <div>
                <div style="font-weight:700;color:#f3d792">${f}${this.escape(d.owner_username||"")}</div>
                <div style="font-size:0.76rem;color:#d6c6a9">${this.escape($)} · ${this.i18n.t(g)}</div>
              </div>
            </div>
            <div>${this.i18n.t("map.tooltip_points")}: <strong>${d.owner_score??0}</strong></div>
            <div>${this.i18n.t("map.tooltip_home")}: <strong>(${d.owner_capital_q??d.q}, ${d.owner_capital_r??d.r})</strong></div>
          `}});this.activeMapCanvas=h,(p=t.querySelector("#map-zoom-in"))==null||p.addEventListener("click",()=>h.adjustZoom(.22)),(u=t.querySelector("#map-zoom-out"))==null||u.addEventListener("click",()=>h.adjustZoom(-.22)),(v=t.querySelector("#map-center-cap"))==null||v.addEventListener("click",()=>void r(i,n,!0)),(y=t.querySelector("#map-center-ruler"))==null||y.addEventListener("click",()=>{var m;const d=(m=this.session)==null?void 0:m.ruler_position;d&&r(d.q,d.r,!0)}),await r(i,n,!0)}async renderMilitaryTab(t){var s,o,l;const e=this.settlement,i=this.rules.troops||{},n=this.rules.defenses||{},a=await this.api.request("GET","/military/reports");t.innerHTML=`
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
          <ul>${e.troops.map(r=>`<li>${this.escape(this.i18n.t(`troop.${r.strp_unit_key}`,r.strp_unit_key))}: ${r.strp_available} (${r.strp_garrisoned} garrisoned)</li>`).join("")||"<li>—</li>"}</ul>
          <h4>${this.i18n.t("military.infirmary")}</h4>
          <ul>${e.infirmary.map(r=>`<li>${this.escape(this.i18n.t(`troop.${r.trinf_unit_key}`,r.trinf_unit_key))} x${r.trinf_count} — <span data-countdown-until="${r.trinf_recover_at}"></span></li>`).join("")||"<li>—</li>"}</ul>
        </div>
        <div class="panel">
          <h3>${this.i18n.t("military.defenses")}</h3>
          <div class="field">
            <label>Defense</label>
            <select id="def-key">${Object.keys(n).map(r=>`<option value="${r}">${this.escape(this.i18n.t(`defense.${r}`,r))}</option>`).join("")}</select>
          </div>
          <div class="field">
            <label>Target Tile ID (${e.tile_id})</label>
            <input id="def-tile" type="number" value="${e.tile_id}" class="input" />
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
    `,(s=t.querySelector("#btn-train"))==null||s.addEventListener("click",()=>{const r=document.getElementById("mil-unit").value,h=Number(document.getElementById("mil-count").value);this.runAction(()=>this.api.request("POST","/military/train",{settlement_id:e.id,unit_key:r,count:h}),`+${h} ${this.i18n.t(`troop.${r}`,r)}`)}),(o=t.querySelector("#btn-build-def"))==null||o.addEventListener("click",()=>{const r=document.getElementById("def-key").value,h=Number(document.getElementById("def-tile").value);this.runAction(()=>this.api.request("POST","/military/defense",{settlement_id:e.id,tile_id:h,defense_key:r}),this.i18n.t(`defense.${r}`,r))}),(l=t.querySelector("#btn-dispatch-att"))==null||l.addEventListener("click",()=>{const r=Number(document.getElementById("att-tile").value),h=document.getElementById("att-unit").value,p=Number(document.getElementById("att-count").value);this.runAction(()=>this.api.request("POST","/military/attack",{settlement_id:e.id,target_tile_id:r,units:{[h]:p}}),this.i18n.t("military.attack"))})}async renderMarketTab(t){var n,a;const e=this.settlement,i=await this.api.request("GET","/market/offers");t.innerHTML=`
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
            ${i.offers.map(s=>`
              <tr>
                <td>${this.escape(String(s.mkof_offer_type))}</td>
                <td>${this.escape(String(s.seller_username))}</td>
                <td>${this.escape(this.i18n.t(`resource.${String(s.mkof_resource_key)}`,String(s.mkof_resource_key)))}</td>
                <td>${(Number(s.mkof_quantity)/1e3).toFixed(1)}</td>
                <td>${(Number(s.mkof_unit_price_gold)/1e3).toFixed(2)}</td>
                <td>
                  ${s.mkof_offer_type==="trade"?`<button class="btn btn-buy-offer" data-oid="${s.mkof_id}">Buy</button>`:`<button class="btn btn-secondary btn-park-spar" data-oid="${s.mkof_id}">Park Gold</button>
                       <button class="btn btn-reclaim-spar" data-oid="${s.mkof_id}">Reclaim</button>`}
                </td>
              </tr>
            `).join("")||'<tr><td colspan="6">—</td></tr>'}
          </tbody>
        </table>
      </div>
    `,(n=t.querySelector("#btn-create-offer"))==null||n.addEventListener("click",()=>{this.runAction(()=>this.api.request("POST","/market/offers",{settlement_id:e.id,resource_key:document.getElementById("mk-res").value,quantity:Number(document.getElementById("mk-qty").value),unit_price_gold:Number(document.getElementById("mk-price").value),offer_type:document.getElementById("mk-type").value}),"Offer posted.")}),(a=t.querySelector("#btn-send-trader"))==null||a.addEventListener("click",()=>{const s=Number(document.getElementById("tr-uid").value);this.runAction(()=>this.api.request("POST","/traders/offline",{settlement_id:e.id,target_user_id:s}),"Offline trader returned!")}),t.querySelectorAll(".btn-buy-offer").forEach(s=>{s.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/market/accept",{settlement_id:e.id,offer_id:Number(s.dataset.oid)}),"Trade completed."))}),t.querySelectorAll(".btn-park-spar").forEach(s=>{s.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/market/sparsocken/park",{settlement_id:e.id,offer_id:Number(s.dataset.oid)}),"Gold parked."))}),t.querySelectorAll(".btn-reclaim-spar").forEach(s=>{s.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/market/sparsocken/reclaim",{settlement_id:e.id,offer_id:Number(s.dataset.oid)}),"Gold reclaimed."))})}async renderFactionsTab(t){var i,n,a;const e=await this.api.request("GET","/factions");t.innerHTML=`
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
              ${e.factions.map(s=>`
                <tr>
                  <td>[${this.escape(String(s.fact_tag))}]</td>
                  <td>${this.escape(String(s.fact_name))}</td>
                  <td>${this.escape(String(s.fact_status))}</td>
                  <td>${s.member_count}/5+</td>
                  <td><button class="btn btn-join-fac" data-fid="${s.fact_id}">${this.i18n.t("faction.join")}</button></td>
                </tr>
              `).join("")||'<tr><td colspan="5">—</td></tr>'}
            </tbody>
          </table>
        </div>
      </div>
    `,(i=t.querySelector("#btn-propose-fac"))==null||i.addEventListener("click",()=>{this.runAction(()=>this.api.request("POST","/factions",{name:document.getElementById("fac-name").value,tag:document.getElementById("fac-tag").value}),"Faction proposed.")}),(n=t.querySelector("#btn-leave-fac"))==null||n.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/factions/leave"),"Left faction.")),(a=t.querySelector("#btn-dissolve-fac"))==null||a.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/factions/vote-dissolve"),"Vote recorded.")),t.querySelectorAll(".btn-join-fac").forEach(s=>{s.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST",`/factions/${s.dataset.fid}/join`),"Joined faction!"))})}async renderQuestsTab(t){var a,s,o;const e=this.settlement,i=await this.api.request("GET","/quests"),n=this.rules.research||{};t.innerHTML=`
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
    `,t.querySelectorAll(".btn-start-tech").forEach(l=>{l.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/research/start",{settlement_id:e.id,tech_key:l.dataset.tk}),"Research started!"))}),(a=t.querySelector("#act-smith"))==null||a.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/ruler/activity",{activity:"visit_legendary_smith"}),this.i18n.t("ruler.task.visit_legendary_smith"))),(s=t.querySelector("#act-church"))==null||s.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/ruler/activity",{activity:"visit_church"}),this.i18n.t("ruler.task.visit_church"))),(o=t.querySelector("#act-dipl"))==null||o.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST","/ruler/activity",{activity:"diplomacy_mission"}),this.i18n.t("ruler.task.diplomacy_mission"))),t.querySelectorAll(".btn-adv-quest").forEach(l=>{l.addEventListener("click",()=>void this.runAction(()=>this.api.request("POST",`/quests/${l.dataset.qid}/advance`),"Quest step advanced!"))})}async renderMessagesTab(t){var n,a,s;const e=await this.api.request("GET","/messages"),i=this.selectedMessage;t.innerHTML=`
      <div class="grid-2">
        <div class="panel">
          <h3>${this.i18n.t("nav.messages")}</h3>
          <table>
            <thead><tr><th>From</th><th>Subject</th><th>Lang</th><th></th></tr></thead>
            <tbody>
              ${e.messages.map(o=>`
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
    `,t.querySelectorAll(".btn-read-msg").forEach(o=>{o.addEventListener("click",async()=>{try{this.selectedMessage=await this.api.request("GET",`/messages/${o.dataset.mid}?lang=${encodeURIComponent(this.i18n.currentLocale())}`),this.showOriginalMessage=!1,this.render()}catch(l){this.toast(l.message,!0)}})}),(n=t.querySelector("#btn-toggle-orig"))==null||n.addEventListener("click",()=>{this.showOriginalMessage=!this.showOriginalMessage,this.render()}),(a=t.querySelector("#btn-claim-rw"))==null||a.addEventListener("click",o=>{const l=o.currentTarget.dataset.tok;this.runAction(async()=>{await this.api.request("POST","/rewards/claim",{token:l}),this.selectedMessage&&(this.selectedMessage.reward_claimed=!0)},this.i18n.t("messages.claim_reward"))}),(s=t.querySelector("#btn-send-msg"))==null||s.addEventListener("click",()=>{this.runAction(()=>this.api.request("POST","/messages",{recipient_user_id:Number(document.getElementById("msg-to").value),subject:document.getElementById("msg-subj").value,body:document.getElementById("msg-body").value,source_lang:this.i18n.currentLocale()}),"Message sent.")})}async renderRankingsTab(t){const e=await this.api.request("GET","/rankings");t.innerHTML=`
      <div class="panel">
        <h3>${this.i18n.t("nav.rankings")}</h3>
        <table>
          <thead><tr><th>#</th><th>Ruler</th><th>Rank</th><th>Score</th><th>Economy</th><th>Military</th><th>Tiles</th><th>Population</th></tr></thead>
          <tbody>
            ${e.rankings.map(i=>`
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
    `}renderProfileTab(t){var i,n;const e=this.session.profile;t.innerHTML=`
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
          ${e.uspr_avatar_media_id?`<img src="/api/media/${e.uspr_avatar_media_id}" alt="Avatar" style="width:96px;height:96px;object-fit:cover;border-radius:8px;border:2px solid var(--accent-gold);margin-bottom:0.75rem" />`:""}
          <input id="avatar-file" type="file" accept="image/png,image/jpeg,image/webp" class="input" />
          <button class="btn" id="btn-upload-avatar" style="margin-top:0.65rem">${this.i18n.t("profile.avatar_upload")}</button>
        </div>
      </div>
    `,(i=t.querySelector("#prof-lang"))==null||i.addEventListener("change",async a=>{await this.i18n.load(a.target.value),this.render()}),(n=t.querySelector("#btn-upload-avatar"))==null||n.addEventListener("click",async()=>{var o;const s=(o=document.getElementById("avatar-file").files)==null?void 0:o[0];if(!s){this.toast("Select an image file first.",!0);return}await this.runAction(()=>this.api.uploadMedia(s,"avatar"),"Avatar stored in database BLOB!")})}async runAction(t,e){try{await t(),await this.refreshSession(),this.render(),this.toast(e)}catch(i){this.toast(i.message,!0)}}navButton(t,e){return`<button class="nav-btn${this.activeTab===t?" active":""}" data-tab="${t}">${this.i18n.t(e)}</button>`}escape(t){return t.replace(/[&<>"']/g,e=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"})[e]||e)}}const _=document.getElementById("app");_&&new E(_).boot();

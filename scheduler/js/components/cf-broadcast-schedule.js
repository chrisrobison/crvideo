// cf-broadcast-schedule — the SCHEDULE tab: "Broadcast Schedule".
//
// The RESOLVED schedule of a channel (channels/<id>/schedule.json, written by
// channels/publish.php). Pure model and render helpers live in
// broadcast-schedule/*.js.

import { baseComponentCSS, escapeHtml, toast } from "../utils.js";
import { channelAdminApi, scheduleFileApi } from "../admin-api.js";
import { TOPICS, publish, subscribe } from "../../../js/bus.js";
import { icon, uiKitCSS, safeHttpUrl, wireImgFallback } from "./ui-kit.js";
import {
  DAY_MS, WEEK_HOUR_PX, tzParts, zonedEpoch, dayStart, addDays, mondayOf,
  fmtDayLong, fmtMD, fmtDayMD, fmtStamp, ymd, tzName, agoLabel, buildModel, compareModels,
} from "./broadcast-schedule/broadcast-schedule-model.js";
import {
  renderDayHtml, renderRundownHtml, renderWeekHtml, renderInspectorHtml,
  renderCompareHtml, renderPublishDialogHtml,
} from "./broadcast-schedule/broadcast-schedule-render.js";

class CfBroadcastSchedule extends HTMLElement {
  constructor() {
    super();
    this._channels = [];
    this._chId = null;
    this._loading = true;
    this._error = null;
    this._pub = null; // model of live schedule.json
    this._prev = undefined; // model of schedule.json.bak (undefined = not loaded, null = none)
    this._prop = null; // model of the compiled preview
    this._propMeta = null; // { at, params }
    this._viewVer = "published";
    this._cmpMode = "preview";
    this._view = "day";
    this._tzMode = "channel";
    this._focus = Date.now();
    this._preset = "today";
    this._selKey = null;
    this._tab = "details";
    this._announcements = null;
    this._compiling = false;
    this._loadedAt = 0;
    this._loadGen = 0;
    this._annGen = 0;
    this._prevGen = 0;
    this._compileGen = 0;
  }

  connectedCallback() {
    this._ctl = new AbortController();
    if (!this.shadowRoot) {
      this.attachShadow({ mode: "open" });
      this._render();
      wireImgFallback(this.shadowRoot);
    }
    // Come back to a stale view -> refresh the live schedule (cheap static read).
    subscribe(TOPICS.APP_VIEW_STATE, ({ data }) => {
      if (data?.view === "schedule" && this._chId && Date.now() - this._loadedAt > 60000) this._loadChannel(this._chId, { keepProposal: true });
    }, { signal: this._ctl.signal });
    if (!this._channels.length) this._boot();
  }

  disconnectedCallback() { this._ctl?.abort(); }

  async _boot() {
    try {
      this._channels = (await channelAdminApi.list()).filter((c) => !c.hidden);
      const first = this._channels.find((c) => c.has_programming) || this._channels[0];
      if (first) await this._loadChannel(first.id);
      else this._loading = false;
    } catch (e) {
      this._error = e.message;
      this._loading = false;
    }
    this._renderAll();
  }

  _channel() { return this._channels.find((c) => c.id === this._chId) || null; }
  _model() { return this._viewVer === "proposed" && this._prop ? this._prop : this._pub; }

  /** IANA zone for the current mode. Channel zone = its first programming block's, else the browser's. */
  _tz() {
    if (this._tzMode === "UTC") return "UTC";
    const local = Intl.DateTimeFormat().resolvedOptions().timeZone || "UTC";
    if (this._tzMode === "local") return local;
    return this._channel()?.programming_blocks?.[0]?.recurrence?.timezone || local;
  }

  async _loadChannel(id, { keepProposal = false } = {}) {
    const gen = ++this._loadGen;
    this._annGen++;
    this._prevGen++;
    this._compileGen++;
    this._chId = id;
    this._loading = true;
    this._error = null;
    this._compiling = false;
    if (!keepProposal) { this._prop = null; this._propMeta = null; this._viewVer = "published"; this._cmpMode = "preview"; }
    this._prev = undefined;
    this._announcements = null;
    this._selKey = null;
    this._renderAll();
    try {
      const [sched, meta] = await Promise.all([scheduleFileApi.schedule(id), scheduleFileApi.meta(id).catch(() => ({}))]);
      if (gen !== this._loadGen) return;
      const anchor = Date.parse(meta?.anchor || "") || Date.parse(sched?._publish?.window?.start || "") || 0;
      this._pub = buildModel(sched, anchor);
      this._loadedAt = Date.now();
    } catch (e) {
      if (gen !== this._loadGen) return;
      this._pub = null;
      this._error = e.message;
    }
    this._loading = false;
    // Land on today if the live window covers it; otherwise on the window's first day.
    const now = Date.now();
    if (this._pub && (now < this._pub.windowStart || now >= this._pub.windowEnd)) { this._focus = this._pub.windowStart; this._preset = "custom"; }
    else if (this._preset === "custom" && this._pub) this._preset = "today";
    this._renderAll();
    this._scrollNow();
  }

  // ---------- skeleton ----------

  _render() {
    this.shadowRoot.innerHTML = `
      <style>
        ${baseComponentCSS}
        ${uiKitCSS}
        .workspace{ grid-template-columns:270px minmax(0,1fr) 420px; }
        .centercol{ display:flex; flex-direction:column; gap:14px; min-height:0; min-width:0; }
        .centercol > .panel{ flex:1 1 0; }
        .centercol > .panel.cmp{ flex:0 0 auto; max-height:44%; }
        .left-body{ padding:14px; display:flex; flex-direction:column; gap:6px; overflow:auto; flex:1; }
        .left-body h3{ margin:0 0 6px; font-size:14.5px; font-weight:700; display:flex; align-items:center; gap:8px; }
        .left-body .lbl{ font-size:13px; font-weight:650; margin-bottom:2px; }
        .navitem{ display:flex; justify-content:flex-start; align-items:center; gap:11px; padding:10px 12px; border-radius:10px; cursor:pointer; color:var(--text); font-size:14px; border:0; background:transparent; width:100%; text-align:left; font-weight:500; }
        .navitem svg{ color:var(--text-muted); }
        .navitem:hover{ background:rgba(255,255,255,.05); }
        .navitem.on{ background:rgba(74,127,216,.32); box-shadow:inset 0 0 0 1px var(--accent-line); }
        .navitem.on svg{ color:#fff; }
        .hr{ height:1px; background:var(--border-soft); margin:10px 0; }
        .ver{ display:flex; gap:11px; padding:9px 10px; border-radius:10px; cursor:pointer; align-items:flex-start; border:1px solid transparent; }
        .ver:hover{ background:rgba(255,255,255,.04); }
        .ver.on{ border-color:var(--accent-line); background:rgba(74,127,216,.14); }
        .ver.off{ opacity:.55; cursor:default; }
        .ver .dot{ width:10px; height:10px; border-radius:50%; margin-top:5px; flex-shrink:0; }
        .ver b{ font-size:14.5px; }
        .ver small{ display:block; color:var(--text-muted); font-size:12.5px; line-height:1.4; }
        .ver .pill{ margin-left:auto; font-size:11px; padding:1px 9px; }
        .bar{ display:flex; align-items:center; gap:10px; padding:12px 14px; border-bottom:1px solid var(--border-soft); flex-wrap:wrap; }
        .bar .icon{ width:34px; height:34px; }
        .rangepill{ display:flex; align-items:center; gap:9px; background:var(--panel-2); border:1px solid var(--border); border-radius:10px; padding:7px 14px; font-weight:600; font-size:14px; white-space:nowrap; }
        .bar .seg{ margin-left:auto; }
        .dayhead{ display:flex; align-items:center; gap:12px; padding:12px 18px 6px; }
        .dayhead h2{ margin:0; font-size:19px; font-weight:750; flex:1; }
        .tzsel{ width:auto; background-color:transparent; border:0; color:var(--text-muted); font-size:13px; padding-right:24px; }
        .daystrip{ display:flex; gap:6px; padding:2px 18px 8px; }
        .daystrip button{ flex:1; padding:5px 0; font-size:12px; background:transparent; border:1px solid var(--border-soft); color:var(--text-muted); flex-direction:column; gap:0; line-height:1.25; }
        .daystrip button.on{ background:var(--accent-soft); border-color:var(--accent-line); color:#fff; }
        .daystrip button.today b{ color:var(--accent-hi); }
        .sched-scroll{ flex:1; min-height:0; overflow:auto; padding:2px 14px 12px 8px; }
        .row{ display:grid; grid-template-columns:78px minmax(0,1fr); align-items:center; gap:10px; margin:5px 0; }
        .row .t{ text-align:right; color:var(--text-muted); font-size:13px; }
        .card{ display:flex; align-items:center; gap:12px; border:1px solid; border-radius:10px; padding:7px 14px 7px 8px; cursor:pointer; min-width:0; position:relative; }
        .card.program{ min-height:54px; }
        .card.bump,.card.filler{ min-height:40px; background:linear-gradient(90deg,#263a66,#1f2f55); border-color:#3f5f9c; color:#e3ecff; }
        .card.filler{ background:linear-gradient(90deg,#1d2a4d,#18233f); border-color:#344f86; }
        .card.sel{ outline:2px solid #fff; outline-offset:-1px; box-shadow:0 0 0 3px rgba(74,127,216,.5); }
        .card.past{ opacity:.55; }
        .card .thumb{ width:76px; height:44px; border-radius:6px; }
        .card .ico{ width:44px; height:28px; display:grid; place-items:center; flex-shrink:0; opacity:.9; }
        .card .tx{ flex:1; min-width:0; }
        .card .tx b{ display:block; font-size:15px; font-weight:700; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .card.bump .tx b,.card.filler .tx b{ font-size:13.5px; }
        .card .tx span:not(.onair){ display:block; font-size:12.5px; opacity:.85; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .card .dur{ font-variant-numeric:tabular-nums; font-size:13.5px; opacity:.95; }
        .onair{ font-size:10.5px; font-weight:800; letter-spacing:.06em; background:var(--live); color:#fff; padding:2px 7px; border-radius:6px; margin-right:6px; }
        .nowrow .t{ color:#ff9d9d; font-weight:700; }

        .weekwrap{ flex:1; min-height:0; overflow:auto; }
        .wgrid{ display:grid; grid-template-columns:62px repeat(7, minmax(88px,1fr)); min-width:720px; }
        .wgrid .corner,.wgrid .wh{ position:sticky; top:0; z-index:4; height:46px; background:linear-gradient(180deg,#171c38,#141933); border-bottom:1px solid var(--border); display:flex; flex-direction:column; align-items:center; justify-content:center; font-size:12px; color:var(--text-muted); border-left:1px solid var(--border-soft); }
        .wgrid .wh b{ color:var(--text); font-size:13px; }
        .wgrid .wh.today b{ color:var(--accent-hi); }
        .wgrid .corner{ border-left:0; }
        .wtimes{ position:relative; }
        .wtimes span{ position:absolute; right:8px; transform:translateY(-50%); font-size:11px; color:var(--text-muted); white-space:nowrap; }
        .wcol{ position:relative; border-left:1px solid var(--border-soft); background-image:repeating-linear-gradient(to bottom, transparent 0, transparent calc(${WEEK_HOUR_PX}px - 1px), rgba(255,255,255,.045) calc(${WEEK_HOUR_PX}px - 1px), rgba(255,255,255,.045) ${WEEK_HOUR_PX}px); }
        .wblk{ position:absolute; left:2px; right:2px; border:1px solid; border-radius:7px; padding:3px 6px; overflow:hidden; cursor:pointer; text-align:center; display:flex; flex-direction:column; justify-content:center; line-height:1.15; }
        .wblk b{ font-size:12px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .wblk span{ font-size:11px; opacity:.9; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .wblk.sel{ outline:2px solid #fff; outline-offset:-1px; z-index:3; }
        .wnow{ position:absolute; left:0; right:0; height:2px; background:var(--live); z-index:2; pointer-events:none; }

        table.rd{ width:100%; border-collapse:collapse; font-size:13px; }
        table.rd th{ position:sticky; top:0; background:#151a35; text-align:left; padding:9px 12px; color:var(--text-muted); font-weight:600; font-size:12px; border-bottom:1px solid var(--border); z-index:2; }
        table.rd td{ padding:8px 12px; border-bottom:1px solid var(--border-soft); white-space:nowrap; max-width:340px; overflow:hidden; text-overflow:ellipsis; }
        table.rd tr{ cursor:pointer; }
        table.rd tr:hover td{ background:rgba(74,127,216,.08); }
        table.rd tr.sel td{ background:rgba(74,127,216,.22); }
        table.rd tr.past td{ opacity:.5; }
        table.rd tr.now td{ background:rgba(239,68,68,.12); }

        .insp-top{ display:flex; gap:14px; padding:0 16px 12px; }
        .insp-top .pic{ position:relative; width:46%; aspect-ratio:16/10; border-radius:11px; overflow:hidden; background:#05070f; border:1px solid var(--border); flex-shrink:0; cursor:pointer; }
        .insp-top .pic .thumb{ width:100%; height:100%; border-radius:0; }
        .insp-top .pic .play{ position:absolute; inset:0; display:grid; place-items:center; }
        .insp-top .pic .play span{ width:50px; height:50px; border-radius:50%; background:rgba(15,18,40,.72); border:2px solid rgba(255,255,255,.85); display:grid; place-items:center; }
        .insp-top .pic.bumpic{ display:grid; place-items:center; background:linear-gradient(135deg,#263a66,#1b2a4f); color:#b8cdf5; cursor:default; }
        .insp-top h3{ margin:0; font-size:20px; font-weight:750; }
        .insp-top .ep{ font-size:13.5px; color:var(--text-muted); margin-top:4px; }
        .insp-top .meta{ display:flex; align-items:center; gap:8px; margin-top:8px; color:var(--text-muted); font-size:13px; }
        .insp-top .pill{ margin-top:8px; }
        .insp-body{ padding:6px 16px 14px; overflow:auto; flex:1; min-height:0; }
        .insp-tabs{ margin:0 16px 4px; }
        .tabs.insp-tabs button{ padding:7px 2px; white-space:nowrap; font-size:12px; min-width:0; }
        .annrow{ background:rgba(10,13,28,.5); border:1px solid var(--border); border-radius:10px; padding:10px 12px; margin-top:10px; font-size:13px; line-height:1.5; }
        .annrow audio{ width:100%; margin-top:8px; }

        .cmp-head{ display:flex; align-items:center; gap:12px; padding:12px 16px 6px; }
        .cmp-head h2{ margin:0; font-size:17px; font-weight:750; display:flex; align-items:center; gap:10px; }
        .cmp-head p{ margin:2px 0 0; color:var(--text-muted); font-size:13px; }
        .cmp-head .pills{ margin-left:auto; display:flex; gap:8px; }
        .cmp-table{ overflow:auto; max-height:136px; margin:6px 14px 0; border:1px solid var(--border); border-radius:10px; }
        .cmp-table table{ width:100%; border-collapse:collapse; font-size:13px; }
        .cmp-table th{ position:sticky; top:0; background:#171c38; text-align:left; padding:8px 12px; color:var(--text-muted); font-weight:600; z-index:2; }
        .cmp-table td{ padding:7px 12px; border-top:1px solid var(--border-soft); vertical-align:middle; }
        .cmp-table tr.changed td{ background:rgba(74,127,216,.2); }
        .cmp-table tr.added td{ background:rgba(34,197,94,.1); }
        .cmp-table tr.removed td{ background:rgba(239,68,68,.1); }
        .cmp-table .cell{ display:flex; gap:10px; align-items:center; min-width:0; }
        .cmp-table .cell .thumb{ width:44px; height:28px; border-radius:5px; }
        .cmp-table .cell b{ display:block; font-size:13px; }
        .cmp-table .cell span{ display:block; font-size:12px; color:var(--text-muted); max-width:240px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .cmp-foot{ display:flex; align-items:center; gap:10px; padding:12px 16px; color:var(--text-muted); font-size:13px; }
        .cmp-foot .spacer{ flex:1; }
        .dim{ color:var(--text-muted); }
      </style>
      <div class="page-head">
        <div class="head-ico">${icon("calendarPlay", 34)}</div>
        <div><h1>Broadcast Schedule</h1><p>Resolved schedule with actual episodes, continuity, and filler. Preview changes and publish to go live.</p></div>
      </div>
      <div class="workspace">
        <section class="panel left"></section>
        <div class="centercol">
          <section class="panel main"></section>
          <section class="panel cmp"></section>
        </div>
        <section class="panel insp"></section>
      </div>
      <dialog class="pub-dlg"></dialog>
    `;
  }

  _renderAll() {
    this._renderLeft();
    this._renderMain();
    this._renderCompare();
    this._renderInspector();
  }

  // ---------- left ----------

  _renderLeft() {
    const left = this.shadowRoot.querySelector(".left");
    if (!this._channels.length) { left.innerHTML = `<div class="empty">${this._error ? escapeHtml(this._error) : this._loading ? "Loading…" : "No channels."}</div>`; return; }
    const tz = this._tz();
    const m = this._pub;
    const todayStart = dayStart(Date.now(), tz);
    const wk = mondayOf(this._focus, tz);
    const thisWk = mondayOf(Date.now(), tz);
    const preset = this._preset === "custom" ? "custom" : wk === thisWk ? (this._view !== "week" && dayStart(this._focus, tz) === todayStart ? "today" : "week") : wk === addDays(thisWk, 7, tz) ? "next" : "custom";
    const WD_LABELS = ["Today", "This Week", "Next Week", "Custom Range"];
    const PRESET_KEYS = ["today", "week", "next", "custom"];
    left.innerHTML = `
      <div class="left-body">
        <div class="lbl">Channel</div>
        <select class="ch-pick">${this._channels.map((c) => `<option value="${escapeHtml(c.id)}" ${c.id === this._chId ? "selected" : ""}>${escapeHtml(c.name)}</option>`).join("")}</select>
        <div style="height:6px"></div>
        ${PRESET_KEYS.map((k, i) => `<button class="navitem ${preset === k ? "on" : ""}" data-preset="${k}">${icon("calendar", 18)} ${WD_LABELS[i]}</button>`).join("")}
        ${preset === "custom" ? `<input type="date" class="custom-date" value="${ymd(this._focus, tz)}" style="margin:4px 0 0">` : ""}
        <div class="hr"></div>
        <h3>${icon("layers", 18)} Schedule Versions</h3>
        <div class="ver ${this._viewVer === "published" ? "on" : ""}" data-ver="published">
          <span class="dot" style="background:var(--good);box-shadow:0 0 8px var(--good)"></span>
          <div><b>Published</b><small>${m ? `Live schedule.json${m.generatedAt ? `<br>Generated ${escapeHtml(fmtStamp(m.generatedAt, tz))}` : ""}<br>${escapeHtml(fmtMD(m.windowStart, tz))} – ${escapeHtml(fmtMD(m.windowEnd - 1, tz))}` : "Not available"}</small></div>
        </div>
        <div class="ver ${this._viewVer === "proposed" ? "on" : ""} ${this._prop ? "" : "off"}" data-ver="proposed">
          <span class="dot" style="background:var(--accent-hi);box-shadow:0 0 8px var(--accent-hi)"></span>
          <div><b>Proposed</b><small>${this._prop ? `Compiled ${agoLabel(this._propMeta.at)}<br>${escapeHtml(fmtMD(this._prop.windowStart, tz))} – ${escapeHtml(fmtMD(this._prop.windowEnd - 1, tz))}` : "Not compiled yet.<br>Use Compile Preview."}</small></div>
          <span class="pill" data-tone="accent">Draft</span>
        </div>
        <div class="hr"></div>
        <h3>${icon("swap", 18)} Compare</h3>
        <button class="navitem ${this._cmpMode === "preview" ? "on" : ""}" data-cmp="preview">${icon("swap", 18)} Preview Changes</button>
        <button class="navitem ${this._cmpMode === "history" ? "on" : ""}" data-cmp="history">${icon("history", 18)} Change History</button>
      </div>`;
    left.querySelector(".ch-pick").addEventListener("change", (e) => this._loadChannel(e.target.value));
    left.querySelectorAll("[data-preset]").forEach((b) => b.addEventListener("click", () => this._setPreset(b.dataset.preset)));
    left.querySelector(".custom-date")?.addEventListener("change", (e) => {
      if (!e.target.value) return;
      const [y, mo, d] = e.target.value.split("-").map(Number);
      this._focus = zonedEpoch(y, mo, d, 12, 0, tz);
      this._preset = "custom";
      this._renderAll();
    });
    left.querySelectorAll("[data-ver]").forEach((b) => b.addEventListener("click", () => {
      if (b.dataset.ver === "proposed" && !this._prop) return;
      this._viewVer = b.dataset.ver;
      this._selKey = null;
      this._renderAll();
    }));
    left.querySelectorAll("[data-cmp]").forEach((b) => b.addEventListener("click", async () => {
      this._cmpMode = b.dataset.cmp;
      if (this._cmpMode === "history" && this._prev === undefined && this._chId) {
        const chId = this._chId;
        const gen = ++this._prevGen;
        try {
          const j = await scheduleFileApi.previousSchedule(chId);
          const meta = j ? await scheduleFileApi.meta(chId).catch(() => ({})) : {};
          if (gen !== this._prevGen || chId !== this._chId) return;
          this._prev = j ? buildModel(j, Date.parse(meta.anchor || "") || this._pub?.anchorMs || 0) : null;
        } catch {
          if (gen !== this._prevGen || chId !== this._chId) return;
          this._prev = null;
        }
      }
      this._renderLeft();
      this._renderCompare();
    }));
  }

  _setPreset(k) {
    const tz = this._tz();
    const now = Date.now();
    if (k === "today") { this._focus = now; this._view = this._view === "week" ? "day" : this._view; }
    if (k === "week") { this._focus = now; this._view = "week"; }
    if (k === "next") { this._focus = addDays(mondayOf(now, tz), 7, tz) + 12 * 3600000; this._view = "week"; }
    this._preset = k === "custom" ? "custom" : "auto";
    this._renderAll();
    this._scrollNow();
  }

  // ---------- main (day / week / rundown) ----------

  _renderMain() {
    const main = this.shadowRoot.querySelector(".main");
    const m = this._model();
    const tz = this._tz();
    if (this._loading) { main.innerHTML = `<div class="empty">Loading schedule…</div>`; return; }
    if (this._error && !m) { main.innerHTML = `<div class="error">Could not load the schedule: ${escapeHtml(this._error)}<br><span class="dim">Has this channel been published? See Programming → Preview &amp; publish.</span></div>`; return; }
    const ds = dayStart(this._focus, tz);
    const wk = mondayOf(this._focus, tz);
    const wkEnd = addDays(wk, 6, tz);
    const WD = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"];
    main.innerHTML = `
      <div class="bar">
        <button class="icon prev" aria-label="Previous">${icon("left", 17)}</button>
        <div class="rangepill">${icon("calendar", 17)} ${escapeHtml(fmtDayMD(wk, tz))} – ${escapeHtml(fmtDayLong(wkEnd, tz).replace(/^\w+, /, ""))}</div>
        <button class="icon next" aria-label="Next">${icon("right", 17)}</button>
        <div class="seg">${[["day", "Day"], ["week", "Week"], ["rundown", "Rundown"]].map(([k, l]) => `<button data-v="${k}" class="${this._view === k ? "on" : ""}">${l}</button>`).join("")}</div>
      </div>
      <div class="dayhead">
        <h2>${this._view === "week" ? `Week of ${escapeHtml(fmtDayLong(wk, tz))}` : escapeHtml(fmtDayLong(ds, tz))}</h2>
        <select class="tzsel" aria-label="Timezone">
          <option value="channel" ${this._tzMode === "channel" ? "selected" : ""}>Channel: ${escapeHtml(tzName(this._channelTz()))}</option>
          <option value="local" ${this._tzMode === "local" ? "selected" : ""}>My time: ${escapeHtml(tzName(Intl.DateTimeFormat().resolvedOptions().timeZone || "UTC"))}</option>
          <option value="UTC" ${this._tzMode === "UTC" ? "selected" : ""}>UTC</option>
        </select>
      </div>
      ${this._view === "week" ? "" : `<div class="daystrip">${Array.from({ length: 7 }, (_, i) => { const d = addDays(wk, i, tz); return `<button data-day="${d}" class="${d === ds ? "on" : ""} ${d === dayStart(Date.now(), tz) ? "today" : ""}"><b>${WD[i]}</b><span>${escapeHtml(fmtMD(d + 3600000, tz))}</span></button>`; }).join("")}</div>`}
      <div class="body-slot" style="display:flex;flex-direction:column;flex:1;min-height:0"></div>`;
    main.querySelector(".prev").addEventListener("click", () => this._shift(-1));
    main.querySelector(".next").addEventListener("click", () => this._shift(1));
    main.querySelector(".seg").addEventListener("click", (e) => { const b = e.target.closest("[data-v]"); if (b) { this._view = b.dataset.v; this._renderLeft(); this._renderMain(); this._scrollNow(); } });
    main.querySelector(".tzsel").addEventListener("change", (e) => { this._tzMode = e.target.value; this._renderAll(); this._scrollNow(); });
    main.querySelectorAll("[data-day]").forEach((b) => b.addEventListener("click", () => { this._focus = Number(b.dataset.day) + 3600000; this._preset = "auto"; this._renderLeft(); this._renderMain(); this._scrollNow(); }));
    const slot = main.querySelector(".body-slot");
    if (!m) { slot.innerHTML = `<div class="empty">Nothing to show.</div>`; return; }
    const now = Date.now();
    if (this._view === "week") {
      slot.innerHTML = renderWeekHtml(m, tz, wk, now, this._selKey);
      slot.querySelector(".wgrid").addEventListener("click", (e) => { const b = e.target.closest(".wblk"); if (b?.dataset.key) this._select(b.dataset.key); });
    } else if (this._view === "rundown") {
      slot.innerHTML = renderRundownHtml(this._dayItems(m, ds, tz), m, this._viewVer, tz, now, this._selKey);
      slot.querySelector("tbody")?.addEventListener("click", (e) => { const r = e.target.closest("tr"); if (r) this._select(r.dataset.key); });
    } else {
      slot.innerHTML = renderDayHtml(this._dayItems(m, ds, tz), m, this._viewVer, tz, now, this._selKey);
      slot.querySelector(".sched-scroll").addEventListener("click", (e) => { const r = e.target.closest(".row"); if (r) this._select(r.dataset.key); });
    }
  }

  _channelTz() { return this._channel()?.programming_blocks?.[0]?.recurrence?.timezone || Intl.DateTimeFormat().resolvedOptions().timeZone || "UTC"; }

  _shift(dir) {
    const tz = this._tz();
    const ds = dayStart(this._focus, tz);
    this._focus = addDays(ds, this._view === "week" ? dir * 7 : dir, tz) + 3600000;
    this._preset = "auto";
    this._renderLeft();
    this._renderMain();
    this._scrollNow();
  }

  _dayItems(m, ds, tz) {
    const de = addDays(ds, 1, tz);
    return m.items.filter((i) => i.startMs >= ds && i.startMs < de);
  }

  _scrollNow() {
    requestAnimationFrame(() => {
      const root = this.shadowRoot;
      const el = root.querySelector(".nowrow") || root.querySelector(".card.sel")?.closest(".row");
      if (el) el.scrollIntoView({ block: "center" });
      else if (this._view === "week") {
        const w = root.querySelector(".weekwrap");
        if (w) w.scrollTop = Math.max(0, (tzParts(Date.now(), this._tz()).h - 2) * WEEK_HOUR_PX);
      }
    });
  }

  // ---------- selection / inspector ----------

  _select(key) {
    this._selKey = key;
    this._tab = "details";
    this._renderMain();
    this._renderInspector();
  }

  _sel() { return this._model()?.items.find((i) => i.key === this._selKey) || null; }

  _renderInspector() {
    const panel = this.shadowRoot.querySelector(".insp");
    const it = this._sel();
    const tz = this._tz();
    const src = it?.raw.source || {};
    const block = it?.program ? this._channel()?.programming_blocks?.find((b) => b.id === it.program.blockId) : null;
    const rawUrl = it ? (src.page_url || it.raw.source_url || src.url || "") : "";
    panel.innerHTML = renderInspectorHtml(it, tz, block, rawUrl, this._tab, this._channel(), this._announcements);
    if (!it) return;
    panel.querySelector(".pic[data-open]")?.addEventListener("click", (e) => {
      const u = safeHttpUrl(e.currentTarget.dataset.open);
      if (u) window.open(u, "_blank", "noopener");
    });
    panel.querySelector(".insp-tabs").addEventListener("click", (e) => {
      const b = e.target.closest("[data-tab]");
      if (!b) return;
      this._tab = b.dataset.tab;
      this._renderInspector();
      if (this._tab === "continuity" && !this._announcements) this._loadAnnouncements();
    });
    panel.querySelector("[data-open-series]")?.addEventListener("click", () => {
      publish(TOPICS.APP_VIEW_OPEN, { view: "series" });
      publish(TOPICS.SERIES_REVIEW_OPEN, { seriesId: it.program.seriesId, episodeId: it.id });
    });
    panel.querySelectorAll("[data-open-block]").forEach((b) => b.addEventListener("click", () => {
      publish(TOPICS.APP_VIEW_OPEN, { view: "programming" });
      publish(TOPICS.PROGRAMMING_CHANNEL_OPEN, { channelId: this._chId, blockId: it.program.blockId });
    }));
  }

  async _loadAnnouncements() {
    const chId = this._chId;
    const gen = ++this._annGen;
    try {
      const data = await scheduleFileApi.announcements(chId);
      if (gen !== this._annGen || chId !== this._chId) return;
      this._announcements = data;
    } catch {
      if (gen !== this._annGen || chId !== this._chId) return;
      this._announcements = [];
    }
    if (this._tab === "continuity") this._renderInspector();
  }

  // ---------- compare ----------

  _compareSides() {
    if (this._cmpMode === "history") return this._prev ? { a: this._prev, b: this._pub, la: "Previous publish", lb: "Published (Live)", title: "Change History", sub: "What the last publish changed versus the schedule it replaced." } : null;
    return this._prop ? { a: this._pub, b: this._prop, la: "Published (Live)", lb: "Proposed (Preview)", title: "Schedule Changes (Preview)", sub: this._pub ? "Compare the published schedule with the proposed changes." : "No live schedule yet — all compiled slots will be added." } : null;
  }

  _renderCompare() {
    const panel = this.shadowRoot.querySelector(".cmp");
    panel.innerHTML = renderCompareHtml(this._compareSides(), this._cmpMode, this._prev, !!this._prop, this._compiling, this._chId, this._tz());
    panel.querySelector(".compile").addEventListener("click", () => this._compile());
    panel.querySelector(".publish").addEventListener("click", () => this._openPublish());
  }

  async _compile() {
    if (!this._chId || this._compiling) return;
    const chId = this._chId;
    const gen = ++this._compileGen;
    const tz = this._channelTz();
    const published = this._pub;
    const days = published ? Math.max(1, Math.round((published.windowEnd - published.windowStart) / DAY_MS)) : 14;
    const params = { days, window_start: ymd(Date.now(), tz), window_timezone: tz };
    this._compiling = true;
    this._renderCompare();
    try {
      const r = await channelAdminApi.previewSchedule(chId, params);
      if (gen !== this._compileGen || chId !== this._chId) return;
      if (r.exitCode !== 0 || !r.schedule) throw new Error((r.stderr || r.stdout || "Compile failed").trim().split("\n").slice(-3).join(" "));
      const meta = await scheduleFileApi.meta(chId).catch(() => ({}));
      if (gen !== this._compileGen || chId !== this._chId) return;
      this._prop = buildModel(r.schedule, Date.parse(r.schedule._publish?.window?.start || "") || Date.parse(meta.anchor || "") || published?.anchorMs || 0);
      this._propMeta = { at: Date.now(), params };
      this._cmpMode = "preview";
      const n = compareModels(this._pub, this._prop);
      toast(`Preview compiled: ${n.rows.length} change${n.rows.length === 1 ? "" : "s"}, ${n.unchanged} unchanged.`, "good");
    } catch (e) {
      if (gen !== this._compileGen || chId !== this._chId) return;
      toast(e.message, "danger");
    }
    this._compiling = false;
    this._renderLeft();
    this._renderCompare();
  }

  _openPublish() {
    if (!this._prop) return;
    const c = this._channel();
    const p = this._propMeta.params;
    const dlg = this.shadowRoot.querySelector(".pub-dlg");
    dlg.style.width = "min(560px,94vw)";
    dlg.innerHTML = renderPublishDialogHtml(c.name, this._prop, this._pub, p, this._tz());
    dlg.querySelector(".close").addEventListener("click", () => dlg.close());
    dlg.querySelector(".cancel").addEventListener("click", () => dlg.close());
    dlg.querySelector(".go").addEventListener("click", async (e) => {
      const btn = e.currentTarget;
      btn.disabled = true;
      const out = dlg.querySelector(".output");
      out.classList.remove("hidden");
      out.textContent = "Publishing…";
      try {
        const r = await channelAdminApi.publish(this._chId, { dry_run: false, days: p.days, window_start: p.window_start, window_timezone: p.window_timezone });
        out.textContent = `exit code: ${r.exitCode}\n\n${r.stdout.split("\n").slice(0, 12).join("\n")}${r.stderr ? `\n--- stderr ---\n${r.stderr.slice(0, 1500)}` : ""}`;
        if (r.exitCode === 0) {
          toast(`Published ${c.name}.`, "good");
          dlg.close();
          await this._loadChannel(this._chId);
        } else {
          toast("Publish reported an error -- see output.", "danger");
          btn.disabled = false;
        }
      } catch (err) {
        out.textContent = err.message;
        toast(err.message, "danger");
        btn.disabled = false;
      }
    });
    dlg.showModal();
  }
}

customElements.define("cf-broadcast-schedule", CfBroadcastSchedule);

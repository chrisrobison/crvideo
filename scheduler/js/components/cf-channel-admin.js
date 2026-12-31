// cf-channel-admin — the PROGRAMMING tab: "Programming — Visual Grid".
//
// Edits a channel's recurring programming template (channels/<id>/
// programming.json) on a week grid. Helpers live in channel-admin/*.js.
//
// The endpoints behind this require a platform administrator (docs/accounts.md).

import { baseComponentCSS, escapeHtml, toast } from "../utils.js";
import { channelAdminApi, explorerAdminApi, announcerAdminApi } from "../admin-api.js";
import { TOPICS, publish, subscribe } from "../../../js/bus.js";
import { icon, uiKitCSS, thumbHtml, swatchStyle, wireMenus, wireImgFallback } from "./ui-kit.js";
import {
  DAY_ABBR, HOUR_PX, pad2, parseHM, fmt12, fmtShort, mondayOf, monthDay, tzLabel,
  blockDays, recurrenceSummary, nextUid, stripLocal, blankBlock, validateBlocks,
  seriesStatusCounts, blockSettingsHtml, blockContentHtml, blockMetaHtml, applyBlockField,
} from "./channel-admin/channel-admin-blocks.js";
import { openCatalogDialog, openPublishDialog } from "./channel-admin/channel-admin-publish.js";
import { renderAnnouncerDialog } from "./channel-admin/channel-admin-announcer.js";

class CfChannelAdmin extends HTMLElement {
  constructor() {
    super();
    this._channels = [];
    this._series = []; // compact explorer-admin series_index rows
    this._seriesById = new Map();
    this._seriesDetails = new Map(); // lazy explorer-admin series detail cache (for Content tab rotation list)
    this._detailLoading = null;
    this._detailGen = 0;
    this._loading = true;
    this._error = null;
    this._chId = null;
    this._blocks = []; // working copy (with _uid/_new)
    this._saved = new Map(); // _uid -> JSON string of the last-saved block
    this._selUid = null;
    this._tab = "settings";
    this._weekOffset = 0;
    this._chip = "all";
    this._showSearch = "";
    this._focusSeries = null;
    // Fetched independently of channels: an announcer failure never blocks programming.
    this._announcer = new Map();
    this._announcerError = null;
  }

  connectedCallback() {
    this._ctl = new AbortController();
    if (!this.shadowRoot) {
      this.attachShadow({ mode: "open" });
      this._render();
      wireImgFallback(this.shadowRoot);
    }
    // Explorer hand-off: reveal a channel (and programming block). Pure navigation.
    subscribe(TOPICS.PROGRAMMING_CHANNEL_OPEN, ({ data }) => {
      if (typeof data?.channelId !== "string") return;
      this._pendingFocus = { channelId: data.channelId, blockId: typeof data.blockId === "string" ? data.blockId : null };
      this._applyFocus();
    }, { signal: this._ctl.signal });
    if (!this._channels.length) this.reload();
  }

  disconnectedCallback() { this._ctl?.abort(); }

  _applyFocus() {
    const f = this._pendingFocus;
    if (!f || !this._channels.length) return;
    const c = this._channels.find((x) => x.id === f.channelId);
    if (!c) return;
    this._pendingFocus = null;
    if (c.id !== this._chId) this._loadChannel(c.id);
    const b = f.blockId ? this._blocks.find((x) => x.id === f.blockId) : null;
    if (b) { this._selUid = b._uid; this._tab = "settings"; }
    this._renderAll();
    this._scrollToSelected();
  }

  async reload() {
    this._loading = true;
    this._error = null;
    this._seriesDetails.clear();
    this._renderAll();
    try {
      const [channels, series] = await Promise.all([channelAdminApi.list(), explorerAdminApi.seriesIndex()]);
      this._channels = channels;
      this._series = series;
      this._seriesById = new Map(series.map((s) => [s.id, s]));
      const keep = this._chId && channels.some((c) => c.id === this._chId) ? this._chId : (channels.find((c) => c.programming_blocks.length) || channels[0])?.id;
      const prevId = this._blocks.find((b) => b._uid === this._selUid)?.id;
      if (keep) this._loadChannel(keep, prevId);
    } catch (e) {
      this._error = e.message;
    }
    this._loading = false;
    this._renderAll();
    this._scrollToSelected();
    this._applyFocus();
    this._reloadAnnouncer();
  }

  async _reloadAnnouncer() {
    this._announcerError = null;
    try {
      const list = await announcerAdminApi.list();
      this._announcer = new Map(list.map((a) => [a.id, a]));
    } catch (e) {
      this._announcerError = e.message;
    }
    const dlg = this.shadowRoot.querySelector(".announcer-dlg");
    if (dlg?.open) renderAnnouncerDialog(dlg, this._channel(), this._announcer, this._announcerError, () => this._reloadAnnouncer());
  }

  async _ensureSeriesDetail(seriesId) {
    if (!seriesId || this._seriesDetails.has(seriesId)) return;
    const gen = ++this._detailGen;
    this._detailLoading = seriesId;
    try {
      const detail = await explorerAdminApi.series(seriesId);
      if (gen !== this._detailGen) return;
      this._seriesDetails.set(seriesId, detail);
    } catch { /* fall back to status_counts only */ }
    finally {
      if (gen === this._detailGen) this._detailLoading = null;
    }
    if (gen === this._detailGen && this._tab === "content" && this._sel()?.series_id === seriesId) {
      this._renderEditor();
    }
  }

  _channel() { return this._channels.find((c) => c.id === this._chId) || null; }
  _sel() { return this._blocks.find((b) => b._uid === this._selUid) || null; }
  _isDirty(b) { return b._new || this._saved.get(b._uid) !== JSON.stringify(stripLocal(b)); }
  _anyDirty() {
    const c = this._channel();
    if (!c) return false;
    const live = new Set(this._blocks.map((b) => b._uid));
    return this._blocks.some((b) => this._isDirty(b)) || [...this._saved.keys()].some((u) => !live.has(u));
  }

  _loadChannel(id, prevBlockId = null) {
    const c = this._channels.find((x) => x.id === id);
    this._chId = id;
    this._blocks = (c?.programming_blocks || []).map((b) => ({ ...JSON.parse(JSON.stringify(b)), _uid: nextUid() }));
    this._saved = new Map(this._blocks.map((b) => [b._uid, JSON.stringify(stripLocal(b))]));
    const keep = prevBlockId ? this._blocks.find((b) => b.id === prevBlockId) : null;
    this._selUid = (keep || this._blocks[0])?._uid ?? null;
    this._focusSeries = null;
    this._weekOffset = 0;
  }

  _weekDates() {
    const mon = mondayOf(new Date());
    mon.setDate(mon.getDate() + this._weekOffset * 7);
    return Array.from({ length: 7 }, (_, i) => { const d = new Date(mon); d.setDate(mon.getDate() + i); return d; });
  }

  _catalogSeries() {
    const c = this._channel();
    if (!c) return [];
    return c.series_refs.map((r) => r.series_id).filter(Boolean).map((id) => this._seriesById.get(id) || { id, title: id, episode_count: 0, status_counts: {}, missing: true });
  }

  _seriesTitle(id) { return this._seriesById.get(id)?.title || id || "Untitled"; }

  // ---------- skeleton ----------

  _render() {
    this.shadowRoot.innerHTML = `
      <style>
        ${baseComponentCSS}
        ${uiKitCSS}
        .workspace{ grid-template-columns:340px minmax(0,1fr) 470px; }
        .field-label{ font-size:13px; font-weight:600; margin:0 0 6px; display:block; }
        .left-top{ padding:14px 16px 12px; }
        .left-top .field-label{ color:var(--text); }
        .ch-select{ position:relative; }
        .ch-select .lead{ position:absolute; left:12px; top:50%; transform:translateY(-50%); color:var(--text-muted); pointer-events:none; display:flex; }
        .ch-select select{ padding:10px 30px 10px 38px; font-weight:600; }
        .shows-head{ display:flex; align-items:center; gap:8px; padding:6px 16px 10px; border-top:1px solid var(--border-soft); padding-top:14px; }
        .shows-head h2{ margin:0; font-size:20px; font-weight:750; flex:1; letter-spacing:-.01em; }
        .shows-tools{ padding:0 16px 12px; display:flex; flex-direction:column; gap:10px; }
        .show{ display:flex; align-items:center; gap:12px; padding:9px 10px; margin:2px 8px; border-radius:11px; cursor:pointer; border:1px solid transparent; }
        .show:hover{ background:rgba(74,127,216,.07); }
        .show.on{ background:rgba(74,127,216,.2); border-color:var(--accent-line); }
        .show .thumb{ width:64px; height:44px; }
        .show .meta{ flex:1; min-width:0; }
        .show .t{ font-weight:650; font-size:14px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
        .show .s{ font-size:12.5px; color:var(--text-muted); margin-bottom:3px; }
        .show .pill{ font-size:11px; padding:1px 8px; }
        .show .icon{ background:transparent; border:0; width:28px; height:28px; color:var(--text-muted); }
        .show .menu{ align-self:flex-start; }

        .grid-head{ display:flex; align-items:center; gap:12px; padding:14px 16px; }
        .ch-ico{ width:42px; height:42px; border-radius:11px; display:grid; place-items:center; background:var(--panel-3); color:var(--text-muted); border:1px solid var(--border); }
        .grid-head h2{ margin:0; font-size:20px; font-weight:750; }
        .grid-head .sub{ color:var(--text-muted); font-size:12.5px; }
        .grid-head .week{ display:flex; align-items:center; gap:8px; margin-left:auto; }
        .week .cur{ min-width:128px; background:var(--panel-2); border:1px solid var(--border); }
        .unsaved{ font-size:12px; color:#f6c27d; display:flex; align-items:center; gap:6px; white-space:nowrap; margin-left:auto; }
        .unsaved + .week{ margin-left:0; }
        .grid-head > div:nth-child(2){ min-width:0; }
        .grid-scroll{ flex:1; min-height:0; overflow:auto; position:relative; border-top:1px solid var(--border-soft); }
        .grid{ display:grid; grid-template-columns:64px repeat(7, minmax(92px,1fr)); min-width:760px; }
        .grid .corner,.grid .dayhead{ position:sticky; top:0; z-index:4; background:linear-gradient(180deg,#171c38,#141933); height:50px; display:flex; flex-direction:column; align-items:center; justify-content:center; border-bottom:1px solid var(--border); font-size:12px; color:var(--text-muted); border-left:1px solid var(--border-soft); }
        .grid .dayhead b{ color:var(--text); font-size:13px; letter-spacing:.04em; }
        .grid .dayhead.today b{ color:var(--accent-hi); }
        .grid .corner{ border-left:0; }
        .times{ position:relative; }
        .times span{ position:absolute; right:10px; transform:translateY(-50%); font-size:11.5px; color:var(--text-muted); white-space:nowrap; }
        .daycol{ position:relative; border-left:1px solid var(--border-soft); cursor:cell;
          background-image:repeating-linear-gradient(to bottom, transparent 0, transparent calc(${HOUR_PX}px - 1px), rgba(255,255,255,.045) calc(${HOUR_PX}px - 1px), rgba(255,255,255,.045) ${HOUR_PX}px); }
        .blk{ position:absolute; border:1px solid; border-radius:8px; padding:3px 6px; overflow:hidden; cursor:pointer; text-align:center; line-height:1.18;
          display:flex; flex-direction:column; justify-content:center; box-shadow:0 1px 0 rgba(255,255,255,.06) inset; }
        .blk b{ font-size:12.5px; font-weight:700; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .blk span{ font-size:11.5px; opacity:.9; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .blk.sel{ outline:2px solid #fff; outline-offset:-1px; box-shadow:0 0 0 3px rgba(111,155,232,.55); z-index:3; }
        .blk.dim{ opacity:.28; }
        .blk.dirty::after{ content:""; position:absolute; top:4px; right:4px; width:7px; height:7px; border-radius:50%; background:#facc15; }
        .nowline{ position:absolute; left:0; right:0; height:2px; background:var(--live); z-index:2; pointer-events:none; }

        .editor-head{ padding:14px 16px 10px; }
        .editor-head h2{ margin:0; font-size:17px; }
        .blk-card{ display:flex; gap:14px; align-items:center; margin:0 14px 12px; padding:10px; border:1px solid var(--border); border-radius:12px; background:rgba(10,13,28,.45); }
        .blk-card .thumb{ width:116px; height:68px; border-radius:9px; }
        .blk-card .nm{ font-size:16px; font-weight:700; }
        .blk-card .tm{ font-size:13px; color:var(--text-muted); margin-top:2px; }
        .blk-card .open{ margin-left:auto; align-self:flex-start; background:transparent; border:0; color:var(--text-muted); padding:4px; }
        .editor-tabs{ margin:0 14px 10px; }
        .tabs.editor-tabs button{ white-space:nowrap; padding:7px 6px; min-width:0; }
        .frow .inline > input[type=time]{ flex:0 0 132px; }
        .editor-body{ flex:1; min-height:0; overflow:auto; padding:0 14px 10px; }
        .sect{ border:1px solid var(--border); border-radius:12px; margin-bottom:10px; background:rgba(10,13,28,.35); }
        .sect > h3{ margin:0; display:flex; align-items:center; gap:9px; padding:11px 14px; font-size:14.5px; font-weight:700; }
        .sect > h3 svg{ color:var(--text-muted); }
        .sect .rows{ padding:0 14px 12px; display:flex; flex-direction:column; gap:10px; }
        .frow{ display:grid; grid-template-columns:118px 1fr; gap:10px; align-items:center; }
        .frow > label{ font-size:13px; color:var(--text-muted); }
        .frow .inline{ display:flex; gap:10px; align-items:center; }
        .frow .inline > *{ flex:1; min-width:0; }
        .days{ display:flex; gap:6px; flex-wrap:wrap; }
        .daychip{ display:flex; align-items:center; gap:5px; font-size:12px; color:var(--text); cursor:pointer; }
        .daychip input{ width:15px; height:15px; }
        .daychip.off{ opacity:.6; cursor:default; }
        .check{ display:flex; align-items:center; gap:8px; font-size:13px; cursor:pointer; }
        .hint-note{ font-size:11.5px; color:var(--text-muted); margin:2px 0 0; line-height:1.5; }
        .editor-foot{ display:flex; gap:6px; padding:12px 10px 14px; border-top:1px solid var(--border-soft); }
        .editor-foot .spacer{ flex:1; }
        .editor-foot button{ padding:8px 9px; font-size:12px; white-space:nowrap; gap:5px; }
        .editor-foot .save{ flex:0 0 auto; }
        .content-grid{ display:flex; flex-direction:column; gap:10px; padding:2px 0; }
        .ep-mini{ display:flex; gap:10px; align-items:center; padding:6px 0; border-bottom:1px solid var(--border-soft); font-size:12.5px; }
        .ep-mini .thumb{ width:64px; height:36px; border-radius:6px; }

        /* announcer + catalog dialogs reuse the old building blocks */
        .block-grid{ display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:10px 14px; align-items:end; }
        .block-grid label.field{ margin-bottom:0; }
        .loop-label{ display:flex; align-items:center; gap:6px; font-size:12px; text-transform:none; letter-spacing:0; color:var(--text); }
        .series-checklist{ display:flex; flex-wrap:wrap; gap:8px; margin-bottom:10px; }
        .series-check{ display:flex; align-items:center; gap:6px; background:var(--panel-2); border:1px solid var(--border); border-radius:999px; padding:5px 10px; font-size:12px; }
        .pill.muted{ background:var(--panel-2); color:var(--text-muted); }
        .warn-note{ font-size:12px; color:var(--warn); }
        .announcer-section h2{ font-size:12px; text-transform:uppercase; letter-spacing:.05em; color:var(--text-muted); margin:0 0 10px; }
        .an-output{ background:var(--bg-elevated); border:1px solid var(--border); border-radius:var(--radius-sm); padding:10px; font:11px/1.5 var(--mono); white-space:pre-wrap; word-break:break-word; max-height:220px; overflow:auto; margin-top:10px; }
        .an-preview-audio{ margin-top:8px; display:block; width:100%; max-width:360px; }
        .an-preview-audio[hidden]{ display:none; }
        .an-list{ display:flex; flex-direction:column; gap:8px; margin-top:8px; }
        .an-row{ background:var(--bg-elevated); border:1px solid var(--border); border-radius:var(--radius-sm); padding:10px 12px; }
        .an-row-top{ display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
        .an-row-top .spacer{ flex:1; }
        .an-row-text{ font-size:13px; margin:8px 0; line-height:1.4; }
        .an-row-text textarea{ width:100%; font:inherit; min-height:60px; }
        .an-row audio{ width:100%; max-width:420px; display:block; }
        .cat-list{ max-height:50vh; overflow:auto; display:flex; flex-direction:column; gap:4px; margin:10px 0; }
        .cat-item{ display:flex; align-items:center; gap:10px; padding:6px 8px; border-radius:9px; cursor:pointer; }
        .cat-item:hover{ background:var(--panel-3); }
        .cat-item .thumb{ width:48px; height:32px; border-radius:6px; }
        .pub-row{ display:grid; grid-template-columns:repeat(3,1fr); gap:12px; }
        .pub-row label.field{ margin:0; }
        .actions-row{ display:flex; gap:8px; margin-top:14px; }
      </style>
      <div class="page-head">
        <div class="head-ico">${icon("calendar", 32)}</div>
        <div><h1>Programming — Visual Grid</h1><p>Create and manage recurring programming for each channel.</p></div>
      </div>
      <div class="workspace">
        <section class="panel left"></section>
        <section class="panel center"></section>
        <section class="panel editor"></section>
      </div>
      <dialog class="catalog-dlg"></dialog>
      <dialog class="publish-dlg"></dialog>
      <dialog class="announcer-dlg" style="width:min(860px,95vw)"></dialog>
    `;
  }

  _renderAll() {
    this._renderLeft();
    this._renderCenter();
    this._renderEditor();
  }

  // ---------- left: channel + shows ----------

  _renderLeft() {
    const left = this.shadowRoot.querySelector(".left");
    if (this._loading) { left.innerHTML = `<div class="empty">Loading…</div>`; return; }
    if (this._error) { left.innerHTML = `<div class="error">Could not load channels: ${escapeHtml(this._error)}</div>`; return; }
    if (!this._channels.length) { left.innerHTML = `<div class="empty">No channels found under channels/*/meta.json yet.</div>`; return; }
    const usedSeries = new Set(this._blocks.map((b) => b.series_id));
    const all = this._catalogSeries();
    const q = this._showSearch.trim().toLowerCase();
    const shown = all.filter((s) => {
      const k = seriesStatusCounts(s);
      if (this._chip === "scheduled" && !usedSeries.has(s.id)) return false;
      if (this._chip === "approved" && !k.approved) return false;
      if (this._chip === "candidate" && !k.candidate) return false;
      return !q || s.title.toLowerCase().includes(q);
    });
    const totalEps = all.reduce((n, s) => n + (s.episode_count || 0), 0);
    left.innerHTML = `
      <div class="left-top">
        <label class="field-label">Channel</label>
        <div class="ch-select"><span class="lead">${icon("calendar", 17)}</span>
          <select class="ch-pick">${this._channels.map((x) => `<option value="${escapeHtml(x.id)}" ${x.id === this._chId ? "selected" : ""}>${escapeHtml(x.name)}</option>`).join("")}</select>
        </div>
      </div>
      <div class="shows-head"><h2>Shows &amp; Series</h2><button class="icon add-series" title="Manage channel catalog" aria-label="Manage channel catalog">${icon("plus", 18)}</button></div>
      <div class="shows-tools">
        <div class="search">${icon("search", 17)}<input class="show-search" placeholder="Search shows..." value="${escapeHtml(this._showSearch)}"></div>
        <div class="chip-row">${[["all", "All"], ["scheduled", "Scheduled"], ["approved", "Approved"], ["candidate", "Candidate"]].map(([k, l]) => `<button class="chip ${this._chip === k ? "on" : ""}" data-chip="${k}">${l}</button>`).join("")}</div>
      </div>
      <div class="panel-body shows-list">
        ${shown.map((s) => {
          const k = seriesStatusCounts(s);
          return `<div class="show ${this._focusSeries === s.id ? "on" : ""}" data-id="${escapeHtml(s.id)}">
            ${thumbHtml(s.thumbnail_url)}
            <div class="meta"><div class="t">${escapeHtml(s.title)}</div><div class="s">${s.episode_count || 0} episodes</div>
              ${s.missing ? `<span class="pill" data-tone="bad">${icon("alert", 12)} Missing</span>`
                : k.approved ? `<span class="pill" data-tone="approved">${icon("check", 12)} Approved</span>`
                : `<span class="pill" data-tone="candidate">${icon("alert", 12)} Candidate</span>`}
            </div>
            <div class="menu"><button class="icon" aria-label="Show actions">${icon("more", 18)}</button>
              <div class="menu-pop"><button data-act="add-block">${icon("plus", 15)} Add block</button><button data-act="remove">${icon("trash", 15)} Remove from catalog</button></div></div>
          </div>`;
        }).join("") || `<div class="empty">${all.length ? "No shows match." : "This channel's catalog is empty. Use + to add series."}</div>`}
      </div>
      <div class="panel-foot" style="color:var(--text-muted);font-size:13px">${all.length} series • ${totalEps} episodes</div>`;
    const root = this.shadowRoot;
    left.querySelector(".ch-pick").addEventListener("change", (e) => {
      if (this._anyDirty() && !confirm("Discard unsaved programming changes for this channel?")) { e.target.value = this._chId; return; }
      this._loadChannel(e.target.value);
      this._renderAll();
      this._scrollToSelected();
    });
    left.querySelector(".show-search").addEventListener("input", (e) => { this._showSearch = e.target.value; const pos = e.target.selectionStart; this._renderLeft(); const i = root.querySelector(".show-search"); i.focus(); i.setSelectionRange(pos, pos); });
    left.querySelector(".chip-row").addEventListener("click", (e) => { const b = e.target.closest("[data-chip]"); if (b) { this._chip = b.dataset.chip; this._renderLeft(); } });
    left.querySelector(".add-series").addEventListener("click", () => openCatalogDialog(this.shadowRoot.querySelector(".catalog-dlg"), this._channel(), this._series, (ids) => this._saveCatalog(ids)));
    wireMenus(left, this._ctl.signal);
    left.querySelector(".shows-list").addEventListener("click", (e) => {
      const row = e.target.closest(".show");
      if (!row) return;
      const id = row.dataset.id;
      const act = e.target.closest("[data-act]")?.dataset.act;
      if (act === "add-block") { this._addBlock(id); return; }
      if (act === "remove") { this._removeFromCatalog(id); return; }
      if (e.target.closest(".menu")) return;
      this._focusSeries = this._focusSeries === id ? null : id;
      this._renderLeft();
      this._renderGrid();
    });
  }

  // ---------- center: grid ----------

  _renderCenter() {
    const center = this.shadowRoot.querySelector(".center");
    const c = this._channel();
    if (!c) { center.innerHTML = `<div class="empty">${this._loading ? "Loading…" : "No channel selected."}</div>`; return; }
    const dates = this._weekDates();
    const tz = this._blocks[0]?.recurrence?.timezone || "UTC";
    center.innerHTML = `
      <div class="grid-head">
        <div class="ch-ico">${icon("calendar", 22)}</div>
        <div><h2>${escapeHtml(c.name)}</h2><div class="sub">Weekly programming template • ${escapeHtml(tzLabel(tz))}</div></div>
        <span class="unsaved hidden">${icon("alert", 14)} Unsaved changes</span>
        <div class="week">
          <button class="icon prev-week" aria-label="Previous week">${icon("left", 17)}</button>
          <button class="cur this-week">${icon("calendar", 15)} <span>${this._weekOffset === 0 ? "This Week" : `${monthDay(dates[0])} – ${monthDay(dates[6])}`}</span></button>
          <button class="icon next-week" aria-label="Next week">${icon("right", 17)}</button>
          <div class="menu grid-menu"><button class="icon" aria-label="More">${icon("more", 18)}</button>
            <div class="menu-pop">
              <button data-act="add">${icon("plus", 15)} Add block</button>
              <button data-act="publish">${icon("cloudUp", 15)} Preview &amp; publish…</button>
              <button data-act="announcer">${icon("megaphone", 15)} Continuity announcer…</button>
              <hr>
              <button data-act="discard">${icon("undo", 15)} Discard unsaved changes</button>
              <button data-act="reload">${icon("repeat", 15)} Reload from server</button>
            </div></div>
        </div>
      </div>
      <div class="grid-scroll"></div>`;
    center.querySelector(".prev-week").addEventListener("click", () => { this._weekOffset--; this._renderCenter(); });
    center.querySelector(".next-week").addEventListener("click", () => { this._weekOffset++; this._renderCenter(); });
    center.querySelector(".this-week").addEventListener("click", () => { this._weekOffset = 0; this._renderCenter(); });
    wireMenus(center, this._ctl.signal);
    center.querySelector(".grid-menu .menu-pop").addEventListener("click", (e) => {
      const act = e.target.closest("[data-act]")?.dataset.act;
      if (act === "add") this._addBlock(this._focusSeries || this._sel()?.series_id || this._catalogSeries()[0]?.id);
      if (act === "publish") openPublishDialog(this.shadowRoot.querySelector(".publish-dlg"), this._channel(), this._anyDirty(), this._blocks[0]?.recurrence?.timezone || "UTC");
      if (act === "announcer") {
        const dlg = this.shadowRoot.querySelector(".announcer-dlg");
        renderAnnouncerDialog(dlg, this._channel(), this._announcer, this._announcerError, () => this._reloadAnnouncer());
        dlg.showModal();
      }
      if (act === "discard") { if (this._anyDirty() && confirm("Discard all unsaved programming changes?")) { this._loadChannel(this._chId, this._sel()?.id); this._renderAll(); } }
      if (act === "reload") this.reload();
    });
    this._renderGrid();
  }

  _renderGrid() {
    const scroll = this.shadowRoot.querySelector(".grid-scroll");
    if (!scroll) return;
    const prevTop = scroll.scrollTop;
    const dates = this._weekDates();
    const todayStr = new Date().toDateString();
    const colBlocks = Array.from({ length: 7 }, () => []);
    for (const b of this._blocks) for (const d of blockDays(b, dates)) colBlocks[d].push(b);

    const cols = colBlocks.map((list) => {
      const items = list.map((b) => ({ b, s: parseHM(b.recurrence?.time), e: Math.min(1440, parseHM(b.recurrence?.time) + Math.max(5, Math.round((b.duration || 1800) / 60))) }))
        .sort((x, y) => x.s - y.s || y.e - x.e);
      const laneEnd = [];
      for (const it of items) {
        let l = laneEnd.findIndex((end) => end <= it.s);
        if (l < 0) { l = laneEnd.length; laneEnd.push(0); }
        laneEnd[l] = it.e; it.lane = l;
      }
      for (const it of items) {
        const overlapping = items.filter((o) => o.s < it.e && o.e > it.s);
        it.lanes = Math.max(...overlapping.map((o) => o.lane)) + 1;
      }
      return items.map((it) => {
        const b = it.b;
        const top = (it.s / 60) * HOUR_PX, h = Math.max(20, ((it.e - it.s) / 60) * HOUR_PX - 2);
        const w = 100 / it.lanes;
        const title = b.title || this._seriesTitle(b.series_id);
        const dim = this._focusSeries && b.series_id !== this._focusSeries;
        const label = `${fmt12(parseHM(b.recurrence?.time), false)} – ${fmt12(parseHM(b.recurrence?.time) + Math.round((b.duration || 0) / 60), false)}`;
        return `<div class="blk ${b._uid === this._selUid ? "sel" : ""} ${dim ? "dim" : ""} ${this._isDirty(b) ? "dirty" : ""}" data-uid="${b._uid}"
          style="${swatchStyle(b.series_id)};top:${top + 1}px;height:${h}px;left:calc(${it.lane * w}% + 2px);width:calc(${w}% - 4px)" title="${escapeHtml(title)} · ${escapeHtml(label)}">
          <b>${escapeHtml(title)}</b>${h >= 34 ? `<span>${label}</span>` : ""}</div>`;
      }).join("");
    });

    scroll.innerHTML = `
      <div class="grid">
        <div class="corner"></div>
        ${dates.map((d, i) => `<div class="dayhead ${d.toDateString() === todayStr ? "today" : ""}"><b>${DAY_ABBR[i].toUpperCase()}</b><span>${monthDay(d)}</span></div>`).join("")}
        <div class="times" style="height:${24 * HOUR_PX}px">${Array.from({ length: 24 }, (_, h) => h ? `<span style="top:${h * HOUR_PX}px">${fmt12(h * 60)}</span>` : "").join("")}</div>
        ${cols.map((html, i) => `<div class="daycol" data-day="${i}" style="height:${24 * HOUR_PX}px">${html}${dates[i].toDateString() === todayStr ? `<div class="nowline" style="top:${(new Date().getHours() * 60 + new Date().getMinutes()) / 60 * HOUR_PX}px"></div>` : ""}</div>`).join("")}
      </div>`;
    scroll.scrollTop = prevTop;
    scroll.querySelectorAll(".daycol").forEach((col) => col.addEventListener("click", (e) => {
      const blk = e.target.closest(".blk");
      if (blk) { this._selUid = Number(blk.dataset.uid); this._renderGrid(); this._renderEditor(); return; }
      const rect = col.getBoundingClientRect();
      const min = Math.max(0, Math.min(1380, Math.floor(((e.clientY - rect.top) / HOUR_PX) * 4) * 15));
      const sid = this._focusSeries || this._sel()?.series_id || this._catalogSeries()[0]?.id;
      if (!sid) { toast("Add a series to this channel's catalog first (+ in Shows & Series).", "warn"); return; }
      this._addBlock(sid, Number(col.dataset.day), min);
    }));
  }

  _scrollToSelected() {
    const scroll = this.shadowRoot.querySelector(".grid-scroll");
    if (!scroll) return;
    const b = this._sel() || this._blocks[0];
    const min = b ? parseHM(b.recurrence?.time) : 8 * 60;
    scroll.scrollTop = Math.max(0, (min / 60) * HOUR_PX - 90);
  }

  // ---------- right: block editor ----------

  _renderEditor() {
    const panel = this.shadowRoot.querySelector(".editor");
    const b = this._sel();
    const c = this._channel();
    const unsaved = this.shadowRoot.querySelector(".unsaved");
    unsaved?.classList.toggle("hidden", !this._anyDirty());
    if (!c) { panel.innerHTML = ""; return; }
    if (!b) {
      panel.innerHTML = `<div class="panel-head"><h2>${icon("calendar", 18)} Programming Block</h2></div>
        <div class="empty">${this._blocks.length ? "Select a block in the grid to edit it." : "This channel has no programming yet."}<br><br>
        <button class="primary add-first">${icon("plus", 15)} Add a block</button></div>`;
      panel.querySelector(".add-first")?.addEventListener("click", () => this._addBlock(this._focusSeries || this._catalogSeries()[0]?.id));
      return;
    }
    const s = this._seriesById.get(b.series_id);
    if (this._tab === "content" && b.series_id && !this._seriesDetails.has(b.series_id)) {
      this._ensureSeriesDetail(b.series_id);
    }
    const startMin = parseHM(b.recurrence?.time);
    const endMin = startMin + Math.round((b.duration || 0) / 60);
    const bodyHtml = this._tab === "settings"
      ? blockSettingsHtml(b)
      : this._tab === "content"
        ? blockContentHtml(b, s, this._seriesDetails.get(b.series_id), this._catalogSeries(), this._detailLoading === b.series_id)
        : blockMetaHtml(b, this._seriesTitle(b.series_id));
    panel.innerHTML = `
      <div class="panel-head editor-head"><h2>${icon("calendar", 18)} Programming Block</h2></div>
      <div class="blk-card">
        ${thumbHtml(s?.thumbnail_url)}
        <div><div class="nm">${escapeHtml(b.title || this._seriesTitle(b.series_id))}</div>
          <div class="tm">${fmt12(startMin)} – ${fmt12(endMin)} (${fmtShort(b.duration || 0)})</div>
          <div class="tm">${escapeHtml(recurrenceSummary(b))}</div></div>
        <button class="open" title="Open series in Series Review" aria-label="Open series">${icon("external", 17)}</button>
      </div>
      <div class="tabs pill-tabs editor-tabs">
        ${[["settings", "Block Settings"], ["content", "Content"], ["meta", "Metadata"]].map(([k, l]) => `<button data-tab="${k}" class="${this._tab === k ? "on" : ""}">${l}</button>`).join("")}
      </div>
      <div class="editor-body">${bodyHtml}</div>
      <div class="editor-foot">
        <button class="outline del">${icon("trash", 15)} Delete</button>
        <button class="outline dup">${icon("copy", 15)} Duplicate</button>
        <span class="spacer"></span>
        <button class="outline rev" ${this._isDirty(b) ? "" : "disabled"}>${icon("undo", 15)} Revert</button>
        <button class="primary save" ${this._anyDirty() ? "" : "disabled"}>${icon("check", 15)} Save Changes</button>
      </div>`;
    panel.querySelector(".open").addEventListener("click", () => {
      publish(TOPICS.APP_VIEW_OPEN, { view: "series" });
      publish(TOPICS.SERIES_REVIEW_OPEN, { seriesId: b.series_id });
    });
    panel.querySelector(".editor-tabs").addEventListener("click", (e) => {
      const t = e.target.closest("[data-tab]");
      if (t) { this._tab = t.dataset.tab; this._renderEditor(); }
    });
    panel.querySelector(".del").addEventListener("click", () => this._deleteBlock(b));
    panel.querySelector(".dup").addEventListener("click", () => this._duplicateBlock(b));
    panel.querySelector(".rev").addEventListener("click", () => this._revertBlock(b));
    panel.querySelector(".save").addEventListener("click", () => this._save());
    this._wireEditorFields(panel, b);
  }

  _wireEditorFields(panel, b) {
    const body = panel.querySelector(".editor-body");
    const refreshAll = (full) => {
      this._renderGrid();
      if (full) this._renderEditor(); else this._refreshEditorChrome();
    };
    const onField = (el) => {
      const res = applyBlockField(b, el, (id) => this._seriesTitle(id));
      if (res) refreshAll(res.full);
    };
    body.addEventListener("input", (e) => {
      if (e.target.matches("[data-f]") && e.target.tagName !== "SELECT" && e.target.type !== "checkbox" && e.target.type !== "radio") onField(e.target);
    });
    body.addEventListener("change", (e) => {
      if (e.target.matches("[data-f]")) onField(e.target);
    });
  }

  _refreshEditorChrome() {
    const panel = this.shadowRoot.querySelector(".editor");
    const b = this._sel();
    if (!b || !panel) return;
    const startMin = parseHM(b.recurrence?.time);
    panel.querySelector(".blk-card .nm").textContent = b.title || this._seriesTitle(b.series_id);
    const tms = panel.querySelectorAll(".blk-card .tm");
    tms[0].textContent = `${fmt12(startMin)} – ${fmt12(startMin + Math.round((b.duration || 0) / 60))} (${fmtShort(b.duration || 0)})`;
    tms[1].textContent = recurrenceSummary(b);
    panel.querySelector(".rev").disabled = !this._isDirty(b);
    panel.querySelector(".save").disabled = !this._anyDirty();
    this.shadowRoot.querySelector(".unsaved")?.classList.toggle("hidden", !this._anyDirty());
  }

  // ---------- block operations ----------

  _addBlock(seriesId, weekdayIdx = null, startMin = 12 * 60) {
    if (!seriesId) { toast("Add a series to this channel's catalog first (+ in Shows & Series).", "warn"); return; }
    const tz = this._blocks[0]?.recurrence?.timezone || Intl.DateTimeFormat().resolvedOptions().timeZone || "UTC";
    const nb = blankBlock(seriesId, this._seriesTitle(seriesId), weekdayIdx, startMin, tz);
    this._blocks.push(nb);
    this._selUid = nb._uid;
    this._tab = "settings";
    this._renderLeft();
    this._renderGrid();
    this._renderEditor();
  }

  _duplicateBlock(b) {
    const copy = { ...JSON.parse(JSON.stringify(stripLocal(b))), _uid: nextUid(), _new: true };
    let n = 2;
    const base = String(b.id || "block").replace(/-copy(-\d+)?$/, "");
    while (this._blocks.some((x) => x.id === `${base}-copy${n > 2 ? `-${n}` : ""}`)) n++;
    copy.id = `${base}-copy${n > 2 ? `-${n}` : ""}`;
    const t = parseHM(b.recurrence?.time) + Math.round((b.duration || 0) / 60);
    if (t < 1440) copy.recurrence.time = `${pad2(Math.floor(t / 60))}:${pad2(t % 60)}`;
    this._blocks.push(copy);
    this._selUid = copy._uid;
    this._renderGrid();
    this._renderEditor();
  }

  _deleteBlock(b) {
    if (!confirm(`Remove block "${b.title || b.id}" from the grid? (Not saved until you press Save Changes.)`)) return;
    this._blocks = this._blocks.filter((x) => x._uid !== b._uid);
    this._selUid = this._blocks[0]?._uid ?? null;
    this._renderLeft();
    this._renderGrid();
    this._renderEditor();
  }

  _revertBlock(b) {
    if (b._new) { this._blocks = this._blocks.filter((x) => x._uid !== b._uid); this._selUid = this._blocks[0]?._uid ?? null; }
    else {
      const orig = JSON.parse(this._saved.get(b._uid));
      const i = this._blocks.findIndex((x) => x._uid === b._uid);
      this._blocks[i] = { ...orig, _uid: b._uid };
    }
    this._renderLeft();
    this._renderGrid();
    this._renderEditor();
  }

  async _save() {
    const c = this._channel();
    if (!c) return;
    const problem = validateBlocks(this._blocks);
    if (problem) { toast(problem, "danger"); return; }
    const keepId = this._sel()?.id;
    try {
      await channelAdminApi.saveProgramming(c.id, this._blocks.map(stripLocal));
      toast(`Saved programming for ${c.name}.`, "good");
      const fresh = await channelAdminApi.list();
      this._channels = fresh;
      this._loadChannel(c.id, keepId);
      this._renderAll();
    } catch (e) {
      toast(e.message, "danger");
    }
  }

  async _saveCatalog(ids) {
    const c = this._channel();
    try {
      await channelAdminApi.saveCatalog(c.id, ids);
      toast(`Saved catalog for ${c.id}.`, "good");
      const dirtyBlocks = this._blocks;
      const saved = this._saved;
      const fresh = await channelAdminApi.list();
      this._channels = fresh;
      // Refreshing the catalog must not throw away unsaved grid edits.
      this._blocks = dirtyBlocks;
      this._saved = saved;
      this._renderAll();
    } catch (e) {
      toast(e.message, "danger");
    }
  }

  async _removeFromCatalog(id) {
    const c = this._channel();
    const used = this._blocks.filter((b) => b.series_id === id).length;
    if (!confirm(`Remove "${this._seriesTitle(id)}" from ${c.name}'s catalog?${used ? ` ${used} programming block${used === 1 ? " still uses" : "s still use"} it and will compile to nothing.` : ""}`)) return;
    await this._saveCatalog(c.series_refs.map((r) => r.series_id).filter((x) => x && x !== id));
  }
}

customElements.define("cf-channel-admin", CfChannelAdmin);

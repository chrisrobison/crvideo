// broadcast-schedule-render.js -- Day/Week/Rundown/Inspector/Compare/Publish HTML
// renderers for <cf-broadcast-schedule>.

import { escapeHtml, appMediaUrl } from "../../utils.js";
import { icon, thumbHtml, swatchStyle, safeHttpUrl } from "../ui-kit.js";
import {
  WD, WEEK_HOUR_PX, dayStart, addDays, fmtTime, fmtDayLong, fmtMD, fmtDayMD, fmtStamp,
  tzShort, fmtClock, itemThumb, kindOf, KIND_LABEL, itemTitle, itemSub, compareModels,
} from "./broadcast-schedule-model.js";

function emptyDayHtml(m, viewVer, tz) {
  return `<div class="empty">No schedule for this day.<br><span class="dim">The ${escapeHtml(viewVer)} schedule covers ${escapeHtml(fmtDayLong(m.windowStart, tz))} – ${escapeHtml(fmtDayLong(m.windowEnd - 1, tz))}.</span></div>`;
}

function cardHtml(it, tz, now, selKey) {
  const kind = kindOf(it);
  const onair = it.startMs <= now && now < it.endMs;
  const past = it.endMs <= now;
  const sel = it.key === selKey;
  const title = itemTitle(it), sub = itemSub(it);
  const style = kind === "program" ? swatchStyle(it.program?.seriesId || it.id) : "";
  return `<div class="row ${onair ? "nowrow" : ""}" data-key="${escapeHtml(it.key)}">
    <div class="t">${escapeHtml(fmtTime(it.startMs, tz))}</div>
    <div class="card ${kind} ${sel ? "sel" : ""} ${past ? "past" : ""}" style="${style}">
      ${kind === "program" ? thumbHtml(itemThumb(it.raw)) : `<span class="ico">${icon(kind === "bump" ? "megaphone" : "clapper", 22)}</span>`}
      <div class="tx"><b>${onair ? `<span class="onair">ON AIR</span>` : ""}${escapeHtml(title)}</b>${sub ? `<span>${escapeHtml(sub)}</span>` : ""}</div>
      <span class="dur">${fmtClock(it.durationSec)}</span>
    </div></div>`;
}

export function renderDayHtml(items, m, viewVer, tz, now, selKey) {
  return `<div class="sched-scroll">${items.length ? items.map((it) => cardHtml(it, tz, now, selKey)).join("") : emptyDayHtml(m, viewVer, tz)}</div>`;
}

export function renderRundownHtml(items, m, viewVer, tz, now, selKey) {
  if (!items.length) return `<div class="sched-scroll">${emptyDayHtml(m, viewVer, tz)}</div>`;
  return `<div class="sched-scroll" style="padding:0"><table class="rd">
    <thead><tr><th>Start</th><th>Item</th><th>Series</th><th>Type</th><th>Duration</th><th>Status</th></tr></thead>
    <tbody>${items.map((it) => {
      const onair = it.startMs <= now && now < it.endMs;
      const past = it.endMs <= now;
      return `<tr data-key="${escapeHtml(it.key)}" class="${it.key === selKey ? "sel" : ""} ${onair ? "now" : ""} ${past ? "past" : ""}">
        <td>${escapeHtml(fmtTime(it.startMs, tz))}</td><td>${escapeHtml(it.type === "video" ? it.raw.title || itemTitle(it) : itemTitle(it))}</td>
        <td class="dim">${escapeHtml(it.program?.seriesTitle || "—")}</td><td>${KIND_LABEL[kindOf(it)]}</td><td>${fmtClock(it.durationSec)}</td>
        <td>${onair ? `<span class="onair">ON AIR</span>` : past ? `<span class="dim">Aired</span>` : `<span class="pill" data-tone="approved">Scheduled</span>`}</td></tr>`;
    }).join("")}</tbody></table></div>`;
}

export function renderWeekHtml(m, tz, wk, now, selKey) {
  const days = Array.from({ length: 7 }, (_, i) => addDays(wk, i, tz));
  const dayEnds = days.map((d) => addDays(d, 1, tz));
  const dayHours = days.map((d, i) => Math.max(1, (dayEnds[i] - d) / 3600000));
  const maxHours = Math.max(24, ...dayHours);
  const todayDs = dayStart(now, tz);
  const cols = days.map((d, idx) => {
    const de = dayEnds[idx];
    return m.programs.filter((p) => p.endMs > d && p.startMs < de).map((p) => {
      const s = Math.max(p.startMs, d), e = Math.min(p.endMs, de);
      const top = ((s - d) / 3600000) * WEEK_HOUR_PX, h = Math.max(18, ((e - s) / 3600000) * WEEK_HOUR_PX - 2);
      const firstVid = m.items.find((i) => i.programId === p.id && i.type === "video");
      const key = firstVid?.key || "";
      return `<div class="wblk ${key && key === selKey ? "sel" : ""}" data-key="${escapeHtml(key)}" style="${swatchStyle(p.seriesId)};top:${top + 1}px;height:${h}px" title="${escapeHtml(p.title)} · ${escapeHtml(fmtTime(p.startMs, tz))} – ${escapeHtml(fmtTime(p.endMs, tz))}"><b>${escapeHtml(p.seriesTitle || p.title)}</b>${h >= 32 ? `<span>${escapeHtml(fmtTime(p.startMs, tz))} – ${escapeHtml(fmtTime(p.endMs, tz))}</span>` : ""}</div>`;
    }).join("");
  });
  const tickCount = Math.ceil(maxHours);
  return `<div class="weekwrap"><div class="wgrid">
    <div class="corner"></div>
    ${days.map((d, i) => `<div class="wh ${d === todayDs ? "today" : ""}"><b>${WD[i].toUpperCase()}</b><span>${escapeHtml(fmtMD(d + 3600000, tz))}</span></div>`).join("")}
    <div class="wtimes" style="height:${maxHours * WEEK_HOUR_PX}px">${Array.from({ length: tickCount }, (_, h) => h ? `<span style="top:${h * WEEK_HOUR_PX}px">${h % 12 || 12}:00 ${h < 12 ? "AM" : "PM"}</span>` : "").join("")}</div>
    ${cols.map((html, i) => {
      const colH = dayHours[i] * WEEK_HOUR_PX;
      const nowTop = Math.min(colH, Math.max(0, ((now - days[i]) / 3600000) * WEEK_HOUR_PX));
      return `<div class="wcol" style="height:${colH}px">${html}${days[i] === todayDs ? `<div class="wnow" style="top:${nowTop}px"></div>` : ""}</div>`;
    }).join("")}
  </div></div>`;
}

export function inspectorTabHtml(tab, it, tz, block, rawUrl, channel, announcements) {
  const src = it.raw.source || {};
  const kind = kindOf(it);
  const url = safeHttpUrl(rawUrl);
  if (tab === "block") {
    if (!it.program) return `<div class="empty">This item isn't part of a programming block.</div>`;
    const rec = block?.recurrence || {};
    return `<div class="kv">
      <div>Block</div><div>${escapeHtml(it.program.title)}</div>
      <div>Block id</div><div>${escapeHtml(it.program.blockId || "—")}</div>
      <div>Airs</div><div>${block ? `${escapeHtml(rec.frequency || "daily")} at ${escapeHtml(rec.time || "")} ${escapeHtml(rec.timezone || "")}${rec.weekday ? ` (${escapeHtml(rec.weekday)})` : ""}` : "<span class=dim>Block no longer in programming.json</span>"}</div>
      <div>Slot</div><div>${escapeHtml(fmtStamp(it.program.startMs, tz))} – ${escapeHtml(fmtTime(it.program.endMs, tz))}</div>
      <div>Duration</div><div>${block ? fmtClock(block.duration) : fmtClock((it.program.endMs - it.program.startMs) / 1000)}</div>
      <div>Packing</div><div>${block?.packing?.enabled ? escapeHtml(`${block.packing.mode || "sequential"} · on unfit: ${block.packing.on_unfit || "defer"}`) : "Single episode"}</div>
      <div>Boundary</div><div>${escapeHtml(it.program.boundary || block?.boundary?.mode || "hard")}</div>
    </div><div style="margin-top:12px"><button class="outline" data-open-block>${icon("external", 15)} Open in Programming</button></div>`;
  }
  if (tab === "assets") {
    const rows = [["Media URL", it.raw.media_url], ["Source page", rawUrl], ["Provider", src.provider], ["Identifier", src.video_id || src.identifier], ["Channel", src.channel_title], ["License", src.license], ["Format", src.format], ["Availability", src.availability]].filter(([, v]) => v);
    return rows.length ? `<div class="kv">${rows.map(([k, v]) => {
      const safe = safeHttpUrl(v);
      return `<div>${escapeHtml(k)}</div><div>${safe ? `<a href="${escapeHtml(safe)}" target="_blank" rel="noopener">${escapeHtml(safe)}</a>` : escapeHtml(String(v))}</div>`;
    }).join("")}</div>`
      : `<div class="empty">${kind === "bump" ? "Bumps are rendered live from the channel's continuity theme — no media asset." : "No asset details recorded."}</div>`;
  }
  if (tab === "continuity") {
    if (!announcements) return `<div class="empty">Loading announcements…</div>`;
    const pid = it.programId;
    const nextProgId = it.type === "continuity" ? it.nextItem?.programId : null;
    const hits = announcements.filter((a) => a.toProgramId === pid || a.fromProgramId === pid || (nextProgId && a.toProgramId === nextProgId));
    return `${it.type === "continuity" ? `<div class="kv"><div>Template</div><div>${escapeHtml(it.raw.template || "—")}</div><div>Up next</div><div>${escapeHtml(it.nextItem?.raw.title || "—")}</div></div>` : ""}
      ${hits.length ? hits.map((a) => `<div class="annrow"><span class="pill" data-tone="${a.status === "ready" ? "good" : "neutral"}">${escapeHtml(a.type || "")}</span> <span class="dim">${escapeHtml(a.status || "")}${a.duration ? ` · ${Number(a.duration).toFixed(1)}s` : ""}</span><div style="margin-top:6px">${escapeHtml(a.text || "")}</div>${a.audio ? `<audio controls preload="none" src="${escapeHtml(appMediaUrl(a.audio))}"></audio>` : ""}</div>`).join("")
        : `<div class="empty">No AI announcement is attached to this slot.<br><span class="dim">Configure the announcer in Programming → ⋯ → Continuity announcer.</span></div>`}`;
  }
  // details
  const genBlock = it.program ? channel?.programming_blocks?.find((x) => x.id === it.program.blockId) : null;
  return `<div class="kv">
    <div>Start Time</div><div>${escapeHtml(fmtStamp(it.startMs, tz))} (${escapeHtml(tzShort(tz, it.startMs))})</div>
    <div>End Time</div><div>${escapeHtml(fmtTime(it.endMs, tz))} (${escapeHtml(tzShort(tz, it.endMs))})</div>
    <div>Type</div><div>${KIND_LABEL[kind]}</div>
    ${it.program ? `<div>Series</div><div><button class="link" data-open-series>${escapeHtml(it.program.seriesTitle || it.program.title)}</button> ${icon("external", 13)}</div>` : ""}
    ${it.type === "video" ? `<div>Episode</div><div>${escapeHtml(it.raw.title || it.id)}</div>` : ""}
    ${url ? `<div>Source</div><div><a href="${escapeHtml(url)}" target="_blank" rel="noopener">${escapeHtml(src.provider || "source")} ${icon("external", 13)}</a></div>` : ""}
    <div>Duration</div><div>${fmtClock(it.durationSec)}</div>
    ${it.program ? `<div>Generated From</div><div><button class="link" data-open-block>${escapeHtml(it.program.blockId ? `Block: ${it.program.title}` : it.program.title)}</button> ${icon("external", 13)}<div class="dim" style="font-size:12px">${genBlock ? `${escapeHtml(genBlock.recurrence?.frequency || "")} · ${escapeHtml(genBlock.recurrence?.time || "")} · ${genBlock.packing?.enabled ? "packed" : "single episode"}` : ""}</div></div>` : ""}
  </div>`;
}

export function renderInspectorHtml(it, tz, block, rawUrl, tab, channel, announcements) {
  if (!it) {
    return `<div class="panel-head"><h2>${icon("calendar", 18)} Scheduled Item</h2></div><div class="empty">Select an item in the schedule to inspect it.</div>`;
  }
  const kind = kindOf(it);
  const url = safeHttpUrl(rawUrl);
  const title = itemTitle(it);
  const sub = it.type === "video" ? it.raw.title : itemSub(it);
  return `
    <div class="panel-head"><h2>${icon("calendar", 18)} Scheduled Item</h2></div>
    <div class="insp-top">
      ${kind === "program"
        ? `<div class="pic" ${url ? `data-open="${escapeHtml(url)}"` : ""}>${thumbHtml(itemThumb(it.raw))}${url ? `<div class="play"><span>${icon("play", 22)}</span></div>` : ""}</div>`
        : `<div class="pic bumpic">${icon(kind === "bump" ? "megaphone" : "clapper", 44)}</div>`}
      <div style="min-width:0">
        <h3>${escapeHtml(title)}</h3>
        ${sub ? `<div class="ep">${escapeHtml(sub)}</div>` : ""}
        <div class="meta">${icon("clock", 15)} ${fmtClock(it.durationSec)}</div>
        <span class="pill" data-tone="${kind === "program" ? "good" : "accent"}">${kind === "program" ? icon("check", 13) : ""} ${KIND_LABEL[kind]}</span>
      </div>
    </div>
    <div class="tabs pill-tabs insp-tabs">${[["details", "Details"], ["block", "Programming Block"], ["assets", "Assets"], ["continuity", "Continuity"]].map(([k, l]) => `<button data-tab="${k}" class="${tab === k ? "on" : ""}">${l}</button>`).join("")}</div>
    <div class="insp-body">${inspectorTabHtml(tab, it, tz, block, rawUrl, channel, announcements)}</div>`;
}

function cellHtml(side) {
  if (!side) return `<span class="dim">— none —</span>`;
  return `<div class="cell">${thumbHtml(side.ep ? itemThumb(side.ep.raw) : "")}<div style="min-width:0"><b>${escapeHtml(side.p.seriesTitle || side.p.title)}</b><span>${escapeHtml(side.ep?.raw.title || "")}</span></div></div>`;
}

export function renderCompareHtml(sides, cmpMode, prevState, hasProp, compiling, chId, tz) {
  const head = (title, sub, pills = "") => `<div class="cmp-head">${icon("swap", 24)}<div><h2>${title}</h2><p>${sub}</p></div><div class="pills">${pills}</div></div>`;
  const foot = `<div class="cmp-foot">${icon("info", 17)} <span>No changes are applied until you publish the proposed schedule.</span><span class="spacer"></span>
    <button class="outline compile" ${compiling || !chId ? "disabled" : ""}>${icon("play", 15)} ${compiling ? "Compiling…" : "Compile Preview"}</button>
    <button class="primary publish" ${hasProp && !compiling ? "" : "disabled"} title="${hasProp ? "" : "Compile a preview first"}">${icon("cloudUp", 16)} Publish Schedule…</button></div>`;
  if (!sides) {
    const msg = cmpMode === "history"
      ? (prevState === undefined ? "Loading previous publish…" : "There is no previous publish on record (schedule.json.bak) for this channel.")
      : "No proposed schedule yet. Compile a preview to see how the saved programming would change the live schedule.";
    return `${head(cmpMode === "history" ? "Change History" : "Schedule Changes (Preview)", cmpMode === "history" ? "Compare the previous publish with the live schedule." : "Compare the published schedule with the proposed changes.")}
      <div class="empty" style="padding:18px">${escapeHtml(msg)}</div>${foot}`;
  }
  const cmp = compareModels(sides.a, sides.b);
  const rows = cmp.rows.slice(0, 200);
  return `${head(sides.title, sides.sub, `<span class="pill" data-tone="accent">${cmp.rows.length} change${cmp.rows.length === 1 ? "" : "s"}</span><span class="pill">${cmp.unchanged} unchanged</span>`)}
    <div class="cmp-table">${rows.length ? `<table><thead><tr><th style="width:190px">Time</th><th>${sides.la}</th><th>${sides.lb}</th></tr></thead><tbody>
      ${rows.map((r) => `<tr class="${r.kind}"><td><span style="display:inline-flex;gap:9px;align-items:center">${icon(r.kind === "added" ? "plus" : r.kind === "removed" ? "x" : "swap", 15)}<span>${escapeHtml(fmtDayMD(r.t, tz))}<br><span class="dim">${escapeHtml(fmtTime(r.t, tz))} – ${escapeHtml(fmtTime((r.b || r.a).p.endMs, tz))}</span></span></span></td><td>${cellHtml(r.a)}</td><td>${cellHtml(r.b)}</td></tr>`).join("")}
    </tbody></table>` : `<div class="empty" style="padding:18px">No differences in the overlapping window (${escapeHtml(fmtMD(cmp.lo, tz))} – ${escapeHtml(fmtMD(cmp.hi - 1, tz))}).</div>`}</div>
    ${cmp.rows.length > rows.length ? `<div class="cmp-foot dim">Showing the first ${rows.length} of ${cmp.rows.length} changes.</div>` : ""}${foot}`;
}

export function renderPublishDialogHtml(channelName, prop, pub, params, tz) {
  const n = compareModels(pub, prop);
  return `
    <div class="dlg-head"><h2>Publish schedule — ${escapeHtml(channelName)}</h2><button class="icon close" aria-label="Close">${icon("x", 17)}</button></div>
    <div class="dlg-body">
      <p style="margin-top:0">This runs <code>channels/publish.php</code> for real and <b>overwrites the live <code>schedule.json</code></b> (the previous one is kept as <code>.bak</code>). Players pick up the new schedule on their next load.</p>
      <div class="kv">
        <div>Window</div><div>${escapeHtml(fmtMD(prop.windowStart, tz))} – ${escapeHtml(fmtMD(prop.windowEnd - 1, tz))} (${params.days} days from ${escapeHtml(params.window_start)}, ${escapeHtml(params.window_timezone)})</div>
        <div>Changes</div><div>${n.rows.length} changed program slot${n.rows.length === 1 ? "" : "s"}, ${n.unchanged} unchanged</div>
      </div>
      <div class="actions-row" style="display:flex;gap:8px;justify-content:flex-end;margin-top:16px"><button class="cancel">Cancel</button><button class="primary go">${icon("cloudUp", 16)} Publish now</button></div>
      <pre class="output hidden"></pre>
    </div>`;
}

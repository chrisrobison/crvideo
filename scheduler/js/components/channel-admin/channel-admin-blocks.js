// channel-admin-blocks.js -- constants, time/recurrence helpers, validation,
// and block-editor rendering/mutation helpers for <cf-channel-admin>.

import { escapeHtml } from "../../utils.js";
import { icon, thumbHtml } from "../ui-kit.js";

export const WEEKDAYS = ["monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday"];
export const DAY_ABBR = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"];
export const PACKING_MODES = [["sequential", "Sequential (keep order)"], ["best_fit", "Best fit (minimize gaps)"], ["hybrid", "Hybrid (order, then fill)"]];
export const ON_UNFIT_POLICIES = [["defer", "Defer to a bigger slot"], ["skip_for_block", "Skip for this block"], ["allow_overrun", "Allow overrun"]];
export const BOUNDARY_MODES = [["hard", "Hard (never starts late)"], ["soft", "Soft (prefer to fit, may use filler)"], ["elastic", "Elastic (may start late)"]];
export const DURATIONS = [900, 1200, 1800, 2700, 3600, 5400, 7200, 10800, 14400];
export const HOUR_PX = 46;

export const pad2 = (n) => String(n).padStart(2, "0");

export function parseHM(t) {
  const m = /^(\d{1,2}):(\d{2})/.exec(String(t || ""));
  return m ? Number(m[1]) * 60 + Number(m[2]) : 0;
}

/** "13:05" -> "1:05 PM"; withSuffix=false -> "1:05". */
export function fmt12(min, withSuffix = true) {
  const m = ((min % 1440) + 1440) % 1440;
  const h24 = Math.floor(m / 60);
  const h = h24 % 12 || 12;
  return `${h}:${pad2(m % 60)}${withSuffix ? (h24 < 12 ? " AM" : " PM") : ""}`;
}

export function fmtDuration(sec) {
  const m = Math.round(sec / 60);
  if (m % 60 === 0) return `${m / 60} hour${m === 60 ? "" : "s"}`;
  if (m > 60) return `${Math.floor(m / 60)}h ${m % 60}m`;
  return `${m} min`;
}

export function fmtShort(sec) {
  const m = Math.round(sec / 60);
  return m % 60 === 0 ? `${m / 60}h` : m > 60 ? `${Math.floor(m / 60)}h${m % 60}m` : `${m}m`;
}

export function mondayOf(date) {
  const d = new Date(date.getFullYear(), date.getMonth(), date.getDate());
  d.setDate(d.getDate() - ((d.getDay() + 6) % 7));
  return d;
}

const MONTHS = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
export const monthDay = (d) => `${MONTHS[d.getMonth()]} ${d.getDate()}`;

export function tzLabel(tz) {
  try {
    const short = new Intl.DateTimeFormat("en-US", { timeZone: tz, timeZoneName: "short" }).formatToParts(new Date()).find((p) => p.type === "timeZoneName")?.value;
    return short ? `${tz} (${short})` : tz;
  } catch { return tz; }
}

/** Which weekday columns (0=Mon..6=Sun) a block airs on, for the displayed week's dates. */
export function blockDays(block, weekDates) {
  const rec = block.recurrence || {};
  if (rec.frequency === "weekly") {
    const i = WEEKDAYS.indexOf(String(rec.weekday || "").toLowerCase());
    return i >= 0 ? [i] : [];
  }
  if (rec.frequency === "monthly") {
    const dom = Number(rec.day_of_month) || 1;
    return weekDates.map((d, i) => (d.getDate() === dom ? i : -1)).filter((i) => i >= 0);
  }
  return [0, 1, 2, 3, 4, 5, 6];
}

export function recurrenceSummary(block) {
  const rec = block.recurrence || {};
  if (rec.frequency === "weekly") return `${DAY_ABBR[Math.max(0, WEEKDAYS.indexOf(String(rec.weekday || "").toLowerCase()))]} (weekly)`;
  if (rec.frequency === "monthly") return `Day ${rec.day_of_month || 1} (monthly)`;
  return "Mon – Sun (daily)";
}

let uidSeq = 0;
export const nextUid = () => ++uidSeq;
export const stripLocal = (b) => { const { _uid, _new, ...rest } = b; return rest; };

export function blankBlock(seriesId, seriesTitle, weekdayIdx, startMin, tz) {
  const idBase = String(seriesId || "block").replace(/[^a-z0-9-]/g, "-");
  return {
    _uid: nextUid(), _new: true,
    id: `${idBase}-${Math.random().toString(36).slice(2, 6)}`,
    title: seriesTitle || "",
    type: "series",
    series_id: seriesId || "",
    recurrence: weekdayIdx == null
      ? { frequency: "daily", time: `${pad2(Math.floor(startMin / 60))}:${pad2(startMin % 60)}`, timezone: tz }
      : { frequency: "weekly", weekday: WEEKDAYS[weekdayIdx], time: `${pad2(Math.floor(startMin / 60))}:${pad2(startMin % 60)}`, timezone: tz },
    duration: 3600,
    rotation: { mode: "sequential", loop: true, anchor_date: new Date().toISOString().slice(0, 10) },
    boundary: { mode: "hard" },
  };
}

export function validateBlocks(blocks) {
  const ids = new Set();
  for (const b of blocks) {
    if (!b.id) return "A block has no id (Metadata tab).";
    if (!/^[a-z0-9][a-z0-9-]*$/i.test(b.id)) return `Block id "${b.id}" may only contain letters, digits and dashes.`;
    if (ids.has(b.id)) return `Two blocks share the id "${b.id}".`;
    ids.add(b.id);
    if (!b.series_id) return `Block "${b.id}" has no series.`;
    if (!(b.duration > 0)) return `Block "${b.id}" needs a duration.`;
    if (!/^\d{1,2}:\d{2}$/.test(b.recurrence?.time || "")) return `Block "${b.id}" needs a start time.`;
    if (!b.recurrence?.timezone) return `Block "${b.id}" needs a timezone.`;
    if (!b.rotation?.anchor_date) return `Block "${b.id}" needs a rotation anchor date (Block Settings).`;
  }
  return null;
}

export function seriesStatusCounts(s) {
  const k = { approved: 0, candidate: 0, rejected: 0, disabled: 0 };
  if (Array.isArray(s?.episodes)) {
    for (const e of s.episodes) if (e.status in k) k[e.status]++;
  } else if (s?.status_counts && typeof s.status_counts === "object") {
    for (const key of Object.keys(k)) k[key] = Number(s.status_counts[key]) || 0;
  }
  return k;
}

export function blockSettingsHtml(b) {
  const rec = b.recurrence || {};
  const freq = rec.frequency || "daily";
  const wd = WEEKDAYS.indexOf(String(rec.weekday || "").toLowerCase());
  const packing = b.packing || {};
  const pOn = packing.enabled === true;
  const boundary = b.boundary || {};
  const bMode = boundary.mode || "hard";
  const dur = Number(b.duration) || 0;
  const durOpts = DURATIONS.includes(dur) ? DURATIONS : [...DURATIONS, dur].sort((x, y) => x - y);
  return `
    <div class="sect"><h3>${icon("repeat", 17)} Recurrence</h3><div class="rows">
      <div class="frow"><label>Pattern</label><select data-f="freq">${[["daily", "Daily"], ["weekly", "Weekly"], ["monthly", "Monthly"]].map(([v, l]) => `<option value="${v}" ${v === freq ? "selected" : ""}>${l}</option>`).join("")}</select></div>
      ${freq === "monthly"
        ? `<div class="frow"><label>Day of month</label><input type="number" min="1" max="31" data-f="dom" value="${rec.day_of_month || 1}"></div>`
        : `<div class="frow"><label>Days</label><div class="days">${DAY_ABBR.map((d, i) => `<label class="daychip ${freq === "daily" ? "off" : ""}"><input type="${freq === "daily" ? "checkbox" : "radio"}" name="wd" data-f="wd" value="${i}" ${freq === "daily" || i === wd ? "checked" : ""} ${freq === "daily" ? "disabled" : ""}>${d}</label>`).join("")}</div></div>
           ${freq === "weekly" ? `<div class="hint-note" style="margin-left:128px">A block repeats on one weekday. For several days, use Daily or duplicate the block.</div>` : ""}`}
    </div></div>
    <div class="sect"><h3>${icon("clock", 17)} Duration &amp; Timing</h3><div class="rows">
      <div class="frow"><label>Start Time</label><div class="inline"><input type="time" data-f="time" value="${escapeHtml(rec.time || "00:00")}"><select data-f="duration">${durOpts.map((d) => `<option value="${d}" ${d === dur ? "selected" : ""}>${fmtDuration(d)}${DURATIONS.includes(d) ? "" : " (custom)"}</option>`).join("")}</select></div></div>
      <div class="frow"><label>Timezone</label><input data-f="tz" value="${escapeHtml(rec.timezone || "UTC")}" placeholder="America/Los_Angeles"></div>
    </div></div>
    <div class="sect"><h3>${icon("play", 17)} Episode Rotation</h3><div class="rows">
      <div class="frow"><label>Rotation Mode</label><select data-f="rot-mode" disabled><option>Sequential (in order)</option></select></div>
      <div class="frow"><label>Anchor date</label><input type="date" data-f="anchor" value="${escapeHtml(b.rotation?.anchor_date || "")}"></div>
      <label class="check" style="margin-left:128px"><input type="checkbox" data-f="loop" ${b.rotation?.loop !== false ? "checked" : ""}> Loop when reaching the end</label>
    </div></div>
    <div class="sect"><h3>${icon("layers", 17)} Packing &amp; Fit</h3><div class="rows">
      <div class="frow"><label>Packing Mode</label><select data-f="pack-mode"><option value="" ${pOn ? "" : "selected"}>Single episode (no packing)</option>${PACKING_MODES.map(([v, l]) => `<option value="${v}" ${pOn && (packing.mode || "sequential") === v ? "selected" : ""}>${l}</option>`).join("")}</select></div>
      ${pOn ? `
      <div class="frow"><label>On Unfit</label><select data-f="pack-unfit">${ON_UNFIT_POLICIES.map(([v, l]) => `<option value="${v}" ${(packing.on_unfit || "defer") === v ? "selected" : ""}>${l}</option>`).join("")}</select></div>
      <div class="frow"><label>Keep free (s)</label><div class="inline"><input type="number" min="0" data-f="pack-min" value="${packing.minimum_remaining ?? 0}" title="Leave at least this much time"><input type="number" min="0" data-f="pack-margin" value="${packing.safety_margin ?? 0}" title="Safety margin (seconds)"></div></div>
      <label class="check" style="margin-left:128px"><input type="checkbox" data-f="pack-repeat" ${packing.allow_repeat_within_block ? "checked" : ""}> Allow the same episode twice in one airing</label>
      <div class="hint-note" style="margin-left:128px">Keep free = minimum remaining · safety margin. “Defer” waits for a bigger slot rather than guessing.</div>` : ""}
    </div></div>
    <div class="sect"><h3>${icon("swap", 17)} Boundary Behavior</h3><div class="rows">
      <div class="frow"><label>Boundary</label><select data-f="b-mode">${BOUNDARY_MODES.map(([v, l]) => `<option value="${v}" ${v === bMode ? "selected" : ""}>${l}</option>`).join("")}</select></div>
      ${bMode !== "hard" ? `<div class="frow"><label>Max delay (s)</label><input type="number" min="0" data-f="b-delay" value="${boundary.max_delay ?? 300}"></div>` : ""}
    </div></div>`;
}

export function blockContentHtml(b, seriesSummary, detail, catalogSeries, loadingDetail) {
  const k = seriesStatusCounts(detail || seriesSummary);
  const eps = Array.isArray(detail?.episodes) ? detail.episodes : null;
  const approved = eps ? eps.filter((e) => e.status === "approved").slice(0, 8) : [];
  const options = (catalogSeries.some((x) => x.id === b.series_id) ? [] : [{ id: b.series_id, title: b.series_id }]).concat(catalogSeries);
  const rotationHtml = eps
    ? (approved.map((e) => `<div class="ep-mini">${thumbHtml(e.thumbnail_url)}<span>${escapeHtml(e.title)}</span></div>`).join("") || `<span class="hint-note">Nothing approved yet.</span>`)
    : loadingDetail ? `<span class="hint-note">Loading approved episodes…</span>` : `<span class="hint-note">Select a series to view approved episodes.</span>`;
  return `
    <div class="sect"><h3>${icon("film", 17)} Series</h3><div class="rows">
      <div class="frow"><label>Series</label><select data-f="series">${options.map((x) => `<option value="${escapeHtml(x.id)}" ${x.id === b.series_id ? "selected" : ""}>${escapeHtml(x.title)}</option>`).join("")}</select></div>
      <div class="hint-note">Only series in this channel's catalog can be scheduled. Use + in Shows &amp; Series to add more.</div>
      <div class="chip-row"><span class="pill" data-tone="approved">${k.approved} approved</span><span class="pill" data-tone="candidate">${k.candidate} candidate</span><span class="pill" data-tone="rejected">${k.rejected} rejected</span></div>
      ${k.approved === 0 ? `<div class="warn-note">No approved episodes — this block will compile to nothing until some are approved in Series Review.</div>` : ""}
    </div></div>
    <div class="sect"><h3>${icon("list", 17)} Next in rotation</h3><div class="rows">${rotationHtml}</div></div>`;
}

export function blockMetaHtml(b, seriesTitle) {
  return `
    <div class="sect"><h3>${icon("info", 17)} Metadata</h3><div class="rows">
      <div class="frow"><label>Block id</label><input data-f="id" value="${escapeHtml(b.id || "")}"></div>
      <div class="frow"><label>Title</label><input data-f="title" value="${escapeHtml(b.title || "")}" placeholder="${escapeHtml(seriesTitle)}"></div>
      <div class="frow" style="align-items:start"><label>Description</label><textarea data-f="desc" rows="4">${escapeHtml(b.description || "")}</textarea></div>
      <div class="hint-note">The id is the block's stable key (used in schedule occurrence ids and rotation state) — change it only for new blocks.</div>
    </div></div>`;
}

export function applyBlockField(b, el, seriesTitleOf) {
  const f = el.dataset.f;
  const rec = (b.recurrence = b.recurrence || {});
  let full = false;
  switch (f) {
    case "freq":
      rec.frequency = el.value;
      if (el.value === "weekly" && !rec.weekday) rec.weekday = "monday";
      if (el.value === "monthly" && !rec.day_of_month) rec.day_of_month = 1;
      if (el.value !== "weekly") delete rec.weekday;
      if (el.value !== "monthly") delete rec.day_of_month;
      full = true; break;
    case "wd": rec.weekday = WEEKDAYS[Number(el.value)]; break;
    case "dom": rec.day_of_month = Math.min(31, Math.max(1, Number(el.value) || 1)); break;
    case "time": if (el.value) rec.time = el.value; break;
    case "tz": rec.timezone = el.value.trim(); break;
    case "duration": b.duration = Number(el.value) || 0; break;
    case "anchor": b.rotation = { ...(b.rotation || { mode: "sequential" }), anchor_date: el.value }; break;
    case "loop": b.rotation = { ...(b.rotation || { mode: "sequential" }), loop: el.checked }; break;
    case "pack-mode":
      if (!el.value) b.packing = { ...(b.packing || {}), enabled: false };
      else b.packing = { on_unfit: "defer", minimum_remaining: 0, ...(b.packing || {}), enabled: true, mode: el.value };
      full = true; break;
    case "pack-unfit": b.packing = { ...b.packing, on_unfit: el.value }; break;
    case "pack-min": b.packing = { ...b.packing, minimum_remaining: Math.max(0, Number(el.value) || 0) }; break;
    case "pack-margin": b.packing = { ...b.packing, safety_margin: Math.max(0, Number(el.value) || 0) }; break;
    case "pack-repeat": b.packing = { ...b.packing, allow_repeat_within_block: el.checked }; break;
    case "b-mode":
      b.boundary = el.value === "hard" ? { mode: "hard" } : { mode: el.value, max_delay: b.boundary?.max_delay ?? 300 };
      full = true; break;
    case "b-delay": b.boundary = { ...b.boundary, max_delay: Math.max(0, Number(el.value) || 0) }; break;
    case "series": {
      const oldTitle = seriesTitleOf(b.series_id);
      b.series_id = el.value;
      if (!b.title || b.title === oldTitle) b.title = seriesTitleOf(el.value);
      full = true; break;
    }
    case "id": b.id = el.value.trim(); break;
    case "title": b.title = el.value; break;
    case "desc": b.description = el.value; break;
    default: return null;
  }
  // Drop packing sub-keys when the policy is off so the saved block stays minimal.
  if (b.packing && b.packing.enabled === false) b.packing = { enabled: false };
  return { full };
}

export function cssEscape(s) {
  return String(s).replace(/["\\]/g, "\\$&");
}

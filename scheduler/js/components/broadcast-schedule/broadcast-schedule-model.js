// broadcast-schedule-model.js -- timezone helpers, schedule model builder,
// and null-safe published-vs-proposed comparison for <cf-broadcast-schedule>.

export const DAY_MS = 86400000;
export const WD = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"];
export const WEEK_HOUR_PX = 40;

// ---------- timezone-aware helpers (Intl only; no library) ----------

const dtfCache = new Map();
function dtf(tz, opts, key) {
  const k = `${tz}|${key}`;
  if (!dtfCache.has(k)) dtfCache.set(k, new Intl.DateTimeFormat("en-US", { timeZone: tz, ...opts }));
  return dtfCache.get(k);
}

export function tzParts(ms, tz) {
  const p = {};
  for (const x of dtf(tz, { hourCycle: "h23", year: "numeric", month: "numeric", day: "numeric", hour: "numeric", minute: "numeric", second: "numeric", weekday: "short" }, "parts").formatToParts(new Date(ms))) p[x.type] = x.value;
  return { y: +p.year, m: +p.month, d: +p.day, h: +p.hour % 24, mi: +p.minute, s: +p.second, wd: WD.indexOf(p.weekday) };
}

/** Epoch ms of local y-m-d h:mi in `tz` (handles DST by one correction pass). */
export function zonedEpoch(y, m, d, h, mi, tz) {
  const want = Date.UTC(y, m - 1, d, h, mi);
  let guess = want;
  for (let i = 0; i < 2; i++) {
    const p = tzParts(guess, tz);
    guess = want - (Date.UTC(p.y, p.m - 1, p.d, p.h, p.mi, p.s) - guess);
  }
  return guess;
}

export const dayStart = (ms, tz) => { const p = tzParts(ms, tz); return zonedEpoch(p.y, p.m, p.d, 0, 0, tz); };
export const addDays = (dayStartMs, n, tz) => { const p = tzParts(dayStartMs + 12 * 3600000, tz); return zonedEpoch(p.y, p.m, p.d + n, 0, 0, tz); };
export const weekIndex = (ms, tz) => { const p = tzParts(ms + 12 * 3600000, tz); return p.wd < 0 ? 0 : p.wd; };
export const mondayOf = (ms, tz) => addDays(dayStart(ms, tz), -weekIndex(dayStart(ms, tz), tz), tz);

export const fmtTime = (ms, tz) => dtf(tz, { hour: "numeric", minute: "2-digit" }, "time").format(new Date(ms));
export const fmtDayLong = (ms, tz) => dtf(tz, { weekday: "short", month: "short", day: "numeric", year: "numeric" }, "dayLong").format(new Date(ms));
export const fmtMD = (ms, tz) => dtf(tz, { month: "short", day: "numeric" }, "md").format(new Date(ms));
export const fmtDayMD = (ms, tz) => dtf(tz, { weekday: "short", month: "short", day: "numeric" }, "dmd").format(new Date(ms));
export const fmtStamp = (ms, tz) => `${fmtDayLong(ms, tz)} ${fmtTime(ms, tz)}`;
export const ymd = (ms, tz) => { const p = tzParts(ms, tz); return `${p.y}-${String(p.m).padStart(2, "0")}-${String(p.d).padStart(2, "0")}`; };

export function tzName(tz) {
  try {
    const parts = dtf(tz, { timeZoneName: "longGeneric" }, "long").formatToParts(new Date());
    const long = parts.find((p) => p.type === "timeZoneName")?.value;
    const short = dtf(tz, { timeZoneName: "shortGeneric" }, "short").formatToParts(new Date()).find((p) => p.type === "timeZoneName")?.value;
    return long ? `${long}${short ? ` (${short})` : ""}` : tz;
  } catch { return tz; }
}

export function tzShort(tz, ms) {
  try { return dtf(tz, { timeZoneName: "short" }, "abbr").formatToParts(new Date(ms)).find((p) => p.type === "timeZoneName")?.value || tz; } catch { return tz; }
}

export function fmtClock(sec) {
  const t = Math.max(0, Math.round(sec));
  const h = Math.floor(t / 3600), m = Math.floor((t % 3600) / 60), s = t % 60;
  return `${h}:${String(m).padStart(2, "0")}:${String(s).padStart(2, "0")}`;
}

export function agoLabel(ms) {
  const s = Math.max(0, Math.round((Date.now() - ms) / 1000));
  if (s < 60) return "just now";
  if (s < 3600) return `${Math.round(s / 60)} minute${Math.round(s / 60) === 1 ? "" : "s"} ago`;
  return `${Math.round(s / 3600)} hour${Math.round(s / 3600) === 1 ? "" : "s"} ago`;
}

// ---------- schedule model ----------

/** Thumbnail for a resolved item (YouTube id or Internet Archive identifier), when derivable. */
export function itemThumb(it) {
  const src = it.source || {};
  const yt = src.video_id || (String(it.id || "").startsWith("yt-") ? String(it.id).slice(3) : "");
  if (yt && (src.provider === "youtube" || !src.provider)) return `https://i.ytimg.com/vi/${encodeURIComponent(yt)}/mqdefault.jpg`;
  const ia = src.identifier || (src.page_url || "").match(/archive\.org\/details\/([^/?#]+)/)?.[1];
  return ia ? `https://archive.org/services/img/${encodeURIComponent(ia)}` : "";
}

/** Flatten a schedule.json into absolute-time items and programs. */
export function buildModel(sched, anchorMs) {
  const programs = (sched.programs || []).map((p) => ({
    id: p.occurrence_id, blockId: p.block_id, title: p.title || p.series_title || "Program", seriesId: p.series_id, seriesTitle: p.series_title || p.title,
    description: p.description, boundary: p.boundary_mode,
    startMs: anchorMs + (p.start ?? p.nominal_start ?? 0) * 1000, endMs: anchorMs + (p.end ?? p.nominal_end ?? 0) * 1000,
  })).sort((a, b) => a.startMs - b.startMs);
  const progById = new Map(programs.map((p) => [p.id, p]));
  const items = [];
  const byId = new Map();
  for (const b of sched.blocks || []) {
    const base = anchorMs + (b.relative_start || 0) * 1000;
    (b.items || []).forEach((it, i) => {
      const o = {
        key: `${b.block}:${i}`, type: it.type, id: it.id, raw: it,
        startMs: base + (it.start || 0) * 1000, durationSec: it.duration || 0,
        programId: it.program_id, program: progById.get(it.program_id) || null,
      };
      o.endMs = o.startMs + o.durationSec * 1000;
      items.push(o);
      if (it.type === "video" && !byId.has(it.id)) byId.set(it.id, o);
    });
  }
  items.sort((a, b) => a.startMs - b.startMs);
  for (const it of items) if (it.type === "continuity") it.nextItem = byId.get(it.raw.next_program_id) || null;
  const first = items[0]?.startMs ?? anchorMs;
  const last = items.length ? Math.max(...items.slice(-5).map((i) => i.endMs)) : anchorMs;
  const w = sched._publish?.window;
  return {
    raw: sched, programs, items, anchorMs,
    windowStart: w?.start ? Date.parse(w.start) : first,
    windowEnd: w?.end ? Date.parse(w.end) : last,
    generatedAt: sched._publish?.generated_at ? Date.parse(sched._publish.generated_at) : null,
  };
}

export const kindOf = (it) => (it.type === "video" ? "program" : it.type === "continuity" ? "bump" : "filler");
export const KIND_LABEL = { program: "Program", bump: "Channel Bump", filler: "Interstitial" };

export function itemTitle(it) {
  if (it.type === "video") return it.program?.seriesTitle || it.raw.title || "Program";
  if (it.type === "continuity") return "Channel Bump";
  return it.raw.title || "Interstitial";
}

export function itemSub(it) {
  if (it.type === "video") return it.raw.title && it.raw.title !== itemTitle(it) ? it.raw.title : "";
  if (it.type === "continuity") return it.nextItem ? `Up next: ${it.nextItem.raw.title || itemTitle(it.nextItem)}` : "Coming up…";
  return it.raw.template || "";
}

/** Programs of A vs B aligned by start time -> rows + counts, over their overlapping window (null-safe). */
export function compareModels(a, b) {
  if (!a && !b) return { rows: [], unchanged: 0, lo: 0, hi: 0 };
  const firstEp = (m, p) => m.items.find((i) => i.programId === p.id && i.type === "video");
  if (!a) {
    const lo = b.windowStart, hi = b.windowEnd;
    const rows = b.programs
      .filter((p) => p.startMs >= lo && p.startMs < hi)
      .sort((x, y) => x.startMs - y.startMs)
      .map((p) => ({ t: p.startMs, kind: "added", a: null, b: { p, ep: firstEp(b, p) } }));
    return { rows, unchanged: 0, lo, hi };
  }
  if (!b) {
    const lo = a.windowStart, hi = a.windowEnd;
    const rows = a.programs
      .filter((p) => p.startMs >= lo && p.startMs < hi)
      .sort((x, y) => x.startMs - y.startMs)
      .map((p) => ({ t: p.startMs, kind: "removed", a: { p, ep: firstEp(a, p) }, b: null }));
    return { rows, unchanged: 0, lo, hi };
  }
  const lo = Math.max(a.windowStart, b.windowStart), hi = Math.min(a.windowEnd, b.windowEnd);
  const epSig = (m, p) => m.items.filter((i) => i.programId === p.id && i.type === "video").map((i) => i.id).join("|");
  const A = new Map(a.programs.filter((p) => p.startMs >= lo && p.startMs < hi).map((p) => [p.startMs, p]));
  const B = new Map(b.programs.filter((p) => p.startMs >= lo && p.startMs < hi).map((p) => [p.startMs, p]));
  const rows = [];
  let unchanged = 0;
  for (const t of [...new Set([...A.keys(), ...B.keys()])].sort((x, y) => x - y)) {
    const pa = A.get(t), pb = B.get(t);
    const same = pa && pb && pa.seriesId === pb.seriesId && pa.endMs === pb.endMs && epSig(a, pa) === epSig(b, pb);
    if (same) { unchanged++; continue; }
    rows.push({
      t, kind: !pa ? "added" : !pb ? "removed" : "changed",
      a: pa && { p: pa, ep: firstEp(a, pa) }, b: pb && { p: pb, ep: firstEp(b, pb) },
    });
  }
  return { rows, unchanged, lo, hi };
}

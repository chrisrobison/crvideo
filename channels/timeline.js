// channels/timeline.js -- pure schedule timeline projections and O(log N) lookups.

import { now } from "./clock.js";
import { resolveProvider } from "./player-adapters.js";

// Tokens treated as acronyms: left as-is even inside a shouted run.
const TITLE_CASE_ACRONYMS = new Set([
  "dw", "us", "uk", "usa", "un", "eu", "uae", "rok", "nyc", "la", "tv",
  "rv", "atv", "diy", "fbi", "cia", "nasa", "gps", "atm", "suv", "ok",
]);

const TITLE_CASE_MINOR_WORDS = new Set([
  "a", "an", "and", "as", "at", "but", "by", "for", "from", "in", "into",
  "nor", "of", "on", "onto", "or", "over", "so", "the", "to", "up", "vs",
  "via", "with", "yet",
]);

const isAllCapsCore = (tok) => {
  const core = tok.replace(/[^A-Za-z]/g, "");
  return core.length >= 2 && core === core.toUpperCase();
};

/** Turns YouTube-style ALL-CAPS "SHOUTING" into normal title case, one
 *  word at a time, so it only ever touches text that was actually
 *  all-caps -- an already mixed-case title (or the mixed-case part of a
 *  partly-shouted one, e.g. a parenthetical) passes through byte-for-byte. */
export function fixShoutingTitle(title) {
  if (!title) return title;
  const tokens = title.split(" ");
  const flags = tokens.map(isAllCapsCore);
  const n = tokens.length;
  return tokens.map((tok, i) => {
    const bare = tok.toLowerCase().replace(/^[^a-z]+|[^a-z]+$/g, "");
    if (!flags[i] || TITLE_CASE_ACRONYMS.has(bare)) return tok;
    let run = 1;
    for (let j = i - 1; j >= 0 && flags[j]; j--) run++;
    for (let j = i + 1; j < n && flags[j]; j++) run++;
    const coreLen = tok.replace(/[^A-Za-z]/g, "").length;
    if (run < 2 && coreLen < 5) return tok;
    const lower = tok.toLowerCase();
    if (i > 0 && TITLE_CASE_MINOR_WORDS.has(bare)) return lower;
    return lower.replace(/[a-z]/, (c) => c.toUpperCase());
  }).join(" ");
}

const mod = (a, n) => ((a % n) + n) % n;

/** First entry index whose `end > pos`, or `entries.length` if none. */
function firstEndingAfter(entries, pos) {
  let lo = 0, hi = entries.length;
  while (lo < hi) {
    const mid = (lo + hi) >> 1;
    if (entries[mid].end > pos) hi = mid;
    else lo = mid + 1;
  }
  return lo;
}

/** Flatten ia-import's blocks into one sorted list of entries with start/end
 *  in seconds from the start of the cycle. */
export function buildTimeline(schedule, anchor = 0, formatTitle = null) {
  const entries = [];
  let blockStart = 0;
  for (const block of schedule.blocks || []) {
    const length = Number(block.duration);
    if (!(length > 0)) continue;
    for (const item of block.items || []) {
      const start = blockStart + Number(item.start);
      const end = start + Number(item.duration);
      if (!(end > start)) continue;
      entries.push(mapScheduleItem(item, start, end, formatTitle));
    }
    blockStart += length;
  }
  if (!entries.length || !(blockStart > 0)) throw new Error("Schedule has nothing to air.");
  entries.sort((a, b) => a.start - b.start);
  return { entries, cycle: blockStart, anchor };
}

/** The GUIDE-facing projection of a published schedule.json or compact epg.json. */
export function buildEpgTimeline(schedule, anchor = 0, formatTitle = null) {
  const programsById = new Map();
  for (const p of schedule.programs || []) {
    if (p && typeof p.occurrence_id === "string") programsById.set(p.occurrence_id, p);
  }

  const episodesByProgram = new Map();
  const entries = [];
  let blockStart = 0;
  for (const block of schedule.blocks || []) {
    const length = Number(block.duration);
    if (!(length > 0)) continue;
    for (const item of block.items || []) {
      const start = blockStart + Number(item.start);
      const end = start + Number(item.duration);
      if (!(end > start)) continue;
      const mapped = mapScheduleItem(item, start, end, formatTitle);
      const programId = typeof item.program_id === "string" ? item.program_id : null;
      if (programId !== null && programsById.has(programId)) {
        let episodes = episodesByProgram.get(programId);
        if (!episodes) episodesByProgram.set(programId, (episodes = []));
        episodes.push(mapped);
      } else {
        entries.push(mapped);
      }
    }
    blockStart += length;
  }

  for (const [occurrenceId, episodes] of episodesByProgram) {
    const p = programsById.get(occurrenceId);
    episodes.sort((a, b) => a.start - b.start);
    const rawTitle = p.title || episodes[0].title || occurrenceId;
    entries.push({
      type: "program",
      id: occurrenceId,
      blockId: p.block_id,
      title: formatTitle ? formatTitle(rawTitle) : rawTitle,
      description: p.description || null,
      seriesId: p.series_id || null,
      seriesTitle: p.series_title || null,
      boundaryMode: p.boundary_mode || "hard",
      playable: true,
      episodes,
      start: p.start,
      end: p.end,
    });
  }

  if (!entries.length || !(blockStart > 0)) throw new Error("Schedule has nothing to air.");
  entries.sort((a, b) => a.start - b.start);
  return { entries, cycle: blockStart, anchor };
}

/** An episode's absolute (wall-clock) start/end, given the program-level airing it belongs to. */
export function episodeAiringTimes(programAiring, episode) {
  const offset = programAiring.startsAt - programAiring.start;
  return { startsAt: episode.start + offset, endsAt: episode.end + offset };
}

/** Maps one raw schedule/epg item into the common entry shape. */
function mapScheduleItem(item, start, end, formatTitle = null) {
  const { provider, videoId } = resolveProvider(item);
  const isContinuity = item.type === "continuity";
  const playable = item.type !== "gap" && !isContinuity && (provider !== null || item.playable === true);
  const rawTitle = item.title || (playable ? item.id : null);
  return {
    type: item.type,
    id: item.id ?? null,
    title: formatTitle && rawTitle ? formatTitle(rawTitle) : rawTitle,
    description: item.description || null,
    thumbnailUrl: item.thumbnail_url || null,
    template: item.template || null,
    nextProgramId: item.next_program_id ?? null,
    playable,
    provider,
    videoId,
    mediaUrl: item.media_url || null,
    sourceUrl: item.source_url || (item.source && item.source.url) || null,
    service: item.source?.service || null,
    start, end,
  };
}

const GAP_ENTRY = {
  type: "gap", id: null, title: null, description: null, thumbnailUrl: null, template: null, nextProgramId: null,
  playable: false, provider: null, videoId: null, mediaUrl: null, sourceUrl: null,
};

/** What is on at time t: the entry plus its absolute startsAt/endsAt. */
export function locate(tl, t = now()) {
  const { entries } = tl;
  const pos = mod(t - tl.anchor, tl.cycle);
  const cycleStart = t - pos;
  let lo = 0, hi = entries.length - 1;
  while (lo < hi) {
    const mid = (lo + hi + 1) >> 1;
    if (entries[mid].start <= pos) lo = mid; else hi = mid - 1;
  }
  let e = entries[lo];
  if (pos < e.start) {
    e = { ...GAP_ENTRY, start: 0, end: e.start };
  } else if (pos >= e.end) {
    const next = entries[lo + 1];
    e = { ...GAP_ENTRY, start: e.end, end: next ? next.start : tl.cycle };
  }
  return { ...e, startsAt: cycleStart + e.start, endsAt: cycleStart + e.end };
}

/** Every entry airing between `from` and `until`, wrapping around the cycle. */
export function airings(tl, from, until) {
  const { entries } = tl;
  const pos = mod(from - tl.anchor, tl.cycle);
  let cycleStart = from - pos;
  let i = firstEndingAfter(entries, pos);
  if (i >= entries.length) { i = 0; cycleStart += tl.cycle; }
  const out = [];
  while (out.length < 10000) {
    const e = entries[i];
    const startsAt = cycleStart + e.start;
    if (startsAt >= until) break;
    out.push({ ...e, startsAt, endsAt: cycleStart + e.end });
    if (++i === entries.length) { i = 0; cycleStart += tl.cycle; }
  }
  return out;
}

/** The next real program (not a gap) starting after t (O(log N) start, zero list allocation). */
export function nextProgram(tl, t = now()) {
  const { entries } = tl;
  if (!entries.length) return null;
  const pos = mod(t - tl.anchor, tl.cycle);
  let cycleStart = t - pos;
  let i = firstEndingAfter(entries, pos);
  if (i >= entries.length) { i = 0; cycleStart += tl.cycle; }
  for (let step = 0; step <= entries.length; step++) {
    const e = entries[i];
    const startsAt = cycleStart + e.start;
    if (startsAt > t && e.playable) {
      return { ...e, startsAt, endsAt: cycleStart + e.end };
    }
    if (++i === entries.length) { i = 0; cycleStart += tl.cycle; }
  }
  return null;
}

/** A non-repeating timeline from imported guide data ({programmes:[{start,stop,title,description}]}). */
export function buildGuideTimeline(guide) {
  const list = (guide?.programmes || []).filter((p) => p.stop > p.start);
  if (!list.length) return null;
  const anchor = list[0].start;
  const entries = list.map((p) => ({
    type: "video", id: null, title: p.title, description: p.description || null, playable: true,
    start: p.start - anchor, end: p.stop - anchor,
  }));
  return { entries, cycle: entries[entries.length - 1].end + 10 * 365 * 86400, anchor };
}

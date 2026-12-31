// channels/viewer/guide-page.js -- extracted module script for channels/index.html.

import {
  listChannels, loadChannel, loadCatalog, findCatalogItem, locate, airings, nextProgram, now, syncClock,
  clock, minutesLeft, plainText, episodeAiringTimes,
} from "../broadcast.js";
import "../player-view.js";
import "./nav.js";

const SLOT = 1800;
// How much of the schedule the grid shows at once -- scroll sideways to
// browse further into it. 24h covers two full cycles of a 12-hour
// repeating lineup, so a scroll all the way across shows the lineup
// looping back to where it started.
const HORIZON = 24 * 3600;
const PX_PER_SLOT = 220; // width of one 30-minute tick (widened so short/packed programs stay legible)
const PX_PER_SEC = PX_PER_SLOT / SLOT;
const FOCUS_KEY = "crvideo:guide-focus";
const $ = (id) => document.getElementById(id);
const el = (tag, cls, text) => {
  const n = document.createElement(tag);
  if (cls) n.className = cls;
  if (text != null) n.textContent = text;
  return n;
};

let channels = [];
let focused = null;
let windowStart = 0;
const span = HORIZON;
let nextBoundary = Infinity;

// The one and only player instance for this page -- also the guide's own
// small "what's on" preview. Compact by default (minimal chrome, sized by
// its .tile parent); expandChannel()/collapsePlayer() below just move this
// SAME element between `tile` and `watchOverlay` and flip `compact`,
// wrapped in a View Transition -- never create a second instance, never
// reload the stream. See channels/player-view.js's header for why this is
// what lets the click that expands it also be the click that unmutes it.
const player = document.createElement("cr-channel-player");
player.compact = true;
player.standalone = false; // this page owns the URL/title, not the player
$("screen").appendChild(player);
player.addEventListener("cr-channel-change", (e) => {
  const match = channels.find((c) => c.id === e.detail.channel.id);
  if (match) setFocus(match, { tune: false }); // already tuned -- just sync the guide's own UI
});
// The panel re-renders on every airing change (a program transition, or
// tune() loading a freshly focused channel).
player.addEventListener("cr-airing", () => renderPreview());

/** Start of the current local half hour. */
function halfHourStart(t) {
  const tz = new Date(t * 1000).getTimezoneOffset() * 60;
  return Math.floor((t - tz) / SLOT) * SLOT + tz;
}

const pxLeft = (t) => (t - windowStart) * PX_PER_SEC;

function renderGrid() {
  const t = now();
  const gridEl = $("grid");

  // Re-anchoring the horizon (only happens roughly once per HORIZON, when
  // "now" finally scrolls past the end of what's currently loaded) would
  // otherwise silently reset anyone's horizontal scroll back to the start.
  // Preserve the absolute instant they were looking at instead.
  const anchorAbs = windowStart ? windowStart + gridEl.scrollLeft / PX_PER_SEC : null;
  windowStart = halfHourStart(t);
  const until = windowStart + span;

  const ticks = $("ticks");
  ticks.replaceChildren();
  for (let s = windowStart; s < until; s += SLOT) {
    const tick = el("span", null, clock(s));
    tick.style.left = `${pxLeft(s)}px`;
    ticks.append(tick);
  }

  const hadFocus = document.activeElement?.closest?.(".row")?.dataset.id;
  const rows = $("rows");
  rows.replaceChildren();
  nextBoundary = windowStart + SLOT;

  for (const ch of channels) {
    const row = el("div", "row");
    row.dataset.id = ch.id;
    row.classList.toggle("focused", ch.id === focused?.id);

    const main = el("div", "row-main");

    const chan = el("button", "chan");
    chan.setAttribute("aria-label", `Channel ${ch.number ?? ""} ${ch.name}`.replace(/\s+/g, " "));
    if (ch.number != null) chan.append(el("span", "num", String(ch.number)));
    if (ch.logo) { const img = el("img"); img.referrerPolicy = "no-referrer"; img.src = ch.logo; img.alt = ""; chan.append(img); }
    chan.append(el("span", "name", ch.name));
    chan.addEventListener("click", () => expandChannel(ch.id));
    main.append(chan);

    const detail = el("div", "row-detail");
    const lane = el("div", "lane");
    // The guide renders the PROGRAM-level projection (one cell per scheduled
    // program occurrence, however many videos were packed into it), not the raw
    // per-video playback timeline; see buildEpgTimeline(). ch.timeline still
    // drives the player above.
    for (const a of airings(ch.epgTimeline, windowStart, until)) {
      const left = Math.max(a.startsAt, windowStart);
      const right = Math.min(a.endsAt, until);
      const isNow = a.startsAt <= t && t < a.endsAt;
      if (isNow) nextBoundary = Math.min(nextBoundary, a.endsAt);
      if (!a.playable) {
        const gap = el("div", "gap");
        gap.style.left = `${pxLeft(left)}px`;
        gap.style.width = `${(right - left) * PX_PER_SEC}px`;
        lane.append(gap);
        continue;
      }
      const cell = el("button", "prog");
      cell.style.left = `${pxLeft(left) + 2}px`;
      cell.style.width = `${(right - left) * PX_PER_SEC - 4}px`;
      cell.classList.toggle("now", isNow);
      cell.classList.toggle("cut", a.startsAt < windowStart);
      const range = `${clock(a.startsAt)} – ${clock(a.endsAt)}`;
      // Secondary text: the originating series/publisher, when known; never replaces the program title.
      const secondary = a.seriesTitle || null;
      cell.title = secondary ? `${a.title}\n${secondary}\n${range}` : `${a.title}\n${range}`;
      cell.tabIndex = -1;
      cell.append(el("span", "t", a.title), el("span", "s", secondary ? `${range} · ${secondary}` : range));
      // The "now" cell (or the channel button/number) opens the channel.
      // Any other -- future -- timeslot just expands this row with a
      // detailed accounting of that program; it never changes the channel.
      cell.addEventListener("click", () => {
        if (isNow) expandChannel(ch.id);
        else toggleDetail(row, detail, ch, a);
      });
      lane.append(cell);
    }
    lane.append(el("div", "nowline"));
    main.append(lane);
    row.append(main, detail);

    row.addEventListener("focusin", () => setFocus(ch));
    rows.append(row);
  }

  if (hadFocus) rows.querySelector(`.row[data-id="${CSS.escape(hadFocus)}"] .chan`)?.focus();
  gridEl.scrollLeft = anchorAbs != null ? Math.max(0, (anchorAbs - windowStart) * PX_PER_SEC) : 0;
  placeNowLines();
}

function placeNowLines() {
  const left = `${pxLeft(now())}px`;
  for (const line of document.querySelectorAll(".nowline")) line.style.left = left;
}

/** Expands/collapses a row's detail card for an airing. Clicking the expanded
 *  timeslot again collapses it; a different timeslot in the same row swaps the
 *  content. Never calls expandChannel(): selecting a future program must not
 *  change playback. `a` is either a program-level airing (has `.episodes`,
 *  from buildEpgTimeline()) or a per-item airing with no programming-block
 *  identity (e.g. Film Day at School); renderProgramDetail()/
 *  renderEpisodeDetail() handle each. */
async function toggleDetail(row, detailEl, ch, a) {
  const key = String(a.startsAt);
  if (row.dataset.expanded === key) {
    row.classList.remove("expanded");
    delete row.dataset.expanded;
    return;
  }
  row.dataset.expanded = key;
  row.classList.add("expanded");

  const close = el("button", "close", "✕");
  close.setAttribute("aria-label", "Close details");
  close.addEventListener("click", () => {
    row.classList.remove("expanded");
    delete row.dataset.expanded;
  });

  detailEl.replaceChildren(close, el("p", null, "Loading…"));

  const catalog = await loadCatalog(ch).catch(() => new Map());
  if (row.dataset.expanded !== key) return; // moved on before this resolved

  detailEl.replaceChildren(close);
  if (Array.isArray(a.episodes)) renderProgramDetail(detailEl, ch, a, catalog);
  else renderEpisodeDetail(detailEl, a, findCatalogItem(catalog, a.id));
}

/** A single video/episode's own detail card (airings with no program grouping). */
function renderEpisodeDetail(detailEl, a, item) {
  if (item?.thumbnail_url) {
    const img = el("img", "thumb");
    img.referrerPolicy = "no-referrer";
    img.src = item.thumbnail_url;
    img.alt = "";
    detailEl.append(img);
  }
  detailEl.append(el("h3", null, a.title));
  const metaParts = [`${clock(a.startsAt)} – ${clock(a.endsAt)}`];
  if (item?.year) metaParts.push(String(item.year));
  if (item?.creator) metaParts.push(item.creator);
  detailEl.append(el("div", "meta", metaParts.join(" · ")));
  detailEl.append(el("p", null, item ? plainText(item.description) || "No description available." : "No details available for this episode."));
}

/** The program-level detail card: program title/description, channel, timing,
 *  total duration, series/publisher, which episode is airing now (if this
 *  program is on), and the ordered list of every video/filler within it. Labels
 *  come from the published schedule or the channel's catalog (thumbnails/
 *  creator). */
function renderProgramDetail(detailEl, ch, a, catalog) {
  const firstCatalogItem = a.episodes[0] ? findCatalogItem(catalog, a.episodes[0].id) : null;
  if (firstCatalogItem?.thumbnail_url) {
    const img = el("img", "thumb");
    img.referrerPolicy = "no-referrer";
    img.src = firstCatalogItem.thumbnail_url;
    img.alt = "";
    detailEl.append(img);
  }
  detailEl.append(el("h3", null, a.title));

  const totalMinutes = Math.max(1, Math.round((a.endsAt - a.startsAt) / 60));
  const metaParts = [
    `${clock(a.startsAt)} – ${clock(a.endsAt)}`,
    ch.number != null ? `Ch ${ch.number} ${ch.name}` : ch.name,
    `${totalMinutes} min`,
  ];
  if (a.seriesTitle) metaParts.push(a.seriesTitle);
  detailEl.append(el("div", "meta", metaParts.join(" · ")));
  if (a.description) detailEl.append(el("p", null, a.description));

  // Roomier viewer pages for this channel / show (channels/viewer/).
  const links = el("div", "links");
  const chLink = el("a", null, "Full channel lineup ›");
  chLink.href = `channel.html?ch=${encodeURIComponent(ch.id)}`;
  links.append(chLink);
  if (a.seriesId) {
    const showLink = el("a", null, "About this show ›");
    showLink.href = `show.html?show=${encodeURIComponent(a.seriesId)}&ch=${encodeURIComponent(ch.id)}`;
    links.append(showLink);
  }
  detailEl.append(links);

  const t = now();
  const airingNowEpisode = (a.startsAt <= t && t < a.endsAt)
    ? a.episodes.find((ep) => {
      const times = episodeAiringTimes(a, ep);
      return times.startsAt <= t && t < times.endsAt;
    })
    : null;
  if (airingNowEpisode) {
    detailEl.append(el("p", "airing-now", `Currently airing: ${airingNowEpisode.title || "Untitled"}`));
  }

  const list = el("ul", "episodes");
  for (const ep of a.episodes) {
    const { startsAt } = episodeAiringTimes(a, ep);
    const li = el("li");
    if (ep === airingNowEpisode) li.classList.add("current");
    const catalogItem = ep.id ? findCatalogItem(catalog, ep.id) : null;
    li.append(el("span", "ep-time", clock(startsAt)));
    li.append(el("span", "ep-title", ep.title || (ep.playable ? ep.id : "Station break")));
    const providerBits = [catalogItem?.creator, minutesLeft(Math.max(1, ep.end - ep.start))].filter(Boolean);
    if (providerBits.length) li.append(el("span", "ep-sub", providerBits.join(" · ")));
    list.append(li);
  }
  detailEl.append(list);
}

/** Moves the guide's "what's on" focus to `ch` -- tunes the shared player
 *  (unless it's already there, e.g. we're just syncing UI after the
 *  player's OWN remote control changed channel -- see the
 *  cr-channel-change listener above) and updates the info panel. Only
 *  ever called from a click (the channel label/number or the "now"
 *  cell -- see expandChannel()) or keyboard focus, NEVER from a hover --
 *  the top preview must not jump to whatever row the pointer happens to
 *  be resting on. */
function setFocus(ch, { tune = true } = {}) {
  if (focused?.id === ch.id) return;
  focused = ch;
  try { localStorage.setItem(FOCUS_KEY, ch.id); } catch { /* optional */ }
  for (const row of document.querySelectorAll(".row")) row.classList.toggle("focused", row.dataset.id === ch.id);
  $("pNum").textContent = ch.number ?? "";
  $("pName").textContent = ch.name;
  $("pLogo").hidden = !ch.logo;
  if (ch.logo) { $("pLogo").referrerPolicy = "no-referrer"; $("pLogo").src = ch.logo; }
  $("pChannel").href = `channel.html?ch=${encodeURIComponent(ch.id)}`;
  $("pWatch").textContent = ch.number != null ? `Watch channel ${ch.number}` : `Watch ${ch.name}`;
  if (tune) player.tune(ch.id);
}

async function renderPreview() {
  const ch = focused;
  if (!ch) return;
  const a = player.player.airing || locate(ch.timeline);
  const t = now();
  $("pTitle").textContent = a.playable ? a.title : "Station break";
  $("pRange").textContent = `${clock(a.startsAt)} – ${clock(a.endsAt)}`;
  const next = nextProgram(ch.timeline, t);
  $("pNext").replaceChildren();
  if (next) $("pNext").append("Next: ", el("b", null, next.title), ` at ${clock(next.startsAt)}`);
  updateProgress();

  $("pMeta").textContent = "";
  $("pDesc").textContent = a.playable ? "" : ch.description;
  if (!a.playable) return;
  const item = findCatalogItem(await loadCatalog(ch), a.id);
  if (focused !== ch || player.player.airing?.startsAt !== a.startsAt || !item) return;
  $("pMeta").textContent = [item.year, item.creator].filter(Boolean).join(" · ");
  $("pDesc").textContent = plainText(item.description);
}

function updateProgress() {
  const a = player.player.airing;
  if (!a) return;
  const t = now();
  const done = Math.min(1, Math.max(0, (t - a.startsAt) / (a.endsAt - a.startsAt)));
  $("pBar").style.width = `${done * 100}%`;
  $("pLeft").textContent = `${minutesLeft(a.endsAt - t)} left`;
}

// ---------- expand/collapse (View Transitions) ----------
// The player is never destroyed or recreated here -- only moved between
// `tile` and `watchOverlay` and flipped between compact/full. See
// channels/player-view.js's header for why that's what keeps playback
// gapless across the transition -- which depends on reparent() below
// actually using moveBefore(), not appendChild(). A plain appendChild()
// move IS safe for the <video> element itself (a media element that's
// removed and reinserted within the same microtask/task is explicitly
// exempted from the spec's "pause when removed" steps), but an <iframe>
// -- the YouTube provider's -- has no such exemption: moving it to a new
// parent ANYWHERE in the document, even synchronously, discards its
// browsing context and forces a fresh navigation, which breaks the
// already-established YT.IFrame API handshake and surfaces as this
// component's own "error" state the next time it's driven. moveBefore()
// is the DOM's purpose-built, state-preserving move (it also skips this
// custom element's connectedCallback/disconnectedCallback entirely,
// which is fine -- nothing here depends on either firing for a reparent)
// -- fall back to appendChild() only where moveBefore() isn't supported,
// same graceful-degradation posture as the view transition itself.
function reparent(parent, node) {
  if (typeof parent.moveBefore === "function") {
    try { parent.moveBefore(node, null); return; } catch { /* unsupported for this move -- fall back */ }
  }
  parent.appendChild(node);
}

const tile = $("screen");
const overlay = $("watchOverlay");
let expanded = false;

const reduceMotion = () => matchMedia("(prefers-reduced-motion: reduce)").matches;

function animatedMove(move) {
  if (document.startViewTransition && !reduceMotion()) document.startViewTransition(move);
  else move();
}

async function expandChannel(id) {
  // engage() is called synchronously, in this click handler's own call
  // stack, BEFORE any await -- that's what lets this same click both
  // unmute and (for a NEW channel) wait on tune() without losing the
  // browser's user-activation grant for either one. Real OS fullscreen is
  // skipped here -- the view transition below already fills the viewport
  // with CSS, which is the "full screen player" effect; a dblclick or 'f'
  // once expanded still goes properly fullscreen same as watch.html.
  player.engage({ fullscreen: false });
  if (player.channel?.id !== id) await player.tune(id);
  if (expanded) return; // already showing the (now possibly re-tuned) player full-size

  animatedMove(() => {
    reparent(overlay, player);
    player.compact = false;
    overlay.hidden = false;
    document.body.classList.add("player-expanded");
  });
  expanded = true;
}

function collapsePlayer() {
  if (!expanded) return;
  animatedMove(() => {
    reparent(tile, player);
    player.compact = true;
    overlay.hidden = true;
    document.body.classList.remove("player-expanded");
  });
  expanded = false;
}

// The player's own built-in "‹ Channel guide" link (part of its normal
// full-mode chrome) would otherwise just navigate to "./" -- intercepted
// here so it shrinks back into the tile instead, exactly like any other
// cancelable DOM event a reusable component exposes for this.
player.addEventListener("cr-back", (e) => {
  if (!expanded) return; // standalone watch.html has no listener at all -- navigates normally
  e.preventDefault();
  collapsePlayer();
});
addEventListener("keydown", (e) => { if (expanded && e.key === "Escape") collapsePlayer(); });

function everySecond() {
  const t = now();
  if (t >= nextBoundary || t >= windowStart + span) renderGrid();
  else placeNowLines();
  updateProgress();
}

// Arrow keys move between channels, Enter tunes in.
$("rows").addEventListener("keydown", (e) => {
  if (e.key !== "ArrowDown" && e.key !== "ArrowUp") return;
  const chans = [...document.querySelectorAll(".chan")];
  const i = chans.indexOf(document.activeElement);
  const next = chans[Math.min(chans.length - 1, Math.max(0, i + (e.key === "ArrowDown" ? 1 : -1)))];
  if (next) { e.preventDefault(); next.focus(); }
});
$("screen").addEventListener("click", () => focused && expandChannel(focused.id));
$("screen").addEventListener("keydown", (e) => {
  if ((e.key === "Enter" || e.key === " ") && focused) { e.preventDefault(); expandChannel(focused.id); }
});
$("pWatch").addEventListener("click", () => focused && expandChannel(focused.id));

async function init() {
  document.documentElement.style.setProperty("--lane-w", `${HORIZON * PX_PER_SEC}px`);
  await syncClock();
  let list;
  try {
    list = await listChannels();
  } catch (err) {
    $("rows").append(el("div", "empty", `Couldn't load the channel list (${err.message}).`));
    return;
  }
  const loaded = await Promise.allSettled(list.map((meta) => loadChannel(meta.id, meta, { epgOnly: true })));
  loaded.forEach((r, i) => { if (r.status === "rejected") console.warn(`Channel ${list[i].id}:`, r.reason); });
  channels = loaded.filter((r) => r.status === "fulfilled").map((r) => r.value);
  if (!channels.length) {
    $("rows").append(el("div", "empty", "No channels are on the air yet."));
    return;
  }

  let saved = null;
  try { saved = localStorage.getItem(FOCUS_KEY); } catch { /* optional */ }
  $("preview").hidden = false;
  setFocus(channels.find((c) => c.id === saved) || channels[0]);
  renderGrid();
  setInterval(everySecond, 1000);
}

init();

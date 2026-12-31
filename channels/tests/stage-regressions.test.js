// channels/tests/stage-regressions.test.js
//
// Regression tests covering Stages 5 & 6 changes: timeline binary search and
// epg.json playability, channel-store epgOnly fallback and transient error cache
// eviction, BroadcastPlayer lifecycle/callback guards, Studio ?org= view
// round-tripping, and broadcast-schedule null-safe compare + DST day spans.

import { test } from "node:test";
import assert from "node:assert/strict";

import { buildTimeline, buildEpgTimeline, airings, nextProgram } from "../timeline.js";
import { loadChannel, loadCatalog, loadTheme } from "../channel-store.js";
import { BroadcastPlayer } from "../broadcast-player.js";
import { viewFromSearch, urlForView } from "../../scheduler/js/view.js";
import {
  buildModel,
  compareModels,
  zonedEpoch,
  addDays,
} from "../../scheduler/js/components/broadcast-schedule/broadcast-schedule-model.js";

// ---------- timeline.js ----------

test("timeline: airings() and nextProgram() binary search handle cycle wrap and boundaries", () => {
  const schedule = {
    blocks: [{
      duration: 300,
      items: [
        { type: "video", id: "e1", start: 0, duration: 100, title: "E1", media_url: "https://example.test/1.mp4" },
        { type: "continuity", id: "c1", start: 100, duration: 20, template: "generic" },
        { type: "video", id: "e2", start: 120, duration: 80, title: "E2", media_url: "https://example.test/2.mp4" },
        { type: "gap", start: 200, duration: 40 },
        { type: "video", id: "e3", start: 240, duration: 60, title: "E3", media_url: "https://example.test/3.mp4" },
      ],
    }],
  };
  const tl = buildTimeline(schedule, 1000);

  // Mid-item start includes the currently airing item and wraps into the next cycle.
  const win = airings(tl, 1150, 1420);
  assert.deepEqual(win.map((a) => `${a.id ?? a.type}@${a.startsAt}`), [
    "e2@1120",
    "gap@1200",
    "e3@1240",
    "e1@1300",
    "c1@1400",
  ]);

  // nextProgram skips continuity/gap entries and returns the next playable entry strictly after t.
  assert.equal(nextProgram(tl, 1000)?.id, "e2");
  assert.equal(nextProgram(tl, 1100)?.id, "e2");
  assert.equal(nextProgram(tl, 1120)?.id, "e3");
  assert.equal(nextProgram(tl, 1200)?.id, "e3");
  assert.equal(nextProgram(tl, 1240)?.id, "e1");
  assert.equal(nextProgram(tl, 1240)?.startsAt, 1300);
});

test("timeline: mapScheduleItem honors item.playable === true for compact epg.json items", () => {
  const epg = {
    blocks: [{
      duration: 120,
      items: [
        { type: "video", id: "e1", start: 0, duration: 60, title: "Compact Ep", playable: true },
        { type: "continuity", id: "c1", start: 60, duration: 20, playable: true },
        { type: "gap", start: 80, duration: 40, playable: true },
      ],
    }],
  };
  const tl = buildTimeline(epg, 0);
  assert.equal(tl.entries[0].playable, true);
  assert.equal(tl.entries[1].playable, false, "continuity is never playable");
  assert.equal(tl.entries[2].playable, false, "gap is never playable");

  const epgTl = buildEpgTimeline({
    ...epg,
    programs: [{ occurrence_id: "p1", block_id: "b1", title: "Show", start: 0, end: 60 }],
    blocks: [{
      duration: 120,
      items: [{ type: "video", id: "e1", start: 0, duration: 60, title: "Compact Ep", playable: true, program_id: "p1" }],
    }],
  }, 0);
  assert.equal(epgTl.entries[0].episodes[0].playable, true);
});

// ---------- channel-store.js ----------

test("channel-store: epgOnly prefers epg.json when meta.hasEpg && !shared and falls back on 404", async () => {
  const origFetch = globalThis.fetch;
  const epgDoc = {
    anchor: "2026-12-01T00:00:00Z",
    blocks: [{ duration: 60, items: [{ type: "video", id: "epg-1", start: 0, duration: 60, title: "EPG Item", playable: true }] }],
  };
  const schedDoc = {
    blocks: [{ duration: 60, items: [{ type: "video", id: "sched-1", start: 0, duration: 60, title: "Sched Item", media_url: "https://example.test/s.mp4" }] }],
  };

  try {
    // Case 1: epg.json exists -> preferred, no blocklist fetch needed.
    const hits1 = [];
    globalThis.fetch = async (url) => {
      const p = new URL(url).pathname;
      hits1.push(p);
      if (p.endsWith("/epg.json")) return { ok: true, status: 200, json: async () => epgDoc };
      if (p.endsWith("/schedule.json")) return { ok: true, status: 200, json: async () => schedDoc };
      return { ok: true, status: 200, json: async () => ({ keys: [] }) };
    };
    const ch1 = await loadChannel("epg-ok", { name: "Epg Ok", hasEpg: true }, { epgOnly: true });
    assert.equal(ch1.timeline.entries[0].id, "epg-1");
    assert.equal(ch1.timeline.entries[0].playable, true);
    assert.equal(ch1.timeline.anchor, Date.parse("2026-12-01T00:00:00Z") / 1000);
    assert.ok(hits1.some((p) => p.endsWith("/epg-ok/epg.json")));
    assert.ok(!hits1.some((p) => p.endsWith("/epg-ok/schedule.json")));

    // Case 2: epg.json 404 -> falls back cleanly to schedule.json.
    const hits2 = [];
    globalThis.fetch = async (url) => {
      const p = new URL(url).pathname;
      hits2.push(p);
      if (p.endsWith("/epg.json")) return { ok: false, status: 404, statusText: "Not Found" };
      if (p.endsWith("/schedule.json")) return { ok: true, status: 200, json: async () => schedDoc };
      if (p.endsWith("/api/blocklist.php")) return { ok: true, status: 200, json: async () => ({ keys: [] }) };
      return { ok: false, status: 404, statusText: "Not Found" };
    };
    const ch2 = await loadChannel("epg-miss", { name: "Epg Miss", hasEpg: true }, { epgOnly: true });
    assert.equal(ch2.timeline.entries[0].id, "sched-1");
    assert.ok(hits2.some((p) => p.endsWith("/epg-miss/epg.json")));
    assert.ok(hits2.some((p) => p.endsWith("/epg-miss/schedule.json")));
  } finally {
    globalThis.fetch = origFetch;
  }
});

test("channel-store: loadCatalog() and loadTheme() evict transient non-404 errors and retry", async () => {
  const origFetch = globalThis.fetch;
  let catalogCalls = 0;
  let themeCalls = 0;
  const catalogUrl = "https://example.test/transient/catalog.json";
  const themeUrl = "https://example.test/transient/theme.json";

  globalThis.fetch = async (url) => {
    if (String(url) === catalogUrl) {
      catalogCalls++;
      if (catalogCalls === 1) return { ok: false, status: 503, statusText: "Service Unavailable" };
      return { ok: true, status: 200, json: async () => ({ items: [{ id: "ok-1", title: "Recovered" }] }) };
    }
    if (String(url) === themeUrl) {
      themeCalls++;
      if (themeCalls === 1) return { ok: false, status: 500, statusText: "Internal Server Error" };
      return { ok: true, status: 200, json: async () => ({ bumpers: [{ id: "b1" }] }) };
    }
    return { ok: false, status: 404, statusText: "Not Found" };
  };

  try {
    const ch = { catalogUrl, themeUrl };
    const firstCatalog = await loadCatalog(ch);
    assert.equal(firstCatalog.size, 0);
    const secondCatalog = await loadCatalog(ch);
    assert.equal(secondCatalog.get("ok-1")?.title, "Recovered");
    assert.equal(catalogCalls, 2);

    const firstTheme = await loadTheme(ch);
    assert.equal(firstTheme, null);
    const secondTheme = await loadTheme(ch);
    assert.equal(secondTheme?.bumpers?.[0]?.id, "b1");
    assert.equal(themeCalls, 2);
  } finally {
    globalThis.fetch = origFetch;
  }
});

// ---------- broadcast-player.js ----------

function makeFakeVideo() {
  const listeners = new Map();
  return {
    hidden: false,
    muted: true,
    currentTime: 0,
    duration: 120,
    src: "",
    paused: true,
    addEventListener(type, fn) {
      let set = listeners.get(type);
      if (!set) listeners.set(type, (set = new Set()));
      set.add(fn);
    },
    removeEventListener(type, fn) {
      listeners.get(type)?.delete(fn);
    },
    emit(type, ev = {}) {
      for (const fn of [...(listeners.get(type) || [])]) fn(ev);
    },
    play() { this.paused = false; return Promise.resolve(); },
    pause() { this.paused = true; },
    load() {},
    removeAttribute() { this.src = ""; },
  };
}

test("broadcast-player: setTimeline resets active state, stop halts playback, and inactive adapter callbacks are ignored", () => {
  const video = makeFakeVideo();
  const states = [];
  const player = new BroadcastPlayer(video, { onState: (s) => states.push(s) });

  let bumpHides = 0;
  let contHides = 0;
  let fillerHides = 0;
  let html5Pauses = 0;
  const origPause = player.adapters.html5.pause.bind(player.adapters.html5);
  player.adapters.html5.pause = () => { html5Pauses++; origPause(); };
  player.bumpRenderer = { show() {}, hide() { bumpHides++; }, setMuted() {}, destroy() {} };
  player.continuityRenderer = { show() {}, hide() { contHides++; }, setMuted() {}, destroy() {} };
  player.fillerRenderer = { visible: false, quiet: false, channelId: "", show() {}, hide() { fillerHides++; }, setMuted() {}, destroy() {} };

  const tl = buildTimeline({
    blocks: [{
      duration: 3600,
      items: [{ type: "video", id: "v1", start: 0, duration: 3600, title: "V1", media_url: "https://example.test/v1.mp4" }],
    }],
  }, 0);

  // Pretend a previous channel left an active bump, retries, and active html5 adapter.
  player.activeBump = { bumpId: "old", startsAt: 0, endsAt: 10 };
  player.activeAdapter = player.adapters.html5;
  player.failures = 3;
  player.retriesExhausted = true;
  player.retryAt = Date.now() + 5000;

  player.setTimeline(tl, { id: "ch-1", name: "Ch 1" });
  assert.equal(player.activeBump, null);
  assert.equal(player.failures, 0);
  assert.equal(player.retriesExhausted, false);
  assert.equal(player.retryAt, 0);
  assert.ok(bumpHides >= 1);
  assert.ok(contHides >= 1);
  assert.ok(html5Pauses >= 1);

  // While a bump is active, errors from the underlying html5 adapter must be ignored.
  player.activeBump = { bumpId: "live-bump", startsAt: 0, endsAt: 10 };
  video.emit("error");
  assert.equal(player.failures, 0);

  // Once cleared and stopped, activeAdapter is paused and timer is cleared.
  player.activeBump = null;
  player.start();
  assert.ok(player.timer !== 0);
  const pausesBeforeStop = html5Pauses;
  player.stop();
  assert.equal(player.timer, 0);
  assert.ok(html5Pauses > pausesBeforeStop);
  assert.ok(bumpHides >= 2);
  assert.ok(contHides >= 2);
  assert.ok(fillerHides >= 1);

  // Callbacks from an inactive adapter (different from activeAdapter) must be ignored.
  player.activeAdapter = null;
  video.emit("error");
  video.emit("playing");
  assert.equal(player.failures, 0);

  player.destroy();
});

// ---------- scheduler/js/view.js ----------

test("view: Studio ?org=<32hex> defaults to programming and round-trips ?view=schedule&org=<id>", () => {
  const org = "0123456789abcdef0123456789abcdef";
  const base = `http://x/scheduler/index.html?org=${org}`;

  assert.equal(viewFromSearch(`?org=${org}`), "programming");
  assert.equal(viewFromSearch(`?view=schedule&org=${org}`), "schedule");

  assert.equal(urlForView("programming", base), `/scheduler/index.html?org=${org}`);
  const schedUrl = urlForView("schedule", base);
  assert.equal(schedUrl, `/scheduler/index.html?view=schedule&org=${org}`);
  assert.equal(viewFromSearch(new URL(schedUrl, "http://x").search), "schedule");

  const bumpsUrl = urlForView("bumps", schedUrl);
  assert.equal(bumpsUrl, `/scheduler/index.html?view=bumps&org=${org}`);
  assert.equal(viewFromSearch(new URL(bumpsUrl, "http://x").search), "bumps");
});

// ---------- broadcast-schedule-model.js ----------

function makeSimpleModel(anchorMs, seriesId, startSec, endSec) {
  return buildModel({
    _publish: {
      window: {
        start: new Date(anchorMs).toISOString(),
        end: new Date(anchorMs + 7200 * 1000).toISOString(),
      },
    },
    programs: [{
      occurrence_id: `${seriesId}@${startSec}`,
      block_id: "b1",
      title: seriesId,
      series_id: seriesId,
      series_title: seriesId,
      start: startSec,
      end: endSec,
    }],
    blocks: [{
      block: 1,
      relative_start: 0,
      items: [{
        type: "video",
        id: `ep-${seriesId}`,
        program_id: `${seriesId}@${startSec}`,
        start: startSec,
        duration: endSec - startSec,
        title: `Ep ${seriesId}`,
      }],
    }],
  }, anchorMs);
}

test("broadcast-schedule-model: compareModels is null-safe for added, removed, and both-null", () => {
  const anchor = Date.parse("2026-12-01T00:00:00Z");
  const m = makeSimpleModel(anchor, "show-a", 0, 1800);

  const empty = compareModels(null, null);
  assert.deepEqual(empty, { rows: [], unchanged: 0, lo: 0, hi: 0 });

  const added = compareModels(null, m);
  assert.equal(added.rows.length, 1);
  assert.equal(added.rows[0].kind, "added");
  assert.equal(added.rows[0].a, null);
  assert.equal(added.rows[0].b.p.seriesId, "show-a");
  assert.equal(added.unchanged, 0);

  const removed = compareModels(m, null);
  assert.equal(removed.rows.length, 1);
  assert.equal(removed.rows[0].kind, "removed");
  assert.equal(removed.rows[0].a.p.seriesId, "show-a");
  assert.equal(removed.rows[0].b, null);
  assert.equal(removed.unchanged, 0);
});

test("broadcast-schedule-model: DST day spans compute 23h spring-forward and 25h fall-back in America/New_York", () => {
  const springDay = zonedEpoch(2026, 3, 8, 0, 0, "America/New_York");
  const springHours = (addDays(springDay, 1, "America/New_York") - springDay) / 3600000;
  assert.equal(springHours, 23);

  const fallDay = zonedEpoch(2026, 11, 1, 0, 0, "America/New_York");
  const fallHours = (addDays(fallDay, 1, "America/New_York") - fallDay) / 3600000;
  assert.equal(fallHours, 25);

  const normalDay = zonedEpoch(2026, 6, 15, 0, 0, "America/New_York");
  const normalHours = (addDays(normalDay, 1, "America/New_York") - normalDay) / 3600000;
  assert.equal(normalHours, 24);
});

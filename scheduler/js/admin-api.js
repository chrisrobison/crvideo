// Plain fetch wrappers for the two admin-UI backend endpoints
// (server/series-admin.php, server/channel-admin.php).
//
// Deliberately independent of store.js: that module owns the pre-
// existing, unrelated Drive/live-playlist scheduling concept (a
// different backend, a different data model entirely); these two talk
// to a completely different backend, so cf-series-admin.js/
// cf-channel-admin.js keep their own small local component state instead
// of entangling the two state models.
//
// These endpoints require a signed-in platform administrator. A 401 sends the
// browser to the account page; writes carry the session's CSRF token.

import { CHANNELS_URL } from "../../channels/broadcast.js";
import { TOPICS, subscribe } from "../../js/bus.js";

// scheduler/?org=<id> is a broadcaster's Studio: every endpoint is scoped to it.
const ORG = typeof location === "undefined" ? null : new URLSearchParams(location.search).get("org");
export const STUDIO_ORG = /^[0-9a-f]{32}$/.test(ORG || "") ? ORG : null;
const scoped = (url) => (ORG ? `${url}${url.includes("?") ? "&" : "?"}org=${encodeURIComponent(ORG)}` : url);

const SERIES_ENDPOINT = "../server/series-admin.php";
const CHANNEL_ENDPOINT = "../server/channel-admin.php";
const ANNOUNCER_ENDPOINT = "../server/announcer-admin.php";
const BUMP_ENDPOINT = "../server/bump-admin.php";
const EXPLORER_ENDPOINT = "../server/explorer-admin.php";

const ACCOUNT_PAGE = "../account/";
const SESSION_ENDPOINT = "../api/auth.php?action=session";
const GET_CACHE_TTL_MS = 15000;

const getCache = new Map();
let csrfPromise = null;

export function clearAdminApiCache() {
  getCache.clear();
}

subscribe(TOPICS.STUDIO_CHANGED, () => clearAdminApiCache());

async function parse(r) {
  if (r.status === 401 && typeof location !== "undefined") location.href = `${ACCOUNT_PAGE}#signin`;
  const body = await r.json().catch(() => null);
  if (!r.ok || !body?.ok) {
    const err = new Error(body?.error || `Request failed (HTTP ${r.status})`);
    err.status = r.status;
    throw err;
  }
  return body;
}

function getCsrf(force = false) {
  if (!csrfPromise || force) {
    csrfPromise = fetch(SESSION_ENDPOINT, { cache: "no-store" })
      .then(parse)
      .then((r) => r.csrf)
      .catch((err) => {
        csrfPromise = null;
        throw err;
      });
  }
  return csrfPromise;
}

async function getJson(url, { cache = true } = {}) {
  const target = url === SESSION_ENDPOINT ? url : scoped(url);
  if (!cache || url === SESSION_ENDPOINT) {
    return parse(await fetch(target, { cache: "no-store" }));
  }
  const hit = getCache.get(target);
  if (hit && Date.now() - hit.at < GET_CACHE_TTL_MS) return hit.promise;
  const promise = fetch(target, { cache: "no-store" })
    .then(parse)
    .catch((err) => {
      if (getCache.get(target)?.promise === promise) getCache.delete(target);
      throw err;
    });
  getCache.set(target, { at: Date.now(), promise });
  return promise;
}

async function postJson(url, payload, retried = false) {
  const csrf = await getCsrf(retried);
  const r = await fetch(scoped(url), {
    method: "POST",
    headers: { "Content-Type": "application/json", "X-CSRF-Token": csrf },
    body: JSON.stringify(payload),
  });
  if (r.status === 403 && !retried) {
    const clone = await r.clone().json().catch(() => null);
    if (/csrf|token/i.test(clone?.error || "")) {
      csrfPromise = null;
      return postJson(url, payload, true);
    }
  }
  const body = await parse(r);
  clearAdminApiCache();
  return body;
}

export const seriesAdminApi = {
  list: () => getJson(`${SERIES_ENDPOINT}?action=list`).then((r) => r.series),
  saveEpisode: (payload) => postJson(SERIES_ENDPOINT, { action: "save_episode", ...payload }),
  refresh: (seriesId, dryRun) => postJson(SERIES_ENDPOINT, { action: "refresh", series_id: seriesId, dry_run: !!dryRun }),
  newImport: (payload) => postJson(SERIES_ENDPOINT, { action: "new_import", ...payload }),
};

export const channelAdminApi = {
  list: () => getJson(`${CHANNEL_ENDPOINT}?action=list`).then((r) => r.channels),
  saveCatalog: (channelId, seriesIds) => postJson(CHANNEL_ENDPOINT, { action: "save_catalog", channel_id: channelId, series_ids: seriesIds }),
  saveProgramming: (channelId, blocks) => postJson(CHANNEL_ENDPOINT, { action: "save_programming", channel_id: channelId, blocks }),
  publish: (channelId, opts) => postJson(CHANNEL_ENDPOINT, { action: "publish", channel_id: channelId, ...opts }),
  // Compiles the SAVED programming in a throwaway copy of the channel and returns the
  // schedule.json a real publish would write ({exitCode, stdout, stderr, schedule}).
  previewSchedule: (channelId, opts) => postJson(CHANNEL_ENDPOINT, { action: "preview_schedule", channel_id: channelId, ...opts }),
};

// The channels' own static files, read directly (they are plain JSON next to
// the player): the live schedule, the previous publish (.bak), the meta
// (anchor) and the announcer's generated announcements. Read-only.
const channelFile = (path) => new URL(path, CHANNELS_URL).href;

async function getStatic(path, { optional = false } = {}) {
  const r = await fetch(path, { cache: "no-store" });
  if (!r.ok) {
    if (optional && r.status === 404) return null;
    throw new Error(`Could not load ${path} (HTTP ${r.status})`);
  }
  return r.json();
}

export const scheduleFileApi = {
  schedule: (id) => getStatic(channelFile(`${encodeURIComponent(id)}/schedule.json`)),
  previousSchedule: (id) => getStatic(channelFile(`${encodeURIComponent(id)}/schedule.json.bak`), { optional: true }),
  meta: (id) => getStatic(channelFile(`${encodeURIComponent(id)}/meta.json`)),
  announcements: (id) => getStatic(channelFile(`${encodeURIComponent(id)}/announcements.json`), { optional: true }).then((j) => j?.announcements || []),
};

// server/announcer-admin.php -- the AI continuity announcer's admin surface
// (see channels/announcer/README.md). A thin wrapper; see that file's header
// for what each action does.
export const announcerAdminApi = {
  list: () => getJson(`${ANNOUNCER_ENDPOINT}?action=list`).then((r) => r.channels),
  voices: (channelId) => getJson(`${ANNOUNCER_ENDPOINT}?action=voices&channel_id=${encodeURIComponent(channelId)}`),
  saveConfig: (channelId, config) => postJson(ANNOUNCER_ENDPOINT, { action: "save_config", channel_id: channelId, config }),
  previewVoice: (channelId, voice) => postJson(ANNOUNCER_ENDPOINT, { action: "preview_voice", channel_id: channelId, voice }),
  regenerate: (channelId, transitionId, opts) => postJson(ANNOUNCER_ENDPOINT, { action: "regenerate", channel_id: channelId, transition_id: transitionId, ...opts }),
  generateQueue: (channelId) => postJson(ANNOUNCER_ENDPOINT, { action: "generate_queue", channel_id: channelId }),
  approveScript: (channelId, scriptHash, text) => postJson(ANNOUNCER_ENDPOINT, { action: "approve_script", channel_id: channelId, script_hash: scriptHash, text }),
};

// server/bump-admin.php -- the bump creator's admin surface (see
// bumps/README.md for the full schema). Same thin, un-opinionated wrapper
// posture as the others above.
export const bumpAdminApi = {
  list: () => getJson(`${BUMP_ENDPOINT}?action=list`).then((r) => r.bumps),
  media: () => getJson(`${BUMP_ENDPOINT}?action=media`),
  create: (bump) => postJson(BUMP_ENDPOINT, { action: "create", ...bump }).then((r) => r.bump),
  update: (id, bump) => postJson(BUMP_ENDPOINT, { action: "update", id, ...bump }).then((r) => r.bump),
  delete: (id) => postJson(BUMP_ENDPOINT, { action: "delete", id }),
  // Channel scheduling (channels/<id>/bump-schedule.json) -- a separate
  // concern from the bump definitions above, see bump-admin.php's header.
  schedules: () => getJson(`${BUMP_ENDPOINT}?action=schedules`).then((r) => r.channels),
  saveSchedule: (channelId, enabled, rules) => postJson(BUMP_ENDPOINT, { action: "save_schedule", channel_id: channelId, enabled, rules }).then((r) => r.schedule),
};

// server/explorer-admin.php -- READ-ONLY compact projections of series/*/series.json
// for CURTV Explorer (the full series list above is ~6 MB). GET only.
export const explorerAdminApi = {
  seriesIndex: () => getJson(`${EXPLORER_ENDPOINT}?action=series_index`).then((r) => r.series),
  series: (id) => getJson(`${EXPLORER_ENDPOINT}?action=series&id=${encodeURIComponent(id)}`).then((r) => r.series),
  episodeIndex: () => getJson(`${EXPLORER_ENDPOINT}?action=episode_index`).then((r) => r.episodes),
};

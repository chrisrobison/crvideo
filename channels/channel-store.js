// channels/channel-store.js -- channel/catalog/theme/announcement/bump loaders and caching.

import { applyLineup, savedLineup } from "./lineup.js";
import { fetchJson, resolveCatalog } from "./catalog-resolver.js";
import { buildTimeline, buildEpgTimeline, buildGuideTimeline, fixShoutingTitle } from "./timeline.js";

export const CHANNEL_ID = /^[a-z0-9][a-z0-9-]*$/;
const BUMP_ID = /^[a-z0-9][a-z0-9_-]{0,80}$/;

// In a broadcaster's Studio (scheduler/?org=<id> or its embedded Guide iframe
// channels/index.html?org=<id>) every house-channel read comes from that
// organization's workspace, served by view.php in the repo's own layout.
export const APP_CHANNELS_URL = new URL("./", import.meta.url);
const studioOrg = typeof location !== "undefined"
  && (location.pathname?.includes("/scheduler/") || location.pathname?.includes("/channels/"))
  ? new URLSearchParams(location.search).get("org")
  : null;
export const CHANNELS_URL = /^[0-9a-f]{32}$/.test(studioOrg || "")
  ? new URL(`../view.php/o-${studioOrg}/channels/`, import.meta.url)
  : APP_CHANNELS_URL;

const isNotFound = (err) => err?.status === 404;

/** This site's own channels, ignoring the viewer's lineup. */
export async function listHouseChannels() {
  const { channels } = await fetchJson(new URL("channels.php", CHANNELS_URL));
  return channels || [];
}

let defaultLineup = null;
function regionalDefault() {
  const region = /-([A-Z]{2})\b/.exec(globalThis.navigator?.language || "")?.[1] || "";
  if (!defaultLineup) {
    defaultLineup = fetchJson(new URL(`../api/catalog.php?action=default&region=${region}`, APP_CHANNELS_URL))
      .then((r) => r.lineup?.channels || null)
      .catch((err) => {
        if (!isNotFound(err)) defaultLineup = null; // retry transient failures later
        return null;
      });
  }
  return defaultLineup;
}

async function sharedMeta(id) {
  try {
    const base = new URL(`../view.php/${id.slice(2)}/channels/c/`, APP_CHANNELS_URL);
    return { id, ...(await fetchJson(new URL("meta.json", base))) };
  } catch {
    return null; // no longer available
  }
}

/** The channels the guide and remote show: the viewer's lineup (see lineup.js). */
export async function listChannels() {
  const house = await listHouseChannels();
  if (/^[0-9a-f]{32}$/.test(studioOrg || "")) return house;
  const mine = savedLineup();
  return applyLineup(house, mine?.channels ?? await regionalDefault(), sharedMeta, mine !== null);
}

// Media taken down by CURTV also stops on this site's own channels.
let blocklist = null;
const loadBlocklist = () => {
  if (!blocklist) {
    blocklist = fetchJson(new URL("../api/blocklist.php", APP_CHANNELS_URL))
      .then((r) => new Set(r.keys || []))
      .catch((err) => {
        if (!isNotFound(err)) blocklist = null;
        return new Set();
      });
  }
  return blocklist;
};

/** Mirrors Moderation::key() on the server. */
export function mediaKey(item) {
  if (item?.source?.provider === "youtube" && item.source.video_id) return `youtube:${item.source.video_id}`;
  const url = item?.source?.url ?? item?.media_url;
  if (!url) return null;
  try {
    const u = new URL(url);
    return `url:${u.protocol}//${u.host}${u.pathname}${u.search}`;
  } catch {
    return `url:${url}`;
  }
}

export function applyBlocklist(schedule, keys) {
  if (!keys.size) return schedule;
  return {
    ...schedule,
    blocks: (schedule.blocks || []).map((b) => ({
      ...b,
      items: (b.items || []).map((i) => (keys.has(mediaKey(i)) ? { type: "gap", start: i.start, duration: i.duration } : i)),
    })),
  };
}

/** Load one channel. Pass `meta` when it's already in hand to skip refetching it.
 *  Pass `{ epgOnly: true }` from guide/viewer views to prefer compact epg.json when advertised. */
export async function loadChannel(id, meta = null, { epgOnly = false } = {}) {
  if (!CHANNEL_ID.test(id || "")) throw new Error(`Bad channel id: ${id}`);
  // "t-<32 hex>" is a broadcaster-account channel, readable only through
  // view.php anchored to APP_CHANNELS_URL (never CHANNELS_URL, which may
  // already point at /view.php/o-<org>/channels/ in Studio mode).
  const shared = /^t-([0-9a-f]{32})$/.exec(id);
  const base = shared
    ? new URL(`../view.php/${shared[1]}/channels/c/`, APP_CHANNELS_URL)
    : new URL(`${id}/`, CHANNELS_URL);
  meta ??= await fetchJson(new URL("meta.json", base));

  let schedule = null;
  let usedEpg = false;
  if (epgOnly && meta.hasEpg && !shared) {
    try {
      schedule = await fetchJson(new URL("epg.json", base));
      usedEpg = true;
    } catch {
      schedule = null;
    }
  }
  if (!schedule) {
    schedule = await fetchJson(new URL(meta.schedule || "schedule.json", base));
  }
  // view.php already filters broadcaster channels; epg.json has no media keys.
  if (!shared && !usedEpg) schedule = applyBlocklist(schedule, await loadBlocklist());
  const anchorRaw = usedEpg && schedule.anchor ? schedule.anchor : meta.anchor;
  const anchor = anchorRaw ? Date.parse(anchorRaw) / 1000 : 0;
  const guide = meta.guide ? await fetchJson(new URL(meta.guide, base)).catch(() => null) : null;
  const formatTitle = meta.fixAllCapsTitles ? fixShoutingTitle : null;
  const bumpsUrl = shared
    ? new URL("../../bumps/", base).href
    : new URL("../bumps/", CHANNELS_URL).href;
  return {
    id,
    number: Number.isFinite(meta.number) ? meta.number : null,
    name: meta.name || schedule.channel || id,
    description: meta.description || "",
    logo: meta.logo ? new URL(meta.logo, base).href : null,
    theme: (meta.theme && typeof meta.theme === "object") ? meta.theme : null,
    catalogUrl: new URL(meta.catalog || "catalog.json", base).href,
    themeUrl: new URL(meta.bumperTheme || "theme.json", base).href,
    announcementsUrl: new URL(meta.announcements || "announcements.json", base).href,
    bumpScheduleUrl: new URL(meta.bumpSchedule || "bump-schedule.json", base).href,
    bumpsUrl,
    timeline: buildTimeline(schedule, Number.isFinite(anchor) ? anchor : 0, formatTitle),
    epgTimeline: buildGuideTimeline(guide) ?? buildEpgTimeline(schedule, Number.isFinite(anchor) ? anchor : 0, formatTitle),
  };
}

const catalogs = new Map();

/** A channel's catalog.json as a Map of item id -> item (year, creator, description...). */
export function loadCatalog(channel) {
  if (!catalogs.has(channel.catalogUrl)) {
    const p = resolveCatalog(channel.catalogUrl, { fetchJson })
      .then(({ items, errors }) => {
        if (errors.length) {
          console.warn(`Catalog ${channel.catalogUrl}:`, errors);
          const catalogFetchPrefix = `failed to fetch catalog ${channel.catalogUrl}:`;
          const transientCatalogFail = errors.some((e) => e.startsWith(catalogFetchPrefix) && !e.endsWith("HTTP 404"));
          if (transientCatalogFail) catalogs.delete(channel.catalogUrl);
        }
        return items;
      })
      .catch((err) => {
        if (!isNotFound(err)) catalogs.delete(channel.catalogUrl);
        return new Map();
      });
    catalogs.set(channel.catalogUrl, p);
  }
  return catalogs.get(channel.catalogUrl);
}

/** Looks up an item directly by id, then falls back to "<seriesId>:<id>" suffix match. */
export function findCatalogItem(catalog, id) {
  if (!catalog || id == null) return null;
  const direct = catalog.get(id);
  if (direct) return direct;
  const suffix = `:${id}`;
  for (const item of catalog.values()) {
    if (typeof item.id === "string" && item.id.endsWith(suffix)) return item;
  }
  return null;
}

const themes = new Map();

/** A channel's optional theme.json, cached per channel. */
export function loadTheme(channel) {
  if (!themes.has(channel.themeUrl)) {
    const p = fetchJson(channel.themeUrl).catch((err) => {
      if (!isNotFound(err)) themes.delete(channel.themeUrl);
      return null;
    });
    themes.set(channel.themeUrl, p);
  }
  return themes.get(channel.themeUrl);
}

const announcementManifests = new Map();

/** Resolve root-absolute announcer audio URLs against the app root above channels/. */
export function resolveAnnouncementAudioUrl(audio, channelsUrl = APP_CHANNELS_URL) {
  if (typeof audio !== "string" || !audio.startsWith("/") || audio.startsWith("//")) return audio;
  return new URL(audio.slice(1), new URL("../", channelsUrl)).href;
}

/** A channel's optional announcements.json, cached per channel. */
export function loadAnnouncements(channel) {
  if (!announcementManifests.has(channel.announcementsUrl)) {
    const p = fetchJson(channel.announcementsUrl)
      .then((doc) => (Array.isArray(doc?.announcements) ? doc.announcements : []))
      .then((list) => list.map((a) => (a && typeof a.audio === "string" ? { ...a, audio: resolveAnnouncementAudioUrl(a.audio) } : a)))
      .catch((err) => {
        if (!isNotFound(err)) announcementManifests.delete(channel.announcementsUrl);
        return [];
      });
    announcementManifests.set(channel.announcementsUrl, p);
  }
  return announcementManifests.get(channel.announcementsUrl);
}

const bumpSchedules = new Map();

/** A channel's optional bump-schedule.json, cached per channel. */
export function loadBumpSchedule(channel) {
  if (!bumpSchedules.has(channel.bumpScheduleUrl)) {
    const p = fetchJson(channel.bumpScheduleUrl)
      .then((doc) => ({
        enabled: doc?.enabled === true,
        rules: Array.isArray(doc?.rules) ? doc.rules : [],
      }))
      .catch((err) => {
        if (!isNotFound(err)) bumpSchedules.delete(channel.bumpScheduleUrl);
        return { enabled: false, rules: [] };
      });
    bumpSchedules.set(channel.bumpScheduleUrl, p);
  }
  return bumpSchedules.get(channel.bumpScheduleUrl);
}

const bumpDefinitions = new Map();

/** One bump's definition (bumps/<id>.json), validated and cached by URL. */
export function loadBumpDefinition(id, bumpsUrl = new URL("../bumps/", CHANNELS_URL).href) {
  if (typeof id !== "string" || !BUMP_ID.test(id)) return Promise.resolve(null);
  const url = new URL(`${id}.json`, bumpsUrl).href;
  if (!bumpDefinitions.has(url)) {
    const p = fetchJson(url).catch((err) => {
      if (!isNotFound(err)) bumpDefinitions.delete(url);
      return null;
    });
    bumpDefinitions.set(url, p);
  }
  return bumpDefinitions.get(url);
}

/** Resolves the bumpIds referenced by `rules` into `{[id]: definition}`. */
export async function loadBumpDefinitionsFor(rules, bumpsUrl) {
  const ids = [...new Set((rules || []).map((r) => r?.bumpId).filter((id) => typeof id === "string" && BUMP_ID.test(id)))];
  const defs = await Promise.all(ids.map((id) => loadBumpDefinition(id, bumpsUrl)));
  const out = {};
  ids.forEach((id, i) => { if (defs[i]) out[id] = defs[i]; });
  return out;
}

/** Picks the "coming up next" narration URL for a continuity airing. */
export function findAnnouncementAudio(announcements, airing) {
  if (!Array.isArray(announcements) || !airing) return null;
  const match = announcements.find(
    (a) => a && a.transitionId === airing.id && a.type === "coming_up_next" && a.status === "ready" && a.audio,
  );
  if (!match) return null;
  if (airing.nextProgramId != null && match.toEpisodeId != null && airing.nextProgramId !== match.toEpisodeId) {
    return null;
  }
  return match.audio;
}

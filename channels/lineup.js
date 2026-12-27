// The viewer's own channel lineup: which channels, in what order, and which are
// favourites. Kept in this browser (optionally copied to an account). Once a
// viewer has changed it, it is never changed for them: new channels are only
// offered in the catalog.
const KEY = "curtv:lineup";
const ID = /^(t-[0-9a-f]{32}|[a-z0-9][a-z0-9-]{0,99})$/;

const clean = (list) => [...new Set((Array.isArray(list) ? list : []).filter((id) => typeof id === "string" && ID.test(id)))].slice(0, 300);

/** @returns {{channels: string[], favorites: string[]} | null} null when never customized */
export function savedLineup(storage = globalThis.localStorage) {
  try {
    const data = JSON.parse(storage.getItem(KEY));
    return data && Array.isArray(data.channels) ? { channels: clean(data.channels), favorites: clean(data.favorites) } : null;
  } catch {
    return null;
  }
}

export function saveLineup(lineup, storage = globalThis.localStorage) {
  const data = { channels: clean(lineup.channels), favorites: clean(lineup.favorites) };
  storage.setItem(KEY, JSON.stringify(data));
  return data;
}

export const resetLineup = (storage = globalThis.localStorage) => storage.removeItem(KEY);

export function move(list, id, step) {
  const i = list.indexOf(id);
  const j = i + step;
  if (i < 0 || j < 0 || j >= list.length) return list;
  const out = [...list];
  [out[i], out[j]] = [out[j], out[i]];
  return out;
}

/**
 * The channel list the guide and remote use.
 * @param {object[]} house this site's own channels ({id, ...meta})
 * @param {string[]|null} ids the lineup: the viewer's, else a regional default, else null
 * @param {(id: string) => Promise<object|null>} fetchShared meta for a broadcaster channel, null if unavailable
 */
export async function applyLineup(house, ids, fetchShared, customized) {
  if (!ids) return house;
  const byId = new Map(house.map((c) => [c.id, c]));
  const found = await Promise.all(ids.map(async (id) => byId.get(id) ?? (id.startsWith("t-") ? fetchShared(id) : null)));
  const list = found.filter(Boolean);
  if (!list.length) return house; // never leave a viewer with an empty set
  // A viewer's own order sets the channel numbers; a default lineup keeps them.
  return list.map((c, i) => ({ ...c, number: customized || !Number.isFinite(c.number) ? i + 1 : c.number }));
}

import { listChannels, listHouseChannels } from "./broadcast.js";
import { move, resetLineup, savedLineup, saveLineup } from "./lineup.js";
import { api, el, statusLine } from "../js/dom.js";
import { report } from "./analytics.js";
import "./viewer/nav.js";

const { say, run } = statusLine();
const request = api("../api/auth.php?action=session");
const $ = (id) => document.getElementById(id);
let names = new Map();
let catalogReqId = 0;
let searchTimer = 0;

/** Starts from what the viewer sees now the first time they change something. */
async function current() {
  return savedLineup() ?? { channels: (await listChannels()).map((c) => c.id), favorites: [] };
}

async function change(edit, message) {
  saveLineup(edit(await current()));
  await renderMine();
  await renderCatalog();
  say(message);
}

const button = (label, onClick, ariaLabel) =>
  el("button", { type: "button", className: "quiet", onclick: () => run(onClick), ariaLabel: ariaLabel || label }, label);

async function renderMine() {
  const lineup = await current();
  const missingShared = lineup.channels.filter((id) => !names.has(id) && /^t-[0-9a-f]{32}$/.test(id));
  if (missingShared.length) {
    await Promise.allSettled(missingShared.map(async (id) => {
      try {
        const res = await fetch(`../view.php/${id.slice(2)}/channels/c/meta.json`);
        if (!res.ok) return;
        const meta = await res.json();
        if (meta?.name) names.set(id, meta.name);
      } catch { /* fall through to unavailable label */ }
    }));
  }
  for (const id of lineup.channels) if (!names.has(id)) names.set(id, "Unavailable channel");
  const rows = lineup.channels.map((id, i) => {
    const name = names.get(id);
    const fav = lineup.favorites.includes(id);
    return el("div", { className: "row" },
      el("span", {}, `${i + 1}. ${name}`),
      el("a", { href: `watch.html?ch=${id}` }, "Watch"),
      button(fav ? "★" : "☆", () => change((l) => ({ ...l, favorites: fav ? l.favorites.filter((x) => x !== id) : [...l.favorites, id] }), "Favourites saved."),
        `${fav ? "Remove" : "Add"} ${name} ${fav ? "from" : "to"} favourites`),
      button("↑", () => change((l) => ({ ...l, channels: move(l.channels, id, -1) }), "Moved."), `Move ${name} up`),
      button("↓", () => change((l) => ({ ...l, channels: move(l.channels, id, 1) }), "Moved."), `Move ${name} down`),
      button("Remove", async () => {
        report("remove", id);
        await change((l) => ({ channels: l.channels.filter((x) => x !== id), favorites: l.favorites.filter((x) => x !== id) }), `${name} removed.`);
      }, `Remove ${name}`));
  });
  const favorites = lineup.favorites.filter((id) => lineup.channels.includes(id));
  $("mine").replaceChildren(el("section", {},
    favorites.length ? el("p", {}, "Favourites: ", ...favorites.map((id) => el("a", { href: `watch.html?ch=${id}`, style: "margin-right:12px" }, names.get(id)))) : null,
    ...rows,
    button("Reset to the default lineup", async () => { resetLineup(); await renderMine(); await renderCatalog(); say("Lineup reset."); }),
    button("Save to my account", async () => {
      await request("../api/lineup.php", { action: "save", ...(await current()) });
      say("Saved to your account.");
    }),
    button("Load from my account", async () => {
      const { lineup: stored } = await request("../api/lineup.php?action=get");
      if (!stored) return say("Nothing is saved on your account yet.");
      await change(() => stored, "Loaded from your account.");
    })));
}

function card(channel, inLineup) {
  return el("article", {},
    el("h3", {}, channel.logo ? el("img", { src: channel.logo, alt: "", className: "logo" }) : null, channel.name),
    el("p", { className: "muted" }, [channel.programmer, channel.category, ...channel.tags].filter(Boolean).join(" · ")),
    channel.description ? el("p", {}, channel.description) : null,
    channel.regions?.length ? el("p", { className: "muted" }, `Available in: ${channel.regions.join(", ")}`) : null,
    channel.technical_requirements ? el("p", { className: "muted" }, `Requires: ${channel.technical_requirements}`) : null,
    channel.editorial_statement ? el("details", {}, el("summary", {}, "Editorial philosophy"), el("p", {}, channel.editorial_statement)) : null,
    el("a", { href: `watch.html?ch=${channel.id}` }, "Preview"), " ",
    inLineup ? el("span", { className: "muted" }, "In your lineup")
      : button("Add to my lineup", async () => {
      report("add", channel.id);
      await change((l) => ({ ...l, channels: [...l.channels, channel.id] }), `${channel.name} added.`);
    }, `Add ${channel.name} to my lineup`));
}

async function renderCatalog() {
  const reqId = ++catalogReqId;
  const rawQuery = $("q").value;
  const rawCategory = $("category").value;
  const [house, data] = await Promise.all([
    listHouseChannels(),
    request(`../api/catalog.php?q=${encodeURIComponent(rawQuery)}&category=${encodeURIComponent(rawCategory)}`)
      .catch(() => ({ channels: [], categories: [], featured: [], recent: [], bundles: [] })),
  ]);
  if (reqId !== catalogReqId) return;
  const lineup = new Set((await current()).channels);
  if (reqId !== catalogReqId) return;
  const mark = (c) => `${data.featured.includes(c.id) ? "Featured" : data.recent.includes(c.id) ? "Recently added" : ""}`;
  const query = rawQuery.trim().toLowerCase();
  const ours = rawCategory ? [] : house
    .map((c) => ({ id: c.id, name: c.name, programmer: "CURTV", description: c.description || "", editorial_statement: "", category: "", tags: [], logo: c.logo ? `${c.id}/${c.logo}` : null }))
    .filter((c) => !query || `${c.name} ${c.description}`.toLowerCase().includes(query));
  const shared = data.channels.map((c) => ({ ...c, id: c.watch_key, featuredId: c.id, logo: c.logo ? `../${c.logo}` : null,
    category: [mark(c), c.category].filter(Boolean).join(" · ") }));
  shared.sort((a, b) => Number(data.featured.includes(b.featuredId)) - Number(data.featured.includes(a.featuredId)));
  const all = [...shared, ...ours];
  $("catalog").replaceChildren(...(all.length ? all.map((c) => card(c, lineup.has(c.id))) : [el("p", {}, "No channels match.")]));
  $("bundles").replaceChildren(...data.bundles.map((b) => el("article", {},
    el("h3", {}, `Bundle: ${b.name}`), el("p", {}, b.description),
    el("p", { className: "muted" }, b.channels.map((id) => names.get(id) || "a channel").join(", ")),
    button("Add these channels", () => change((l) => ({ ...l, channels: [...l.channels, ...b.channels.filter((id) => !l.channels.includes(id))] }), "Bundle added.")))));
  const select = $("category");
  for (const name of data.categories) {
    if (![...select.options].some((o) => o.value === name)) select.append(el("option", { value: name }, name));
  }
}

async function start() {
  const [house, data] = await Promise.all([listHouseChannels(), request("../api/catalog.php").catch(() => ({ channels: [] }))]);
  names = new Map([...house.map((c) => [c.id, c.name]), ...data.channels.map((c) => [c.watch_key, c.name])]);
  await renderMine();
  await renderCatalog();
}

$("q").oninput = () => {
  clearTimeout(searchTimer);
  searchTimer = setTimeout(() => run(renderCatalog), 200);
};
$("category").onchange = () => run(renderCatalog);
run(start);

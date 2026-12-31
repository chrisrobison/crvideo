// Reviewer and administrator console. Every rule is enforced by api/admin.php;
// this page only shows what the server allows.
import { api, el, statusLine } from "../js/dom.js";

const { say, run } = statusLine();
const request = api("../api/auth.php?action=session");
const app = document.getElementById("app");
const get = (action) => request(`../api/admin.php?action=${action}`);
const post = (action, data) => request("../api/admin.php", { action, ...data });
const button = (label, onClick) => el("button", { type: "button", className: "quiet", onclick: () => run(onClick) }, label);
const section = (title, rows, empty = "Nothing here.") => el("section", {}, el("h2", {}, title), ...(rows.length ? rows : [el("p", { className: "muted" }, empty)]));
const field = (label, input) => el("label", {}, label, input);
const input = (props = {}) => el("input", props);
const select = (values, value) => el("select", {}, ...values.map((v) => el("option", { value: v, selected: v === value }, v.replaceAll("_", " "))));
const note = () => input({ placeholder: "Note (sent to the broadcaster where relevant)", ariaLabel: "Note" });
const link = (key) => {
  const url = key?.startsWith("youtube:") ? `https://www.youtube.com/watch?v=${key.slice(8)}` : key?.startsWith("url:https://") ? key.slice(4) : null;
  return url ? el("a", { href: url, target: "_blank", rel: "noopener noreferrer" }, "Open source") : null;
};

function decide(show, label, action, data, noteInput) {
  return button(label, async () => { await post(action, { ...data, note: noteInput.value }); await show(); say("Saved."); });
}

let currentUserRole = null;

const views = {
  async Review() {
    const q = await get("queue");
    const show = views.Review;
    app.replaceChildren(
      section("Channels", q.channels.map((c) => {
        const n = note();
        return el("article", {}, el("h3", {}, c.name), el("p", { className: "muted" }, `${c.organization} · ${c.plan} · ${c.review_state.replaceAll("_", " ")}`),
          el("a", { href: `../channels/watch.html?ch=t-${c.id}` }, "Preview"), field("Note", n),
          ...["under_review", "approved", "changes_requested", "rejected", "suspended"].map((s) => decide(show, s.replaceAll("_", " "), "review_channel", { id: c.id, state: s }, n)),
          currentUserRole === "admin"
            ? button(c.featured ? "Stop featuring" : "Feature", async () => { await post("feature", { id: c.id, featured: !c.featured }); await show(); })
            : null);
      })),
      section("Videos waiting for review", q.items.map((i) => {
        const n = note();
        return el("article", {}, el("h3", {}, i.title), el("p", { className: "muted" }, `${i.organization} · ${i.canonical_key}`), link(i.canonical_key),
          el("details", {}, el("summary", {}, "Provenance and rights claim"), el("pre", {}, JSON.stringify(i.provenance, null, 2))),
          i.note ? el("p", {}, i.note) : null, field("Note", n),
          ...["approved", "rejected", "restricted"].map((s) => decide(show, s, "review_item", { id: i.id, state: s }, n)),
          button("Quarantine everywhere", async () => { await post("block", { media: i.canonical_key, state: "quarantined", note: n.value || "Held by reviewer" }); await show(); }));
      })),
      section("Reports", q.complaints.map((c) => {
        const n = note();
        const media = input({ value: c.canonical_key || "", placeholder: "Media to block, e.g. a URL or youtube:ID", ariaLabel: "Media to block" });
        return el("article", {}, el("h3", {}, `${c.type}: ${c.channel_name || "unknown channel"} (${c.status.replaceAll("_", " ")})`),
          el("p", { className: "muted" }, `${c.claimant_name || "anonymous"} ${c.claimant_email || ""} · ${c.public_id}`),
          el("pre", {}, c.description), c.counter_notice ? el("pre", {}, `Counter-notice:\n${c.counter_notice}`) : null,
          field("Media", media), field("Note", n),
          ...["reviewing", "actioned", "rejected", "restored", "withdrawn"].map((s) => button(s === "actioned" ? "remove media" : s, async () => {
            await post("complaint", { id: c.id, status: s, note: n.value, media: media.value });
            await show();
          })));
      })),
      section("Blocked media", q.blocked.map((b) => el("div", { className: "row" }, el("span", {}, `${b.state}: ${b.canonical_key} — ${b.reason}`),
        button("Unblock", async () => { await post("unblock", { media: b.canonical_key }); await show(); })))),
    );
  },

  async Organizations() {
    const { organizations } = await get("organizations");
    app.replaceChildren(section("Organizations", organizations.map((o) => {
      const kind = select(["plan", "storage"], "plan");
      const plan = select(["", "personal", "independent", "professional", "network", "storage_100", "storage_500", "storage_1000"], "");
      const days = input({ type: "number", min: 0, value: 0 });
      const reason = input({});
      return el("article", {}, el("h3", {}, o.name), el("p", { className: "muted" }, `${o.plan} · storage ${o.storage_plan} · ${o.channels} channels · ${(o.storage_bytes / 1e9).toFixed(2)} GB stored`),
        el("details", {}, el("summary", {}, "Grant or remove complimentary access"),
          field("Kind (used when clearing)", kind),
          field("Plan (empty removes the override)", plan), field("Days (0 = no end)", days), field("Reason (recorded)", reason),
          button("Apply", async () => {
            const resolvedKind = plan.value ? (plan.value.startsWith("storage_") ? "storage" : "plan") : kind.value;
            await post("set_plan", { org_id: o.id, kind: resolvedKind, plan: plan.value, days: Number(days.value), note: reason.value });
            await views.Organizations();
            say("Saved.");
          })));
    })),
    section("Storage", [button("Reconcile storage with the database", async () => { const r = await post("reconcile_storage", {}); say(JSON.stringify(r)); })]));
  },

  async Health() {
    const { ok, checks } = await get("health");
    app.replaceChildren(section(ok ? "Healthy" : "Needs attention", Object.entries(checks).map(([k, v]) => el("div", {}, `${k.replaceAll("_", " ")}: ${v}`))));
  },

  async Lineups() {
    const kind = select(["default", "bundle"], "default");
    const region = input({ maxLength: 2, placeholder: "US, or empty for everywhere" });
    const name = input({});
    const description = input({});
    const channels = el("textarea", { rows: 4, placeholder: "Channel ids, one per line (house folder names or t-… ids). Empty deletes." });
    const message = input({});
    const audience = select(["broadcasters", "everyone"], "broadcasters");
    const days = input({ type: "number", min: 0, value: 7 });
    app.replaceChildren(
      el("section", {}, el("h2", {}, "Default lineups and bundles"), field("Kind", kind), field("Region", region), field("Name", name), field("Description", description), field("Channels", channels),
        button("Save lineup", async () => { await post("lineup", { kind: kind.value, region: region.value, name: name.value, description: description.value, channels: channels.value.split(/\s+/).filter(Boolean) }); say("Saved."); })),
      el("section", {}, el("h2", {}, "Platform announcement"), field("Message", message), field("Audience", audience), field("Days shown", days),
        button("Post", async () => { await post("announce", { message: message.value, audience: audience.value, days: Number(days.value) }); say("Posted."); })),
    );
  },

  async Accounts() {
    const email = input({ type: "email" });
    app.replaceChildren(el("section", {}, el("h2", {}, "Disable an account"), field("Email", email),
      button("Disable and sign out", async () => { await post("disable_user", { email: email.value }); say("Disabled."); })));
  },

  async Audit() {
    const { entries } = await get("audit");
    app.replaceChildren(section("Audit log (latest 200)", entries.map((e) =>
      el("div", {}, `${e.created_at} · ${e.actor || "system"} · ${e.action} · ${e.target || ""}`))));
  },
};

async function start() {
  const { user } = await request("../api/auth.php?action=session");
  if (!user || !["admin", "reviewer"].includes(user.platform_role)) {
    app.replaceChildren(el("p", {}, "Sign in with a reviewer or administrator account on the ", el("a", { href: "../account/" }, "account page"), "."));
    return;
  }
  currentUserRole = user.platform_role;
  const names = user.platform_role === "admin" ? Object.keys(views) : ["Review"];
  document.getElementById("tabs").replaceChildren(...names.map((n) => button(n, views[n])));
  await views[names[0]]();
}

run(start);

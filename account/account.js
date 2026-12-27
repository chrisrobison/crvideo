// Sign-up, sign-in and "My channels". All content is set with textContent /
// value, never innerHTML: names and titles are other people's input.

const app = document.getElementById("app");
const statusLine = document.getElementById("status");
let csrf = "";

async function request(url, payload) {
  const r = await fetch(url, payload
    ? { method: "POST", headers: { "Content-Type": "application/json", "X-CSRF-Token": csrf }, body: JSON.stringify(payload) }
    : { cache: "no-store" });
  const body = await r.json().catch(() => null);
  if (!r.ok || !body?.ok) throw new Error(body?.error || `Request failed (HTTP ${r.status})`);
  if (body.csrf) csrf = body.csrf;
  return body;
}
const auth = (action, data = {}) => request("../api/auth.php", { action, ...data });
const studio = (action, data = {}) => request("../api/studio.php", { action, ...data });

function el(tag, props = {}, ...children) {
  const node = Object.assign(document.createElement(tag), props);
  node.append(...children.filter((c) => c != null));
  return node;
}

const say = (text) => { statusLine.textContent = text; };
const run = async (fn) => {
  say("");
  try { await fn(); } catch (err) { say(err.message); }
};
const button = (label, onClick, quiet = false) =>
  el("button", { type: "button", className: quiet ? "quiet" : "", onclick: () => run(onClick) }, label);

/** fields: [name, label, inputProps | string[] (select options)] */
function form(title, fields, submitLabel, onSubmit) {
  const inputs = {};
  const node = el("form", {}, el("h3", {}, title));
  for (const [name, label, spec = {}] of fields) {
    const input = Array.isArray(spec)
      ? el("select", { name }, ...spec.map((v) => el("option", { value: v }, v.replaceAll("_", " "))))
      : el("input", { name, required: spec.required !== false, ...spec });
    if (Array.isArray(spec)) input.setAttribute("aria-label", label); // else its options join the name
    inputs[name] = input;
    node.append(input.type === "checkbox" ? el("label", {}, input, label) : el("label", {}, label, input));
  }
  node.append(el("button", { type: "submit" }, submitLabel));
  node.onsubmit = (e) => {
    e.preventDefault();
    const values = Object.fromEntries(Object.entries(inputs).map(([k, i]) => [k, i.type === "checkbox" ? i.checked : i.value]));
    run(() => onSubmit(values, node));
  };
  return node;
}

const EMAIL = ["email", "Email", { type: "email", autocomplete: "email" }];
const NEW_PASSWORD = ["password", "Password (10 characters or more)", { type: "password", autocomplete: "new-password", minLength: 10 }];
const done = (r, node) => { say(r.message); node.reset(); };

function signedOut() {
  app.replaceChildren(
    el("section", {}, form("Sign in", [EMAIL, ["password", "Password", { type: "password", autocomplete: "current-password" }]], "Sign in",
      async (v) => { await auth("login", v); await start(); })),
    el("section", {}, form("Create a broadcaster account", [["display_name", "Your name"], EMAIL, NEW_PASSWORD], "Create account",
      async (v, node) => done(await auth("register", v), node))),
    el("section", {}, form("Forgot your password?", [EMAIL], "Send reset link",
      async (v, node) => done(await auth("request_reset", v), node))),
  );
}

async function dashboard(user) {
  const { orgs, channels } = await request("../api/studio.php?action=overview");
  const nodes = [el("p", {}, `Signed in as ${user.email} `, button("Sign out", async () => { await auth("logout"); await start(); }, true))];
  if (user.platform_role === "admin") {
    nodes.push(el("p", {}, el("a", { href: "../scheduler/" }, "Open operator admin")));
  }
  for (const org of orgs) {
    const box = el("section", {}, el("h2", {}, org.name), el("p", { className: "muted" }, `${org.limits.label} plan · your role: ${org.role}`));
    box.append(el("p", {}, el("a", { href: `../scheduler/?org=${org.id}` }, "Open Studio (programming, schedule, Bump Studio, Explorer)")));
    for (const c of channels.filter((x) => x.org_id === org.id)) box.append(channelCard(c));
    if (org.role === "owner") {
      box.append(
        form("New channel", [["name", "Channel name"]], "Create channel", async (v) => { await studio("create_channel", { org_id: org.id, ...v }); await start(); }),
        form("Add an operator", [EMAIL, ["role", "Role", ["programmer", "media_manager"]]], "Add operator",
          async (v, node) => { await studio("add_member", { org_id: org.id, ...v }); node.reset(); say("Operator added."); }),
      );
    }
    nodes.push(box);
  }
  if (!orgs.some((o) => o.role === "owner")) {
    nodes.push(el("section", {}, form("Start broadcasting", [["name", "Organization or station name"]], "Create",
      async (v) => { await studio("create_org", v); await start(); })));
  }
  app.replaceChildren(...nodes);
}

function watchUrl(key) {
  return new URL(`../channels/watch.html?ch=${key}`, location.href).href;
}

function channelCard(c) {
  const detail = el("div");
  const open = async () => {
    const d = await request(`../api/studio.php?action=channel&id=${encodeURIComponent(c.id)}`);
    const reload = async (message) => { await open(); say(message); };
    const send = (action, data = {}) => studio(action, { channel_id: c.id, ...data });
    const parts = [
      el("h3", {}, "Videos"),
      el("ul", {}, ...d.videos.map((v) => el("li", {}, `${v.title} (${v.duration}s)`))),
    ];
    if (c.role !== "programmer") {
      parts.push(form("Add a video", [
        ["title", "Title"],
        ["url", "YouTube link or direct .mp4 / .webm URL", { type: "url" }],
        ["duration", "Length in seconds", { type: "number", min: 10, max: 43200 }],
        ["rights_status", "Rights basis", ["own_work", "creator_permission", "licensed", "public_domain"]],
        ["rights_holder", "Rights holder", { required: false }],
        ["rights_attested", "I have the right to broadcast this video", { type: "checkbox" }],
      ], "Add video", async (v) => { await send("add_video", { ...v, duration: Number(v.duration) }); await reload("Video added. Publish to put it on air."); }));
    }
    if (c.role !== "media_manager") {
      parts.push(button("Publish", async () => { await send("publish"); await reload("Published."); }));
    }
    if (c.role === "owner") {
      parts.push(
        form("Visibility", [["visibility", "Who can watch", ["private", "unlisted", "public"]]], "Save",
          async (v) => { await send("set_visibility", v); await start(); say("Visibility saved."); }),
        el("p", { className: "muted" }, "Unlisted: anyone with the link can watch; it is not private. Public: listed only after human review."),
        el("p", {}, "Unlisted link: ", el("code", {}, watchUrl(c.share_key))),
        button("Replace the unlisted link", async () => { await send("rotate_share_link"); await start(); say("The old link no longer works."); }, true),
        form("Invite a viewer (private)", [EMAIL], "Invite", async (v) => { await send("add_viewer", v); await reload("Invited. They sign in with that address."); }),
        el("ul", {}, ...d.viewers.map((email) => el("li", {}, `${email} `, button("Remove", async () => { await send("remove_viewer", { email }); await reload("Removed."); }, true)))),
      );
      parts.find((p) => p.tagName === "FORM" && p.querySelector("[name=visibility]")).querySelector("select").value = c.visibility;
    }
    detail.replaceChildren(...parts);
  };
  return el("div", {},
    el("h3", {}, c.name),
    el("p", { className: "muted" }, `${c.visibility} · review: ${c.review_state} · `, el("a", { href: watchUrl(c.watch_key) }, "Watch")),
    button("Manage", open, true),
    detail);
}

async function start() {
  const session = await request("../api/auth.php?action=session");
  csrf = session.csrf;
  if (session.user) await dashboard(session.user);
  else signedOut();
}

/** Email links arrive as #verify=<token> / #reset=<token>. */
async function handleLink() {
  const [key, token] = location.hash.slice(1).split("=");
  if (location.hash) history.replaceState(null, "", location.pathname);
  await start();
  if (key === "verify" && token) {
    app.replaceChildren(el("section", {}, form("Confirm your email", [["password", "The password you chose when signing up", { type: "password", autocomplete: "current-password" }]], "Verify",
      async (v) => { const r = await auth("verify", { token, ...v }); await start(); say(r.message); })));
  }
  if (key === "reset" && token) {
    app.replaceChildren(el("section", {}, form("Choose a new password", [NEW_PASSWORD], "Save password",
      async (v) => { const r = await auth("reset", { token, ...v }); await start(); say(r.message); })));
  }
}

run(handleLink);

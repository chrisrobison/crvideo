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
      : spec.type === "textarea"
        ? el("textarea", { name, rows: spec.rows || 3, required: spec.required !== false, value: spec.value || "" })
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
  const { orgs, channels, announcements } = await request("../api/studio.php?action=overview");
  const nodes = [el("p", {}, `Signed in as ${user.email} `, button("Sign out", async () => { await auth("logout"); await start(); }, true))];
  for (const a of announcements) nodes.push(el("section", {}, el("strong", {}, "From CURTV: "), a.message));
  if (user.platform_role === "admin") {
    nodes.push(el("p", {}, el("a", { href: "../scheduler/" }, "Open operator admin")));
  }
  if (user.platform_role !== "none") {
    nodes.push(el("p", {}, el("a", { href: "../admin/" }, "Open review console")));
  }
  for (const org of orgs) {
    const box = el("section", {}, el("h2", {}, org.name), el("p", { className: "muted" }, `${org.limits.label} plan · your role: ${org.role}`));
    box.append(el("p", {}, el("a", { href: `../scheduler/?org=${org.id}` }, "Open Studio (programming, schedule, Bump Studio, Explorer)")));
    if (org.role === "owner") box.append(billingPanel(org), reportsPanel(org));
    if (org.role !== "programmer") box.append(storagePanel(org));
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

function billingPanel(org, kind = "plan") {
  const body = el("div");
  const send = (action, data = {}) => request("../api/billing.php", { action, org_id: org.id, kind, ...data });
  const load = async (message) => {
    const b = await request(`../api/billing.php?action=status&org_id=${org.id}&kind=${kind}`);
    const paid = ["ACTIVE", "PENDING"].includes(b.status) && !b.cancel_date;
    const day = (t) => new Date(t * 1000).toLocaleDateString();
    body.replaceChildren(...[
      el("p", {}, `${kind === "storage" ? "Storage plan" : "Current plan"}: ${b.plans[b.plan]?.label ?? "none"}.`,
        b.complimentary ? " Granted by CURTV." : "",
        b.cancel_date ? ` Cancelled; paid through ${b.charged_through || b.cancel_date}.` : "",
        b.past_due_until ? ` Payment failed: update payment before ${day(b.past_due_until)} to keep your plan. Nothing is deleted.` : ""),
      b.available ? null : el("p", { className: "muted" }, "Online payment is not set up on this server."),
      ...(!b.available ? [] : Object.entries(b.plans).filter(([key, p]) => p.price_usd > 0 && !(paid && key === b.subscribed_plan)).map(([key, p]) =>
        button(`${paid ? "Switch to" : "Subscribe to"} ${p.label}: $${p.price_usd}/month${p.channels ? `, ${p.channels} channel${p.channels > 1 ? "s" : ""}` : " of storage"}`, async () => {
          if (paid) { await send("change_plan", { plan: key }); await load("Plan change requested; it applies at your next billing date."); }
          else location.href = (await send("checkout", { plan: key })).url;
        }, true))),
      paid && b.available ? button("Cancel subscription", async () => { await send("cancel"); await load("Cancelled. Your plan lasts until the paid period ends."); }, true) : null,
      b.available ? button("Refresh billing status", async () => { await send("refresh"); await start(); say("Billing status refreshed."); }, true) : null,
    ].filter(Boolean));
    if (message) say(message);
  };
  return el("details", { ontoggle() { if (this.open) run(load); } }, el("summary", {}, kind === "storage" ? "Storage plan" : "Plan and billing"), body);
}

function analyticsPanel(c) {
  const body = el("div");
  let period = "weekly";
  const load = async () => {
    const { report } = await request(`../api/studio.php?action=analytics&id=${c.id}&period=${period}`);
    const facts = [["Tune-ins", report.tune_ins], ["Viewing sessions", report.viewing_sessions], ["Minutes watched", report.minutes],
      ["Peak concurrent viewers", report.peak_concurrent], ["Average session (minutes)", report.average_session_minutes],
      ["Playback errors", report.playback_errors], ["Added to lineups", report.lineup_adds], ["Removed from lineups", report.lineup_removes]];
    body.replaceChildren(
      ...["daily", "weekly", "monthly"].map((p) => button(p, async () => { period = p; await load(); }, true)),
      el("p", { className: "muted" }, `Last ${report.period_days} day(s). ${report.notes}`),
      el("ul", {}, ...facts.filter(([, v]) => v !== undefined).map(([k, v]) => el("li", {}, `${k}: ${v}`))),
      el("h3", {}, "Most watched"),
      el("ol", {}, ...report.programs.map((p) => el("li", {}, `${p.title}: ${p.minutes} min`))),
      el("a", { href: `../api/export.php?id=${c.id}&period=${period}` }, "Download CSV"),
    );
  };
  return el("details", { ontoggle(e) { if (e.target === this && this.open) run(load); } }, el("summary", {}, "Analytics"), body);
}

function guidePanel(send, reload) {
  const file = el("input", { type: "file", accept: ".xml,.xmltv,text/xml", ariaLabel: "XMLTV file" });
  const id = el("input", { ariaLabel: "XMLTV channel id", placeholder: "XMLTV channel id (if the file has several)" });
  file.onchange = () => run(async () => {
    const r = await send("import_guide", { xmltv: await file.files[0].text(), xmltv_channel: id.value });
    file.value = "";
    await reload(`Imported ${r.programmes} programmes.`);
  });
  return el("details", {}, el("summary", {}, "Program guide (XMLTV)"),
    el("p", { className: "muted" }, "For live feeds: the guide shows these programmes. It does not change what plays."), id, file);
}

function reportsPanel(org) {
  const body = el("div");
  const load = async () => {
    const { reports } = await request(`../api/studio.php?action=reports&org_id=${org.id}`);
    body.replaceChildren(...(reports.length ? reports.map((r) => el("div", {},
      el("p", {}, `${r.type} report ${r.reference}: ${r.status.replaceAll("_", " ")} · ${r.channel_name || ""} · ${r.canonical_key || ""}`),
      r.status === "actioned" ? el("details", {}, el("summary", {}, "Send a counter-notice"), form("Counter-notice", [
        ["statement", "Why the removal is wrong", { type: "textarea" }],
        ["good_faith", "I state in good faith that this is accurate", { type: "checkbox" }],
      ], "Send", async (v) => { await studio("counter_notice", { org_id: org.id, reference: r.reference, ...v }); await load(); say("Sent."); })) : null,
    )) : [el("p", { className: "muted" }, "No reports.")]));
  };
  return el("details", { ontoggle(e) { if (e.target === this && this.open) run(load); } }, el("summary", {}, "Copyright and abuse reports"), body);
}

const size = (bytes) => bytes >= 1e9 ? `${(bytes / 1e9).toFixed(1)} GB` : `${(bytes / 1e6).toFixed(1)} MB`;

/** PUT with progress; resolves with the ETag the bucket returns. */
function put(url, blob, contentType, onProgress) {
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest();
    xhr.open("PUT", url);
    if (contentType) xhr.setRequestHeader("Content-Type", contentType);
    xhr.upload.onprogress = (e) => onProgress(e.loaded);
    xhr.onload = () => (xhr.status < 300 ? resolve(xhr.getResponseHeader("ETag")) : reject(new Error(`Upload failed (HTTP ${xhr.status}).`)));
    xhr.onerror = () => reject(new Error("Upload failed: check the connection (and the bucket's CORS settings)."));
    xhr.send(blob);
  });
}

async function upload(orgId, file, progress) {
  const send = (action, data) => request("../api/storage.php", { action, org_id: orgId, ...data });
  const started = await send("begin", { filename: file.name, size: file.size });
  const show = (done) => { progress.value = done / file.size; };
  progress.hidden = false;
  if (!started.multipart) {
    await put(started.url, file, started.content_type, show);
    return send("complete", { asset: started.asset });
  }
  const parts = [];
  for (let n = 1; n <= started.parts; n++) {
    const from = (n - 1) * started.part_size;
    const blob = file.slice(from, from + started.part_size);
    let etag = null;
    for (let attempt = 1; !etag; attempt++) { // a dropped part is retried, not the whole file
      try {
        etag = await put((await send("part_url", { asset: started.asset, part: n })).url, blob, null, (sent) => show(from + sent));
        if (!etag) throw new Error("The bucket did not expose the ETag header; fix its CORS settings.");
      } catch (err) {
        if (attempt >= 4) throw err;
        await new Promise((r) => setTimeout(r, attempt * 2000));
      }
    }
    parts.push({ number: n, etag });
  }
  return send("complete", { asset: started.asset, parts });
}

function storagePanel(org) {
  const body = el("div");
  const load = async () => {
    const d = await request(`../api/storage.php?action=dashboard&org_id=${org.id}`);
    const picker = el("input", { type: "file", ariaLabel: "File to upload", accept: ".mp4,.m4v,.webm,.mp3,.m4a,.jpg,.png,.webp" });
    const progress = el("progress", { max: 1, value: 0, hidden: true });
    picker.onchange = () => run(async () => {
      picker.disabled = true;
      await upload(org.id, picker.files[0], progress);
      await load();
      say("Uploaded. It can be used once it has been checked (usually within a minute).");
    });
    body.replaceChildren(...[
      el("p", {}, d.quota ? `${size(d.used)} of ${size(d.quota)} used.` : "No storage plan: you can still use your own hosting."),
      d.quota ? el("meter", { max: d.quota, value: d.used, ariaLabel: "Storage used" }) : null,
      el("p", { className: "muted" }, Object.entries(d.by_kind).map(([k, n]) => `${k}: ${size(Number(n))}`).join(" · ")),
      d.available && d.quota ? el("label", {}, "Upload a video, audio or image", picker) : null,
      progress,
      el("ul", {}, ...d.files.map((f) => el("li", {},
        `${f.filename} · ${size(f.bytes)} · ${f.status}${f.in_use ? "" : " · unused"}${f.problem ? ` · ${f.problem}` : ""} `,
        button("Delete", async () => {
          await request("../api/storage.php", { action: "delete", org_id: org.id, asset: f.id, force: !f.in_use || confirm("A channel uses this file. Delete anyway?") });
          await load();
        }, true)))),
      org.role === "owner" ? billingPanel(org, "storage") : null,
    ].filter(Boolean));
  };
  return el("details", { ontoggle(e) { if (e.target === this && this.open) run(load); } }, el("summary", {}, "Managed storage"), body);
}

function channelCard(c) {
  const detail = el("div");
  const open = async () => {
    const d = await request(`../api/studio.php?action=channel&id=${encodeURIComponent(c.id)}`);
    const reload = async (message) => { await open(); say(message); };
    const send = (action, data = {}) => studio(action, { channel_id: c.id, ...data });
    const canEdit = c.role !== "programmer";
    const filter = el("input", { type: "search", placeholder: "Search videos by title or tag", ariaLabel: "Search videos" });
    const rows = d.videos.map((v) => {
      const change = (data, message) => async () => { await send("update_videos", { video_ids: [v.id], ...data }); await reload(message); };
      const li = el("li", {},
        `${v.title} (${v.duration}s · ${v.kind.replaceAll("_", " ")} · ${v.provider}${v.status === "approved" ? "" : " · disabled"}) `,
        v.provider === "external" ? el("em", {}, "Viewers are linked to the service; it does not play on CURTV. ") : null,
        canEdit ? button(v.status === "approved" ? "Disable" : "Enable", change({ status: v.status === "approved" ? "disabled" : "approved" }, "Saved. Publish to apply."), true) : null,
        canEdit ? button("Delete", change({ delete: true }, "Deleted. Publish to apply."), true) : null,
        canEdit ? el("details", {}, el("summary", {}, "Edit"), form(`Edit ${v.title}`, [
          ["title", "Title", { value: v.title }],
          ["description", "Description", { type: "textarea", value: v.description, required: false }],
          ["tags", "Tags (comma separated)", { value: v.tags.join(", "), required: false }],
          ["duration", "Length in seconds", { type: "number", min: 10, max: 43200, value: v.duration }],
        ], "Save", async (f) => { await send("update_videos", { video_ids: [v.id], ...f, duration: Number(f.duration) }); await reload("Saved. Publish to apply."); })) : null,
      );
      li.dataset.search = `${v.title} ${v.tags.join(" ")}`.toLowerCase();
      return li;
    });
    filter.oninput = () => rows.forEach((li) => { li.hidden = !li.dataset.search.includes(filter.value.toLowerCase()); });
    const parts = [
      el("h3", {}, "Videos"),
      d.videos.length > 5 ? filter : null,
      el("ul", {}, ...rows),
      button("Export list (JSON)", async () => {
        const url = URL.createObjectURL(new Blob([JSON.stringify(d.videos, null, 2)], { type: "application/json" }));
        el("a", { href: url, download: `${c.name}-videos.json` }).click();
        URL.revokeObjectURL(url);
      }, true),
    ];
    if (c.role !== "programmer") {
      parts.push(form("Add a video", [
        ["title", "Title"],
        ["url", "YouTube, .mp4, .webm, .m3u8 or .mpd URL, or a subscription title link", { type: "url" }],
        ["kind", "Type", ["program", "bumper", "station_id", "promo", "filler", "advertisement"]],
        ["live", "This is a live stream", { type: "checkbox", required: false }],
        ["duration", "Length in seconds", { type: "number", min: 10, max: 43200 }],
        ["rights_status", "Rights basis", ["own_work", "creator_permission", "licensed", "public_domain"]],
        ["rights_holder", "Rights holder", { required: false }],
        ["rights_attested", "I have the right to broadcast this video", { type: "checkbox" }],
      ], "Add video", async (v) => { await send("add_video", { ...v, duration: Number(v.duration) }); await reload("Video added. Publish to put it on air."); }));
      const mine = el("div");
      parts.push(el("details", { ontoggle() {
        if (!this.open) return;
        run(async () => {
          const stored = await request(`../api/storage.php?action=dashboard&org_id=${c.org_id}`);
          const ready = stored.files.filter((f) => f.status === "ready" && f.duration);
          mine.replaceChildren(!ready.length ? el("p", { className: "muted" }, "No checked files in storage yet.") : form("Add from storage", [
            ["asset", "File", ready.map((f) => f.id)],
            ["title", "Title"],
            ["rights_status", "Rights basis", ["own_work", "creator_permission", "licensed", "public_domain"]],
            ["rights_attested", "I have the right to broadcast this file", { type: "checkbox" }],
          ], "Add", async (v) => { await send("add_video", v); await reload("Video added. Publish to put it on air."); }));
          mine.querySelectorAll("option").forEach((o) => { o.textContent = ready.find((f) => f.id === o.value)?.filename ?? o.textContent; });
        });
      } }, el("summary", {}, "Add from your managed storage"), mine));
      const found = el("div");
      parts.push(el("details", {}, el("summary", {}, "Import from the Internet Archive or a JSON list"),
        form("Internet Archive item", [["identifier", "Item identifier or details URL"]], "Look up", async (v) => {
          const r = await send("lookup_archive", v);
          const boxes = r.files.map((file) => ({ file, box: el("input", { type: "checkbox" }) }));
          found.replaceChildren(
            el("p", {}, `${r.title}. License stated by the uploader: ${r.license || "none"}. Being on the Archive is not permission.`),
            ...boxes.map(({ file, box }) => el("label", {}, box, `${file.title} (${file.duration}s)`)),
            form("Add the selected files", [
              ["rights_status", "Rights basis", ["public_domain", "licensed", "creator_permission", "own_work"]],
              ["rights_attested", "I have the right to broadcast these", { type: "checkbox" }],
            ], "Add", async (rights) => {
              await send("import_videos", { videos: boxes.filter((x) => x.box.checked).map((x) => ({ ...x.file, ...rights })) });
              await reload("Imported. Publish to put them on air.");
            }),
          );
        }),
        found,
        form("JSON list", [["json", "Entries with title, url, duration, rights_status, rights_attested", { type: "textarea" }]], "Import",
          async (v) => { const r = await send("import_videos", { videos: JSON.parse(v.json) }); await reload(`Imported ${r.added}.`); }),
      ));
    }
    if (c.role !== "media_manager") {
      parts.push(
        button("Publish", async () => { await send("publish"); await reload("Published."); }),
        button("Check for gaps and overlaps", async () => {
          const r = await send("check_schedule");
          say([
            r.conflicts.length ? `Overlaps: ${r.conflicts.map((x) => `${x.blocks.join(" and ")} at ${x.at}`).join("; ")}.` : "No overlaps.",
            r.gaps.length ? `Gaps: ${r.gaps.map((x) => `${x.from} to ${x.to}`).join("; ")}.` : "No gaps.",
            ...r.notes,
          ].join(" "));
        }, true),
        el("details", {}, el("summary", {}, "Publish later, or go back to an earlier version"),
          form("Schedule a publish", [["publish_at", "When (your local time)", { type: "datetime-local" }]], "Schedule",
            async (v) => { await send("schedule_publish", { publish_at: new Date(v.publish_at).toISOString() }); await reload("Scheduled."); }),
          el("ul", {}, ...d.scheduled.map((job) => el("li", {}, `${new Date(job.publish_at * 1000).toLocaleString()} `,
            button("Cancel", async () => { await send("cancel_publish", { id: job.id }); await reload("Cancelled."); }, true)))),
          el("ul", {}, ...d.history.map((h, i) => el("li", {}, `Published ${new Date(h.published_at * 1000).toLocaleString()} `,
            i ? button("Restore", async () => { await send("rollback", { version: h.version }); await reload("Restored."); }, true) : el("em", {}, "latest")))),
        ),
      );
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
      parts.find((p) => p?.tagName === "FORM" && p.querySelector("[name=visibility]")).querySelector("select").value = c.visibility;
      const b = d.branding;
      const logo = el("input", { type: "file", accept: "image/png,image/jpeg,image/webp", ariaLabel: "Logo file" });
      logo.onchange = () => run(async () => {
        const bytes = new Uint8Array(await logo.files[0].arrayBuffer());
        await send("upload_logo", { data: btoa(Array.from(bytes, (x) => String.fromCharCode(x)).join("")) });
        await reload("Logo saved.");
      });
      const embed = `<iframe src="${watchUrl(c.watch_key)}" width="640" height="360" allow="autoplay; fullscreen" allowfullscreen></iframe>`;
      parts.push(
        el("details", {}, el("summary", {}, "Branding and channel details"),
          form("Channel details", [
            ["name", "Channel name", { value: b.name || c.name }],
            ["description", "Description", { type: "textarea", value: b.description, required: false }],
            ["programmer", "Programmer", { value: b.programmer || "", required: false }],
            ["editorial_statement", "Editorial philosophy", { type: "textarea", value: b.editorial_statement, required: false }],
            ["category", "Category", { value: b.category || "", required: false }],
            ["tags", "Tags (comma separated)", { value: (b.tags || []).join(", "), required: false }],
            ["accent", "Accent colour", { type: "color", value: "#4dd8e6" }],
            ["regions", "Available in (country codes, empty for everywhere)", { value: (b.regions || []).join(", "), required: false }],
            ["technical_requirements", "Playback requirements", { value: b.technical_requirements || "", required: false }],
          ], "Save", async (v) => { await send("update_channel", v); await start(); say("Saved."); }),
          el("label", {}, "Logo (PNG, JPEG or WebP, up to 175 KB)", logo),
        ),
        analyticsPanel(c),
        guidePanel(send, reload),
        el("details", {}, el("summary", {}, "Embed on your site"),
          el("p", {}, "Visibility rules still apply: a private channel only plays for signed-in, invited viewers."),
          el("code", {}, embed)),
        el("details", {}, el("summary", {}, "Delete channel"),
          form("Delete this channel", [["confirm_name", `Type "${c.name}" to confirm`]], "Delete",
            async (v) => { await send("delete_channel", v); await start(); say("Channel deleted."); })),
      );
    }
    detail.replaceChildren(...parts.filter(Boolean));
  };
  return el("div", {},
    el("h3", {}, c.name),
    c.review_note ? el("p", {}, `Reviewer note: ${c.review_note}`) : null,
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

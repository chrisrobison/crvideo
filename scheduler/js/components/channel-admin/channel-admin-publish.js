// channel-admin-publish.js -- catalog and publish dialogs for <cf-channel-admin>.

import { escapeHtml, toast } from "../../utils.js";
import { channelAdminApi } from "../../admin-api.js";
import { icon, thumbHtml } from "../ui-kit.js";

export function openCatalogDialog(dlg, channel, series, onSave) {
  if (!channel || !dlg) return;
  const selected = new Set(channel.series_refs.map((r) => r.series_id).filter(Boolean));
  const dangling = channel.series_refs.some((r) => r.series_id && !r.known);
  dlg.innerHTML = `
    <div class="dlg-head"><h2>Channel catalog — ${escapeHtml(channel.name)}</h2><button class="icon close" aria-label="Close">${icon("x", 17)}</button></div>
    <div class="dlg-body">
      <p class="hint-note">Series ticked here can be scheduled on this channel. Saving rewrites catalog.json's series list.</p>
      ${dangling ? `<p class="warn-note">One or more existing refs point at a series id that no longer exists on disk -- saving will drop it.</p>` : ""}
      <div class="search">${icon("search", 17)}<input class="cat-search" placeholder="Search all series…"></div>
      <div class="cat-list">${series.map((s) => `
        <label class="cat-item" data-t="${escapeHtml(s.title.toLowerCase())}"><input type="checkbox" value="${escapeHtml(s.id)}" ${selected.has(s.id) ? "checked" : ""}>${thumbHtml(s.thumbnail_url)}<span>${escapeHtml(s.title)} <span class="muted">· ${s.episode_count} ep</span></span></label>`).join("")}</div>
      <div class="actions-row" style="justify-content:flex-end"><button class="cancel">Cancel</button><button class="primary save-cat">Save catalog</button></div>
    </div>`;
  dlg.querySelector(".close").addEventListener("click", () => dlg.close());
  dlg.querySelector(".cancel").addEventListener("click", () => dlg.close());
  dlg.querySelector(".cat-search").addEventListener("input", (e) => {
    const q = e.target.value.trim().toLowerCase();
    dlg.querySelectorAll(".cat-item").forEach((i) => { i.style.display = !q || i.dataset.t.includes(q) ? "" : "none"; });
  });
  dlg.querySelector(".save-cat").addEventListener("click", async () => {
    const ids = [...dlg.querySelectorAll("input[type=checkbox]:checked")].map((i) => i.value);
    await onSave(ids);
    dlg.close();
  });
  dlg.showModal();
}

export function openPublishDialog(dlg, channel, hasDirty, defaultTz) {
  if (!channel || !dlg) return;
  dlg.innerHTML = `
    <div class="dlg-head"><h2>Preview &amp; publish — ${escapeHtml(channel.name)}</h2><button class="icon close" aria-label="Close">${icon("x", 17)}</button></div>
    <div class="dlg-body">
      ${hasDirty ? `<p class="warn-note">You have unsaved grid changes. Publishing compiles the <b>saved</b> programming — save first.</p>` : ""}
      ${!channel.has_programming ? `<p class="warn-note">This channel has no programming.json yet -- save at least one block first.</p>` : ""}
      <div class="pub-row">
        <label class="field">Days<div class="field-value"><input type="number" class="pub-days" min="1" max="365" value="14"></div></label>
        <label class="field">Window start<div class="field-value"><input type="date" class="pub-start"></div></label>
        <label class="field">Window timezone<div class="field-value"><input class="pub-tz" value="${escapeHtml(defaultTz || "UTC")}"></div></label>
      </div>
      <div class="actions-row"><button class="pub-preview-btn">${icon("eye", 15)} Preview (dry run)</button><button class="pub-run-btn primary">${icon("cloudUp", 15)} Publish for real</button></div>
      <pre class="output publish-output hidden"></pre>
    </div>`;
  dlg.querySelector(".close").addEventListener("click", () => dlg.close());
  const run = async (dryRun) => {
    if (!dryRun && !confirm(`Publish ${channel.name}? This overwrites its schedule.json.`)) return;
    const out = dlg.querySelector(".publish-output");
    out.classList.remove("hidden");
    out.textContent = "Running…";
    try {
      const opts = { dry_run: dryRun, days: Number(dlg.querySelector(".pub-days").value) || 14, window_timezone: dlg.querySelector(".pub-tz").value.trim() || "UTC" };
      const start = dlg.querySelector(".pub-start").value;
      if (start) opts.window_start = start;
      const result = await channelAdminApi.publish(channel.id, opts);
      out.textContent = `exit code: ${result.exitCode}\n\n${result.stdout}${result.stderr ? `\n--- stderr ---\n${result.stderr}` : ""}`;
      toast(result.exitCode === 0 ? (dryRun ? "Publish preview complete." : "Published.") : "Publish reported an error -- see output.", result.exitCode === 0 ? "good" : "danger");
    } catch (e) {
      out.textContent = e.message;
      toast(e.message, "danger");
    }
  };
  dlg.querySelector(".pub-preview-btn").addEventListener("click", () => run(true));
  dlg.querySelector(".pub-run-btn").addEventListener("click", () => run(false));
  dlg.showModal();
}

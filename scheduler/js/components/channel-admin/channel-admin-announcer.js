// channel-admin-announcer.js -- continuity announcer dialog HTML, config reading,
// and event wiring for <cf-channel-admin>.

import { escapeHtml, toast, appMediaUrl } from "../../utils.js";
import { announcerAdminApi } from "../../admin-api.js";
import { icon } from "../ui-kit.js";
import { cssEscape } from "./channel-admin-blocks.js";

export const ANNOUNCEMENT_TYPES = ["coming_up_next", "now_showing", "still_ahead", "channel_id", "lineup_preview", "return_from_break"];
export const SUPPRESS_MODES = ["short", "suppress", "normal"];
export const WRITER_PROVIDERS = ["claude-cli", "template", "mock"];

export const DEFAULT_ANNOUNCER_CONFIG = {
  enabled: false,
  voice: "af_heart",
  speed: 1.0,
  language: "en-us",
  style: "Clear, friendly broadcast announcer",
  tone: "Neutral, warm, professional",
  targetDuration: 12,
  types: ["coming_up_next"],
  consecutiveSameSeries: "short",
  writer: { provider: "claude-cli", model: "sonnet" },
  tts: { provider: "kokoro-http", endpoint: "http://127.0.0.1:8178" },
};

export function announcerRowHtml(entry) {
  const statusPill = entry.status === "ready" ? "" : " muted";
  return `
    <div class="an-row" data-transition="${escapeHtml(entry.transitionId || "")}" data-hash="${escapeHtml(entry.scriptHash || "")}">
      <div class="an-row-top">
        <span class="pill${statusPill}">${escapeHtml(entry.type || "")}</span>
        <span class="muted">${escapeHtml(entry.transitionId || "")}</span>
        <span class="muted">${entry.duration ? `${Number(entry.duration).toFixed(1)}s` : ""}</span>
        <span class="muted">${escapeHtml(entry.status || "unknown")}</span>
        <span class="spacer"></span>
        <button class="an-edit-btn ghost" data-hash="${escapeHtml(entry.scriptHash || "")}">Edit</button>
        <button class="an-regen-btn ghost" data-transition="${escapeHtml(entry.transitionId || "")}">Regenerate</button>
      </div>
      <div class="an-row-text">${escapeHtml(entry.text || "")}</div>
      ${entry.audio ? `<audio controls preload="none" src="${escapeHtml(appMediaUrl(entry.audio))}"></audio>` : `<span class="muted">No audio yet.</span>`}
    </div>
  `;
}

export function announcerSectionHtml(channelId, announcer) {
  const hasJson = !!announcer?.hasAnnouncerJson;
  const cfg = { ...DEFAULT_ANNOUNCER_CONFIG, ...(announcer?.config || {}) };
  const writer = { ...DEFAULT_ANNOUNCER_CONFIG.writer, ...(cfg.writer || {}) };
  const types = Array.isArray(cfg.types) && cfg.types.length ? cfg.types : DEFAULT_ANNOUNCER_CONFIG.types;
  const announcements = Array.isArray(announcer?.announcements) ? announcer.announcements : [];
  const queue = announcer?.queue || { pending: 0, running: 0, done: 0, error: 0 };
  const queueBusy = queue.pending > 0 || queue.running > 0;

  return `
    <section class="announcer-section" data-channel="${escapeHtml(channelId)}">
      <h2>Continuity announcer</h2>
      ${!hasJson ? `<p class="hint-note">Not configured yet for this channel -- nothing is generated until you save a config below (the single opt-in gate).</p>` : ""}
      <div class="block-grid">
        <label class="field"><div class="field-value"><label class="loop-label"><input type="checkbox" class="an-enabled" ${cfg.enabled ? "checked" : ""}> Enabled</label></div></label>
        <label class="field">Voice<div class="field-value"><input class="an-voice" value="${escapeHtml(cfg.voice)}" list="an-voices-${escapeHtml(channelId)}"><datalist id="an-voices-${escapeHtml(channelId)}"></datalist></div></label>
        <label class="field">Speed<div class="field-value"><input class="an-speed" type="number" step="0.1" min="0.5" max="2.0" value="${cfg.speed}"></div></label>
        <label class="field">Language<div class="field-value"><input class="an-language" value="${escapeHtml(cfg.language)}"></div></label>
        <label class="field">Target duration (s)<div class="field-value"><input class="an-duration" type="number" min="5" max="60" value="${cfg.targetDuration}"></div></label>
        <label class="field">Consecutive same-series<div class="field-value"><select class="an-suppress">
          ${SUPPRESS_MODES.map((m) => `<option value="${m}" ${m === cfg.consecutiveSameSeries ? "selected" : ""}>${m}</option>`).join("")}
        </select></div></label>
        <label class="field">Writer provider<div class="field-value"><select class="an-writer-provider">
          ${WRITER_PROVIDERS.map((p) => `<option value="${p}" ${p === writer.provider ? "selected" : ""}>${p}</option>`).join("")}
        </select></div></label>
        <label class="field">Writer model<div class="field-value"><input class="an-writer-model" value="${escapeHtml(writer.model || "")}"></div></label>
      </div>
      <label class="field">Style<div class="field-value"><input class="an-style" value="${escapeHtml(cfg.style)}"></div></label>
      <label class="field">Tone<div class="field-value"><input class="an-tone" value="${escapeHtml(cfg.tone)}"></div></label>
      <div class="field">Announcement types<div class="field-value">
        <div class="series-checklist">
          ${ANNOUNCEMENT_TYPES.map((t) => `
            <label class="series-check"><input type="checkbox" class="an-type-input" value="${t}" ${types.includes(t) ? "checked" : ""}> ${t}</label>
          `).join("")}
        </div>
      </div></div>
      <div class="row an-toolbar" style="gap:8px; flex-wrap:wrap; align-items:center;">
        <button class="an-voices-btn ghost">Load voices from Kokoro</button>
        <button class="an-preview-btn ghost">Preview voice</button>
        <button class="an-save-btn primary">Save announcer config</button>
        <button class="an-generate-btn" ${hasJson ? "" : "disabled"}>Generate missing (queue)</button>
        <span class="pill ${queueBusy ? "" : "muted"}">queue: ${queue.pending} pending · ${queue.running} running · ${queue.error} error</span>
      </div>
      <audio class="an-preview-audio" controls hidden></audio>
      <pre class="an-output hidden"></pre>

      <h2 style="margin-top:16px;">Announcements (${announcements.length})</h2>
      <div class="an-list">
        ${announcements.map(announcerRowHtml).join("") || `<span class="muted">No announcements generated yet.</span>`}
      </div>
    </section>
  `;
}

export function readAnnouncerConfig(section) {
  const q = (sel) => section.querySelector(sel);
  const types = Array.from(section.querySelectorAll(".an-type-input:checked")).map((i) => i.value);
  return {
    enabled: q(".an-enabled").checked,
    voice: q(".an-voice").value.trim(),
    speed: Number(q(".an-speed").value) || 1.0,
    language: q(".an-language").value.trim(),
    style: q(".an-style").value,
    tone: q(".an-tone").value,
    targetDuration: Number(q(".an-duration").value) || 12,
    types,
    consecutiveSameSeries: q(".an-suppress").value,
    writer: { provider: q(".an-writer-provider").value, model: q(".an-writer-model").value.trim() || "sonnet" },
    // Deliberately no `tts` key here -- it's a deployment-level setting
    // (which Kokoro server/provider), not edited from this UI; omitting
    // it tells server/announcer-admin.php to leave whatever this
    // channel's announcer.json already has for it completely untouched.
  };
}

export function wireAnnouncerSection(section, c, reloadAnnouncer) {
  const channelId = c.id;
  const output = section.querySelector(".an-output");
  const showOutput = (text) => {
    output.classList.remove("hidden");
    output.textContent = text;
  };

  section.querySelector(".an-save-btn").addEventListener("click", async () => {
    try {
      const config = readAnnouncerConfig(section);
      await announcerAdminApi.saveConfig(channelId, config);
      toast(`Saved continuity announcer config for ${channelId}.`, "good");
      reloadAnnouncer();
    } catch (e) {
      toast(e.message, "danger");
    }
  });

  section.querySelector(".an-voices-btn").addEventListener("click", async () => {
    try {
      const { voices, error } = await announcerAdminApi.voices(channelId);
      const datalist = section.querySelector(`#an-voices-${cssEscape(channelId)}`) || section.querySelector("datalist");
      datalist.innerHTML = voices.map((v) => `<option value="${escapeHtml(v)}"></option>`).join("");
      if (voices.length) toast(`Loaded ${voices.length} voice(s) from Kokoro.`, "good");
      else toast(error ? `Could not reach Kokoro: ${error}` : "Kokoro reported no voices.", "danger");
    } catch (e) {
      toast(e.message, "danger");
    }
  });

  section.querySelector(".an-preview-btn").addEventListener("click", async () => {
    const voice = section.querySelector(".an-voice").value.trim();
    if (!voice) { toast("Enter a voice first.", "danger"); return; }
    try {
      const { url } = await announcerAdminApi.previewVoice(channelId, voice);
      const audio = section.querySelector(".an-preview-audio");
      audio.hidden = false;
      audio.src = appMediaUrl(url);
      audio.play?.().catch(() => { /* autoplay refused -- the visible controls still let the editor hit play */ });
    } catch (e) {
      toast(e.message, "danger");
    }
  });

  section.querySelector(".an-generate-btn").addEventListener("click", async () => {
    showOutput("Enqueuing…");
    try {
      const result = await announcerAdminApi.generateQueue(channelId);
      showOutput(`exit code: ${result.exitCode}\n\n${result.stdout}${result.stderr ? `\n--- stderr ---\n${result.stderr}` : ""}`);
      toast("Missing announcements enqueued -- run announce-worker.php to process them.", "good");
    } catch (e) {
      showOutput(e.message);
      toast(e.message, "danger");
    }
  });

  section.querySelectorAll(".an-regen-btn").forEach((btn) => {
    btn.addEventListener("click", async () => {
      const transitionId = btn.dataset.transition;
      if (!transitionId) return;
      showOutput(`Regenerating ${transitionId}…`);
      btn.disabled = true;
      try {
        const result = await announcerAdminApi.regenerate(channelId, transitionId, { force: true });
        showOutput(`exit code: ${result.exitCode}\n\n${result.stdout}${result.stderr ? `\n--- stderr ---\n${result.stderr}` : ""}`);
        toast(result.exitCode === 0 ? `Regenerated ${transitionId}.` : `Regeneration reported an error for ${transitionId}.`, result.exitCode === 0 ? "good" : "danger");
        reloadAnnouncer();
      } catch (e) {
        showOutput(e.message);
        toast(e.message, "danger");
      } finally {
        btn.disabled = false;
      }
    });
  });

  section.querySelectorAll(".an-edit-btn").forEach((btn) => {
    btn.addEventListener("click", () => {
      const row = btn.closest(".an-row");
      const textEl = row.querySelector(".an-row-text");
      const hash = btn.dataset.hash;
      if (!hash) { toast("This entry has no script hash to approve against.", "danger"); return; }
      if (row.querySelector(".an-edit-save")) return; // already editing
      const original = textEl.textContent;
      textEl.innerHTML = `<textarea class="an-edit-input">${escapeHtml(original)}</textarea>`;
      btn.textContent = "Cancel";
      const saveBtn = document.createElement("button");
      saveBtn.className = "an-edit-save ghost";
      saveBtn.textContent = "Approve";
      btn.after(saveBtn);

      const cancel = () => {
        textEl.textContent = original;
        btn.textContent = "Edit";
        saveBtn.remove();
        btn.removeEventListener("click", cancelHandler);
      };
      const cancelHandler = () => cancel();
      btn.addEventListener("click", cancelHandler, { once: true });

      saveBtn.addEventListener("click", async () => {
        const text = row.querySelector(".an-edit-input").value.trim();
        if (!text) { toast("Text cannot be empty.", "danger"); return; }
        try {
          await announcerAdminApi.approveScript(channelId, hash, text);
          toast("Approved -- this wording will not be overwritten by routine regeneration.", "good");
          reloadAnnouncer();
        } catch (e) {
          toast(e.message, "danger");
        }
      });
    });
  });
}

export function renderAnnouncerDialog(dlg, channel, announcerMap, announcerError, reloadAnnouncer) {
  if (!dlg || !channel) return;
  dlg.innerHTML = `
    <div class="dlg-head"><h2>Continuity announcer — ${escapeHtml(channel.name)}</h2><button class="icon close" aria-label="Close">${icon("x", 17)}</button></div>
    <div class="dlg-body">${announcerError && !announcerMap.has(channel.id) ? `<div class="error">Could not load continuity announcer data: ${escapeHtml(announcerError)}</div>` : announcerSectionHtml(channel.id, announcerMap.get(channel.id))}</div>`;
  dlg.querySelector(".close").addEventListener("click", () => dlg.close());
  const section = dlg.querySelector(".announcer-section");
  if (section) wireAnnouncerSection(section, channel, reloadAnnouncer);
}

// Registers the persistent shell and lazy-loads each top-level view on demand.
// Plain ES modules — no bundler, no build step.
import "./components/cf-header.js";
import { STUDIO_ORG } from "./admin-api.js";
import { viewState } from "./view.js";
import { TOPICS, subscribe } from "../../js/bus.js";

const VIEW_IMPORTS = {
  "legacy-schedule": () => Promise.all([
    import("./store.js"),
    import("./components/cf-toggle.js"),
    import("./components/cf-stat-card.js"),
    import("./components/cf-stat-bar.js"),
    import("./components/cf-media-item.js"),
    import("./components/cf-media-library.js"),
    import("./components/cf-timeline.js"),
    import("./components/cf-rundown.js"),
    import("./components/cf-details-panel.js"),
    import("./components/cf-program-monitor.js"),
    import("./components/cf-drive-folder-picker.js"),
  ]),
  schedule: () => import("./components/cf-broadcast-schedule.js"),
  series: () => import("./components/cf-series-admin.js"),
  programming: () => import("./components/cf-channel-admin.js"),
  bumps: () => import("./components/bump-studio/cf-bump-studio.js"),
  explorer: () => import("./components/explorer/cf-explorer.js"),
};

const loadedViews = new Map();
function ensureViewLoaded(view) {
  const loader = VIEW_IMPORTS[view];
  if (!loader || loadedViews.has(view)) return;
  const p = loader().catch((err) => {
    loadedViews.delete(view);
    console.error(`Failed to load view "${view}":`, err);
  });
  loadedViews.set(view, p);
}

// Toggles which top-level view section is visible (see view.js). Adds
// [data-view] containers around the SCHEDULE markup and the admin views, and
// shows exactly one.
function applyView() {
  const current = viewState.current;
  ensureViewLoaded(current);
  document.querySelectorAll("[data-view]").forEach((el) => {
    el.hidden = el.dataset.view !== current;
  });
  // The Guide view embeds the live viewer guide, whose player streams video:
  // load it only while that tab is showing and blank it on leaving so nothing
  // keeps playing (or polling) in the background.
  const frame = document.getElementById("guideFrame");
  if (frame) {
    const baseSrc = frame.dataset.src;
    const guideSrc = STUDIO_ORG ? `${baseSrc}${baseSrc.includes("?") ? "&" : "?"}org=${encodeURIComponent(STUDIO_ORG)}` : baseSrc;
    const want = current === "guide" ? guideSrc : "about:blank";
    if (frame.getAttribute("src") !== want) frame.setAttribute("src", want);
  }
}
subscribe(TOPICS.APP_VIEW_STATE, applyView);
applyView();

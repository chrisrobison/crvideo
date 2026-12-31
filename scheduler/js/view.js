// Tiny top-level view switcher. Lets cf-header's nav tabs (and anything else
// on the page, e.g. Bump Studio's "set up the announcer" link) swap which
// section of scheduler/index.html is visible, with no router/framework.
// "schedule" is the Broadcast Schedule (resolved schedule.json, preview and
// publish); "guide" is the viewer-facing channel guide (channels/index.html)
// embedded as viewers see it; "legacy-schedule" is the original Drive/live-playlist scheduler,
// kept reachable from the header's tools menu; "series", "programming" and
// "bumps" are admin views; "explorer" is the read-only CURTV Explorer.
// Switching only toggles [hidden]; nothing is unmounted, so scheduler state and
// subscriptions are undisturbed.
//
// The current view is mirrored into the URL as `?view=<name>` so deep links
// work and the browser's Back/Forward buttons move between views (for
// example Explorer -> Bump Studio -> Back). The "explorer" view's own query
// parameters (channel, series, ...) belong to explorer-store.js; when this
// module switches TO explorer it keeps whatever Explorer parameters are
// already in the URL.
//
// Bus contract (docs/bus-topics.md):
//   app.view.open  (command) {view}  -> setView(view)
//   app.view.state (state, retained) {view} published on every change

import { TOPICS, publishState, subscribe } from "../../js/bus.js";

export const VIEWS = ["schedule", "guide", "legacy-schedule", "series", "programming", "bumps", "explorer"];

const hasWindow = typeof window !== "undefined" && typeof history !== "undefined";

function defaultViewForOrg(org) {
  return /^[0-9a-f]{32}$/.test(org || "") ? "programming" : "schedule";
}

/** The view named by a query string, defaulting to "programming" in Studio (?org=) mode or "schedule" otherwise. */
export function viewFromSearch(search) {
  const p = new URLSearchParams(String(search || "").replace(/^\?/, ""));
  const v = p.get("view");
  return VIEWS.includes(v) ? v : defaultViewForOrg(p.get("org"));
}

/** The URL (path + query + hash) that represents `view`, derived from `href`. */
export function urlForView(view, href) {
  const u = new URL(href, "http://x.invalid/");
  const org = u.searchParams.get("org"); // a broadcaster's Studio stays scoped across views
  if (view === defaultViewForOrg(org)) u.search = "";
  else if (view === "explorer" && viewFromSearch(u.search) === "explorer") { /* keep Explorer's own params */ }
  else u.search = `?view=${view}`;
  if (org && !u.searchParams.has("org")) u.searchParams.set("org", org);
  return u.pathname + u.search + u.hash;
}

class ViewState {
  constructor() {
    this.current = hasWindow ? viewFromSearch(location.search) : "schedule";
    publishState(TOPICS.APP_VIEW_STATE, { view: this.current });
    subscribe(TOPICS.APP_VIEW_OPEN, ({ data }) => this.setView(data?.view));
    if (hasWindow) {
      // Back/Forward: the URL is the source of truth for which view is shown.
      window.addEventListener("popstate", () => {
        const view = viewFromSearch(location.search);
        if (view === this.current) return;
        this.current = view;
        publishState(TOPICS.APP_VIEW_STATE, { view });
      });
    }
  }

  setView(view) {
    if (!VIEWS.includes(view) || view === this.current) return;
    this.current = view;
    if (hasWindow) {
      try { history.pushState({ view }, "", urlForView(view, location.href)); } catch { /* sandboxed/file: keep working without history */ }
    }
    publishState(TOPICS.APP_VIEW_STATE, { view });
  }
}

export const viewState = new ViewState();

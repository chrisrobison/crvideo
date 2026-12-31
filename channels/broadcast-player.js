// channels/broadcast-player.js -- clock-driven broadcast playback engine.

import { now } from "./clock.js";
import { locate, airings, nextProgram } from "./timeline.js";
import { findAnnouncementAudio } from "./channel-store.js";
import {
  Html5PlayerAdapter, YouTubePlayerAdapter, ContinuityRenderer, BumpRenderer,
  computeBackoffMs, computeDriftCorrection, locateActiveBump,
} from "./player-adapters.js";
import { FillerRenderer } from "./filler.js";

const DRIFT_TOLERANCE = 3; // seconds off the live point before re-seeking
const DRIFT_CHECK_MS = 5000;
const MAX_RETRIES_PER_PROGRAM = 5;

export class BroadcastPlayer {
  constructor(video, { youtubeContainer = null, continuityContainer = null, bumpContainer = null, fillerContainer = null, onAiring = () => {}, onState = () => {} } = {}) {
    Object.assign(this, { video, youtubeContainer, continuityContainer, bumpContainer, fillerContainer, onAiring, onState });
    this.timeline = null;
    this.airing = null;
    this.state = null;
    this.activeProvider = null;
    this.activeAdapter = null;
    this.channelMeta = null;
    this.muted = true;
    this.failures = 0;
    this.retryAt = 0;
    this.retriesExhausted = false;
    this.lastDriftCheck = 0;
    this.activeBump = null;
    this.timer = 0;

    // Guard adapter callbacks so an outgoing/paused adapter or one hidden behind
    // a bump can never clobber the active channel state or schedule retries.
    const makeHandlers = (kind) => ({
      onStateChange: (state) => {
        if (this.activeAdapter !== this.adapters[kind] || this.activeBump) return;
        if (state === "playing") { this.failures = 0; this.retriesExhausted = false; }
        this.setState(state === "ended" ? "slate" : state);
      },
      onError: (err) => {
        if (this.activeAdapter !== this.adapters[kind] || this.activeBump) return;
        this.fail(err);
      },
    });
    this.adapters = {
      html5: new Html5PlayerAdapter(video, makeHandlers("html5")),
      youtube: youtubeContainer ? new YouTubePlayerAdapter(youtubeContainer, makeHandlers("youtube")) : null,
    };
    this.continuityRenderer = continuityContainer ? new ContinuityRenderer(continuityContainer) : null;
    this.bumpRenderer = bumpContainer ? new BumpRenderer(bumpContainer) : null;
    this.fillerRenderer = fillerContainer ? new FillerRenderer(fillerContainer) : null;

    this.tick = this.tick.bind(this);
  }

  /** `channelMeta` (name, logo, theme...) is handed to the continuity card. */
  setTimeline(timeline, channelMeta = null) {
    if (this.activeBump) {
      this.activeBump = null;
      this.bumpRenderer?.hide();
    }
    this.continuityRenderer?.hide();
    if (this.activeAdapter) {
      this.activeAdapter.pause();
      this.activeAdapter = null;
      this.activeProvider = null;
    }
    this.failures = 0;
    this.retriesExhausted = false;
    this.retryAt = 0;
    this.timeline = timeline;
    this.channelMeta = channelMeta;
    this.airing = null;
    this.tick();
  }

  start() {
    clearInterval(this.timer);
    this.timer = setInterval(this.tick, 500);
    this.tick();
  }

  /** Pause playback and stop polling without destroying adapters. */
  stop() {
    clearInterval(this.timer);
    this.timer = 0;
    this.activeAdapter?.pause();
    this.bumpRenderer?.hide();
    this.continuityRenderer?.hide();
    this.fillerRenderer?.hide();
  }

  /** Call from a user gesture if state is "blocked". */
  resume() {
    if (this.state === "blocked") this.setState("loading");
    this.activeAdapter?.play();
  }

  /** Mute/unmute, preserved across program and provider transitions where permitted. */
  setMuted(muted) {
    this.muted = muted;
    this.activeAdapter?.setMuted(muted);
    this.continuityRenderer?.setMuted(muted);
    this.bumpRenderer?.setMuted(muted);
    this.fillerRenderer?.setMuted(muted);
  }

  /** Patches fields onto the current channelMeta in place without interrupting playback. */
  updateChannelMeta(patch) {
    this.channelMeta = { ...(this.channelMeta || {}), ...patch };
  }

  isMuted() {
    return this.activeAdapter ? this.activeAdapter.isMuted() : this.muted;
  }

  setState(state) {
    if (state === this.state) return;
    this.state = state;
    this._syncFiller();
    this.onState(state, this.airing);
  }

  _syncFiller() {
    const state = this.state;
    const retrying = (state === "loading" || state === "buffering") && this.failures > 0 && !this.retriesExhausted;
    const quiet = state === "continuity";
    const wanted = state === "slate" || state === "error" || retrying || quiet;
    const filler = this.fillerRenderer;
    if (!filler) return;
    const channelId = this.channelMeta?.id ?? "";
    if (!wanted) {
      if (filler.visible) filler.hide();
    } else if (!filler.visible || filler.quiet !== quiet || filler.channelId !== channelId) {
      filler.show(channelId, now, this.muted, { quiet });
    }
  }

  tick() {
    if (!this.timeline) return;

    const t = now();
    const bumpWindow = this.bumpRenderer ? locateActiveBump(this.channelMeta?.bumpSchedule, t) : null;
    if (bumpWindow) {
      if (!this.activeBump || this.activeBump.startsAt !== bumpWindow.startsAt || this.activeBump.bumpId !== bumpWindow.bumpId) {
        this._enterBump(bumpWindow, t);
      }
      return;
    }
    if (this.activeBump) this._exitBump(t);

    const loc = locate(this.timeline, t);
    if (!this.airing || Math.abs(loc.startsAt - this.airing.startsAt) > 0.001) {
      this.switchTo(loc);
      return;
    }
    if (!this.airing.playable) return;
    if (this.state === "error") {
      if (!this.retriesExhausted && Date.now() >= this.retryAt) this.load();
      return;
    }
    if (this.state !== "blocked" && this.state !== "loading") {
      if (this.airing.provider !== "live" && Date.now() - this.lastDriftCheck >= DRIFT_CHECK_MS) {
        this.lastDriftCheck = Date.now();
        const target = computeDriftCorrection(
          this.activeAdapter?.getCurrentTime(), t - this.airing.startsAt, DRIFT_TOLERANCE, this.activeAdapter?.getDuration(),
        );
        if (target !== null) this.activeAdapter.seek(target);
      }
    }
  }

  _enterBump(window, t = now()) {
    const definition = this.channelMeta?.bumpDefinitions?.[window.bumpId];
    if (!definition) return;
    this.activeBump = window;
    if (this.activeAdapter) this.activeAdapter.pause();
    this.video.hidden = true;
    if (this.youtubeContainer) this.youtubeContainer.hidden = true;
    this.continuityRenderer?.hide();
    const upcoming = airings(this.timeline, t, t + 12 * 3600)
      .filter((a) => a.playable && a.startsAt > t)
      .slice(0, 6)
      .map((a) => ({ title: a.title, startsAt: a.startsAt }));
    this.bumpRenderer.show(definition, upcoming, this.channelMeta, now, this.muted, t - window.startsAt);
    this.setState("bump");
  }

  _exitBump(t = now()) {
    this.activeBump = null;
    this.bumpRenderer?.hide();
    const loc = locate(this.timeline, t);
    if (!this.activeAdapter || !this.airing || Math.abs(loc.startsAt - this.airing.startsAt) > 0.001 || this.state === "error") {
      this.airing = null;
      return;
    }
    this.video.hidden = this.activeProvider !== "html5";
    if (this.youtubeContainer) this.youtubeContainer.hidden = this.activeProvider !== "youtube";
    this.activeAdapter.play();
    if (this.airing.provider !== "live") this.activeAdapter.seek(Math.max(0, t - this.airing.startsAt));
    this.lastDriftCheck = 0;
  }

  switchTo(airing) {
    this.airing = airing;
    this.failures = 0;
    this.retriesExhausted = false;
    this.onAiring(airing);

    if (airing.type === "continuity" && this.continuityRenderer) {
      if (this.activeAdapter) this.activeAdapter.pause();
      this.activeProvider = null;
      this.activeAdapter = null;
      this.video.hidden = true;
      if (this.youtubeContainer) this.youtubeContainer.hidden = true;
      const next = nextProgram(this.timeline, airing.startsAt);
      const audioUrl = findAnnouncementAudio(this.channelMeta?.announcements, airing);
      this.continuityRenderer.show(
        this.channelMeta,
        next ? { title: next.title, description: next.description, thumbnailUrl: next.thumbnailUrl, startsAt: next.startsAt } : null,
        now,
        { startsAt: airing.startsAt, endsAt: airing.endsAt },
        airing.template,
        this.channelMeta?.bumperTheme ?? null,
        audioUrl,
        !!this.fillerRenderer,
      );
      this.continuityRenderer.setMuted(this.muted);
      this.setState("continuity");
      return;
    }
    this.continuityRenderer?.hide();

    // Only select an adapter for known playable providers; unknown providers fall back to slate.
    const adapter = !airing.playable || airing.provider === "external" ? null
      : airing.provider === "youtube" ? this.adapters.youtube
      : (airing.provider === "html5" || airing.provider === "live") ? this.adapters.html5
      : null;
    if (this.activeAdapter && this.activeAdapter !== adapter) this.activeAdapter.pause();

    if (adapter) {
      this.activeProvider = airing.provider === "youtube" ? "youtube" : "html5";
      this.activeAdapter = adapter;
      this.video.hidden = this.activeProvider !== "html5";
      if (this.youtubeContainer) this.youtubeContainer.hidden = this.activeProvider !== "youtube";
      this.activeAdapter.setMuted(this.muted);
      this.load();
    } else {
      this.activeAdapter?.pause();
      this.activeProvider = null;
      this.activeAdapter = null;
      this.video.hidden = true;
      if (this.youtubeContainer) this.youtubeContainer.hidden = true;
      this.setState("slate");
    }
  }

  destroy() {
    clearInterval(this.timer);
    this.timer = 0;
    this.adapters.html5.destroy();
    this.adapters.youtube?.destroy();
    this.continuityRenderer?.destroy();
    this.bumpRenderer?.destroy();
    this.fillerRenderer?.destroy();
  }

  load() {
    this.setState("loading");
    this.lastDriftCheck = Date.now();
    const offset = this.airing.provider === "live" ? 0 : now() - this.airing.startsAt;
    const source = this.activeProvider === "youtube" ? this.airing.videoId : this.airing.mediaUrl;
    this.activeAdapter.load(source, Math.max(0, offset));
  }

  fail(err) {
    this.failures++;
    if (err?.fatal || this.failures > MAX_RETRIES_PER_PROGRAM) {
      this.retriesExhausted = true;
    } else {
      this.retryAt = Date.now() + computeBackoffMs(this.failures);
    }
    this.setState("error");
  }
}

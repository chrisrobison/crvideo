// Attaches a media URL to a <video>: natively where the browser can, otherwise
// through hls.js / dash.js, fetched only when first needed.
const VENDOR = new URL("vendor/", import.meta.url);

const scripts = new Map();
function script(file) {
  if (!scripts.has(file)) {
    scripts.set(file, new Promise((resolve, reject) => {
      const el = document.createElement("script");
      el.src = new URL(file, VENDOR).href;
      el.onload = resolve;
      el.onerror = () => { scripts.delete(file); reject(new Error(`could not load ${file}`)); };
      document.head.append(el);
    }));
  }
  return scripts.get(file);
}

/** "hls" | "dash" | "file", from the URL path. */
export function streamFormat(url) {
  const path = String(url || "").split(/[?#]/)[0].toLowerCase();
  if (path.endsWith(".m3u8")) return "hls";
  return path.endsWith(".mpd") ? "dash" : "file";
}

/** @returns {() => void} detaches; safe to call before the library has loaded */
export function attachMedia(video, url, onFailure = () => {}) {
  const format = streamFormat(url);
  let cancelled = false;
  let engine = null;
  if (format === "file" || (format === "hls" && video.canPlayType?.("application/vnd.apple.mpegurl"))) {
    video.src = url;
    video.load();
  } else if (format === "hls") {
    video.removeAttribute("src");
    script("hls.light.min.js").then(() => {
      if (cancelled) return;
      if (!globalThis.Hls?.isSupported()) throw new Error("HLS is not supported here");
      engine = new globalThis.Hls();
      engine.on(globalThis.Hls.Events.ERROR, (_e, data) => { if (!cancelled && data.fatal) onFailure(data.details); });
      engine.loadSource(url);
      engine.attachMedia(video);
    }).catch((e) => { if (!cancelled) onFailure(e.message); });
  } else {
    video.removeAttribute("src");
    script("dash.mediaplayer.min.js").then(() => {
      if (cancelled) return;
      engine = globalThis.dashjs.MediaPlayer().create();
      engine.on(globalThis.dashjs.MediaPlayer.events.ERROR, () => { if (!cancelled) onFailure("DASH playback error"); });
      engine.initialize(video, url, true);
    }).catch((e) => { if (!cancelled) onFailure(e.message); });
  }
  return () => {
    cancelled = true;
    engine?.destroy?.(); // both libraries name it destroy()
    engine = null;
  };
}

// channels/clock.js -- drift-corrected broadcast clock shared across guide, player, and viewer.

let clockSkewMs = 0;

/** Correct for a viewer whose computer clock is wrong, using the server's
 *  Date header. It only has 1 s resolution, so small skews are left alone. */
export async function syncClock(url = new URL("channels.php", new URL("./", import.meta.url))) {
  try {
    const sent = Date.now();
    const r = await fetch(url, { method: "HEAD", cache: "no-store" });
    const received = Date.now();
    const server = Date.parse(r.headers.get("Date") || "");
    if (!Number.isFinite(server)) return;
    const skew = server + 500 - (sent + received) / 2;
    if (Math.abs(skew) > 2000) clockSkewMs = skew;
  } catch { /* keep the local clock */ }
}

/** Broadcast time, in seconds since the Unix epoch. */
export const now = () => (Date.now() + clockSkewMs) / 1000;

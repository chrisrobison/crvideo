// Aggregate viewing counts (see server/app/Metrics.php). No cookie: a random id
// kept for this tab only. Sending never affects playback.
const URL_ = new URL("../api/metrics.php", import.meta.url);

function sessionId() {
  try {
    let id = sessionStorage.getItem("curtv:session");
    if (!id) {
      id = [...crypto.getRandomValues(new Uint8Array(16))].map((b) => b.toString(16).padStart(2, "0")).join("");
      sessionStorage.setItem("curtv:session", id);
    }
    return id;
  } catch {
    return null;
  }
}

export function report(event, channel, program = null) {
  const session = typeof window === "undefined" ? null : sessionId();
  if (!session || !channel) return;
  try {
    fetch(URL_, { method: "POST", keepalive: true, body: JSON.stringify({ event, channel, session, program: program ?? undefined }) }).catch(() => {});
  } catch { /* counting is optional */ }
}

/** Call once a second with what the player is doing. */
export function meter(send = report) {
  let channel = null, seconds = 0, failed = false;
  return (id, state, title) => {
    if (id !== channel) {
      channel = id; seconds = 0; failed = false;
      if (id) send("tune", id, title);
    }
    if (state === "playing" && ++seconds >= 60) { seconds = 0; send("beat", id, title); }
    if (state === "error" && !failed) send("error", id, title);
    failed = state === "error";
  };
}

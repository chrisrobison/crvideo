// Tiny DOM helpers for the account-era pages. Text only: nothing here parses HTML.
export function el(tag, props = {}, ...children) {
  const node = Object.assign(document.createElement(tag), props);
  node.append(...children.filter((c) => c != null && c !== false));
  return node;
}

export function statusLine() {
  const node = document.getElementById("status");
  const say = (text) => { node.textContent = text; };
  const run = async (fn) => {
    say("");
    try { await fn(); } catch (err) { say(err.message); }
  };
  return { say, run };
}

/** JSON API calls with the session's CSRF token. */
export function api(sessionUrl) {
  let csrf = null;
  async function request(url, payload) {
    if (payload && csrf === null) await request(sessionUrl);
    const r = await fetch(url, payload
      ? { method: "POST", headers: { "Content-Type": "application/json", "X-CSRF-Token": csrf ?? "" }, body: JSON.stringify(payload) }
      : { cache: "no-store" });
    const body = await r.json().catch(() => null);
    if (!r.ok || !body) throw new Error(body?.error || `Request failed (HTTP ${r.status})`);
    if (body.csrf) csrf = body.csrf;
    return body;
  }
  return request;
}

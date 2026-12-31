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

/** JSON API calls with the session's CSRF token (single-flight fetch + 1 retry on 403 CSRF). */
export function api(sessionUrl) {
  let csrf = null;
  let csrfPromise = null;
  async function ensureCsrf() {
    if (!csrfPromise) {
      csrfPromise = (async () => {
        const r = await fetch(sessionUrl, { cache: "no-store" });
        const body = await r.json().catch(() => null);
        if (!r.ok || !body || body.ok === false) {
          throw new Error(body?.error || `Request failed (HTTP ${r.status})`);
        }
        if (body.csrf) csrf = body.csrf;
        return csrf;
      })().finally(() => { csrfPromise = null; });
    }
    return csrfPromise;
  }
  async function request(url, payload, retried = false) {
    if (payload && csrf === null) await ensureCsrf();
    const r = await fetch(url, payload
      ? { method: "POST", headers: { "Content-Type": "application/json", "X-CSRF-Token": csrf ?? "" }, body: JSON.stringify(payload) }
      : { cache: "no-store" });
    const body = await r.json().catch(() => null);
    if (payload && r.status === 403 && !retried && /csrf|token/i.test(body?.error || "")) {
      csrf = null;
      await ensureCsrf();
      return request(url, payload, true);
    }
    if (!r.ok || !body || body.ok === false) throw new Error(body?.error || `Request failed (HTTP ${r.status})`);
    if (body.csrf) csrf = body.csrf;
    return body;
  }
  return request;
}

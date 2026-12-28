import test from "node:test";
import assert from "node:assert/strict";
import { loadChannel } from "../broadcast.js";

const schedule = { blocks: [{ duration: 60, items: [{ type: "video", id: "a", start: 0, duration: 60, title: "A", media_url: "https://example.test/a.mp4" }] }] };

async function load(id) {
  const requested = [];
  const original = globalThis.fetch;
  globalThis.fetch = async (url) => {
    requested.push(new URL(url).pathname);
    return { ok: true, json: async () => (String(url).endsWith("meta.json") ? { name: "N" } : schedule) };
  };
  try {
    return { channel: await loadChannel(id), requested };
  } finally {
    globalThis.fetch = original;
  }
}

test("a t-<key> channel is read through view.php, keeping catalog refs resolvable", async () => {
  const key = "0123456789abcdef0123456789abcdef";
  const { channel, requested } = await load(`t-${key}`);
  assert.ok(requested.every((p) => p.includes(`/view.php/${key}/channels/c/`)), requested.join());
  assert.equal(new URL("../../series/x/series.json", channel.catalogUrl).pathname.endsWith(`/view.php/${key}/series/x/series.json`), true);
});

test("ordinary channel ids still load from their folder", async () => {
  const { requested } = await load("comedy-club");
  // Apart from the takedown blocklist, everything comes from the channel folder.
  assert.ok(requested.every((p) => p.includes("/comedy-club/") || p.endsWith("/api/blocklist.php")), requested.join());
});

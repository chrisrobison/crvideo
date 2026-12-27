import test from "node:test";
import assert from "node:assert/strict";
import { applyLineup, move, resetLineup, savedLineup, saveLineup } from "../lineup.js";
import { applyBlocklist, mediaKey } from "../broadcast.js";

const store = () => {
  const m = new Map();
  return { getItem: (k) => m.get(k) ?? null, setItem: (k, v) => m.set(k, v), removeItem: (k) => m.delete(k) };
};
const house = [{ id: "science", number: 2, name: "Science" }, { id: "comedy", number: 5, name: "Comedy" }];
const none = async () => null;

test("a lineup is stored, cleaned, and reset", () => {
  const s = store();
  assert.equal(savedLineup(s), null);
  saveLineup({ channels: ["comedy", "comedy", "../x", "t-0123456789abcdef0123456789abcdef"], favorites: ["comedy"] }, s);
  assert.deepEqual(savedLineup(s), { channels: ["comedy", "t-0123456789abcdef0123456789abcdef"], favorites: ["comedy"] });
  resetLineup(s);
  assert.equal(savedLineup(s), null);
});

test("move reorders within bounds", () => {
  assert.deepEqual(move(["a", "b", "c"], "b", -1), ["b", "a", "c"]);
  assert.deepEqual(move(["a", "b"], "a", -1), ["a", "b"]);
});

test("a viewer's order sets channel numbers and new channels are not added for them", async () => {
  const list = await applyLineup(house, ["comedy"], none, true);
  assert.deepEqual(list.map((c) => [c.id, c.number]), [["comedy", 1]]);
  assert.deepEqual((await applyLineup(house, ["comedy", "science"], none, false)).map((c) => c.number), [5, 2]);
});

test("unavailable channels are skipped and an empty result falls back to everything", async () => {
  const id = `t-${"a".repeat(32)}`;
  assert.deepEqual((await applyLineup(house, ["science", id], none, true)).map((c) => c.id), ["science"]);
  assert.deepEqual(await applyLineup(house, [id], none, true), house);
  assert.deepEqual(await applyLineup(house, null, none, false), house);
});

test("blocked media becomes a gap of the same length", () => {
  const yt = { type: "video", start: 0, duration: 10, source: { provider: "youtube", video_id: "abc" } };
  const file = { type: "video", start: 10, duration: 5, media_url: "https://Example.test/a.mp4#x", source: { provider: "html5", url: "https://Example.test/a.mp4#x" } };
  assert.equal(mediaKey(file), "url:https://example.test/a.mp4");
  const out = applyBlocklist({ blocks: [{ items: [yt, file] }] }, new Set(["youtube:abc"]));
  assert.deepEqual(out.blocks[0].items, [{ type: "gap", start: 0, duration: 10 }, file]);
});

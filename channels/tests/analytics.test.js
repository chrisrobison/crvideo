import test from "node:test";
import assert from "node:assert/strict";
import { meter } from "../analytics.js";

test("tune once, a beat per minute of playback, one error per failure", () => {
  const sent = [];
  const tick = meter((...args) => sent.push(args[0]));
  for (let i = 0; i < 125; i++) tick("science", "playing", "A");
  tick("science", "error", "A");
  tick("science", "error", "A");
  tick("comedy", "buffering", "B");
  assert.deepEqual(sent, ["tune", "beat", "beat", "error", "tune"]);
});

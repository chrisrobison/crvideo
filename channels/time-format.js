// channels/time-format.js -- shared date/time/duration formatters and text helpers.

const DAY = 86400;

const timeFormat = new Intl.DateTimeFormat(undefined, { hour: "numeric", minute: "2-digit" });
const weekdayFmt = new Intl.DateTimeFormat(undefined, { weekday: "short" });
const dateFmt = new Intl.DateTimeFormat(undefined, { month: "short", day: "numeric" });

export const clock = (t) => timeFormat.format(new Date(t * 1000));
export const timeLabel = clock;

/** Local-midnight epoch seconds of the day containing `t`, shifted by `days`. */
export function dayStart(t, days = 0) {
  const d = new Date(t * 1000);
  return new Date(d.getFullYear(), d.getMonth(), d.getDate() + days).getTime() / 1000;
}

/** Whole calendar days from `nowSec`'s day to `t`'s day, in local time. */
export function dayDiff(t, nowSec) {
  return Math.round((dayStart(t) - dayStart(nowSec)) / DAY);
}

/** "Today 3:00 PM" / "Tomorrow 3:00 PM" / "Sat 3:00 PM" / "Nov 20, 3:00 PM". */
export function whenLabel(t, nowSec) {
  const diff = dayDiff(t, nowSec);
  const time = timeLabel(t);
  if (diff === 0) return `Today ${time}`;
  if (diff === 1) return `Tomorrow ${time}`;
  if (diff > 1 && diff < 7) return `${weekdayFmt.format(new Date(t * 1000))} ${time}`;
  return `${dateFmt.format(new Date(t * 1000))}, ${time}`;
}

/** "in 40 min" / "in 1 hr 40 min" / "in 2 days". */
export function untilLabel(seconds) {
  const m = Math.max(1, Math.round(seconds / 60));
  if (m < 60) return `in ${m} min`;
  if (m < 24 * 60) {
    const h = Math.floor(m / 60);
    const rest = m % 60;
    return rest ? `in ${h} hr ${rest} min` : `in ${h} hr`;
  }
  const d = Math.round(m / (24 * 60));
  return `in ${d} day${d === 1 ? "" : "s"}`;
}

/** "28:54" / "1:02:03" for an episode length in seconds; "" when unknown. */
export function durationLabel(seconds) {
  if (!Number.isFinite(seconds) || seconds <= 0) return "";
  const s = Math.round(seconds);
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  const sec = s % 60;
  const pad = (n) => String(n).padStart(2, "0");
  return h ? `${h}:${pad(m)}:${pad(sec)}` : `${m}:${pad(sec)}`;
}

/** "1 hr" / "30 min" / "1 hr 30 min" for a slot length in seconds. */
export function slotLabel(seconds) {
  const m = Math.max(1, Math.round(seconds / 60));
  if (m < 60) return `${m} min`;
  const h = Math.floor(m / 60);
  const rest = m % 60;
  return rest ? `${h} hr ${rest} min` : `${h} hr`;
}

export function minutesLeft(seconds) {
  const m = Math.max(1, Math.ceil(seconds / 60));
  if (m < 60) return `${m} min`;
  return `${Math.floor(m / 60)} hr ${m % 60} min`;
}

/** Internet Archive descriptions often contain HTML; reduce to plain text. */
export function plainText(html) {
  if (!html) return "";
  return (new DOMParser().parseFromString(String(html), "text/html").body.textContent || "")
    .replace(/\s+/g, " ").trim();
}

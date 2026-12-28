/**
 * Meeting time rules shared by the Coordinator, Faculty and Student pages.
 *
 * meetings.scheduled_at holds the wall-clock time a meeting was entered with
 * (e.g. "2026-12-28 15:30:00"), with no zone attached, in the meeting time zone
 * (Asia/Kolkata by default — the backend's config('app.meeting_timezone')).
 *
 * To compare it with "now" correctly whatever zone the visitor's computer is set
 * to, both sides are represented the same way: a Date whose local fields hold the
 * meeting-zone wall clock. Never compare scheduled_at with `new Date()` directly,
 * and never derive "today" from `toISOString()` (that is the UTC date).
 */
export const MEETING_TIME_ZONE = import.meta.env.VITE_MEETING_TIMEZONE || 'Asia/Kolkata';

let formatter = null;
function getFormatter() {
  if (!formatter) {
    try {
      formatter = new Intl.DateTimeFormat('en-GB', {
        timeZone: MEETING_TIME_ZONE,
        year: 'numeric', month: '2-digit', day: '2-digit',
        hour: '2-digit', minute: '2-digit', second: '2-digit',
        hourCycle: 'h23',
      });
    } catch {
      formatter = false; // zone unsupported: fall back to the browser clock below
    }
  }
  return formatter;
}

/** Current wall-clock time in the meeting zone (as a Date with those local fields). */
export function meetingNow(instant = new Date()) {
  const fmt = getFormatter();
  if (!fmt) return new Date(instant.getTime());
  const parts = {};
  for (const { type, value } of fmt.formatToParts(instant)) parts[type] = value;
  return new Date(
    Number(parts.year), Number(parts.month) - 1, Number(parts.day),
    Number(parts.hour) % 24, Number(parts.minute), Number(parts.second),
  );
}

function pad(n) {
  return String(n).padStart(2, '0');
}

/** Today's date in the meeting zone, "YYYY-MM-DD". */
export function meetingToday(instant = new Date()) {
  const d = meetingNow(instant);
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}

/**
 * Parse a stored wall-clock value ("YYYY-MM-DD HH:MM[:SS]", "T" separator also
 * accepted) into a Date with the same local fields. Returns null if unparseable.
 * Avoids `new Date("YYYY-MM-DD HH:MM:SS")`, whose result differs between browsers.
 */
export function parseMeetingWallClock(value) {
  const match = String(value || '').match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?/);
  if (!match) return null;
  const [, y, mo, d, h = '0', mi = '0', s = '0'] = match;
  return new Date(Number(y), Number(mo) - 1, Number(d), Number(h), Number(mi), Number(s));
}

/** True when the meeting's scheduled date/time has been reached or passed. */
export function hasMeetingPassed(scheduledAt, now = meetingNow()) {
  const at = parseMeetingWallClock(scheduledAt);
  return Boolean(at) && at <= now;
}

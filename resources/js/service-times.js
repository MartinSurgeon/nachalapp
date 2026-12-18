import { addDays, daysBetween, joinList, monthName } from './util';

/*
  When a service or church can be marked. An administrator gives it days and times, like First
  service on Sundays from 7:00 to 9:30am. Its list can then be marked from an hour before it starts
  (options.marking_opens_before) until it ends, or while someone allowed keeps the list open longer.
  A part with no times of its own (K church) uses its church's. One with no set time can be marked
  at any time, as before. Administrators can always mark.

  The server checks the same rules (Service::windowOn, Gathering::isOpenAt) against when each tap
  happened, so marks made during a service count even if the phone uploads them later.
  Times are this phone's clock and calendar: in Ghana, the church's own time.
*/

export const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
export const OPENS_BEFORE = 60;

/**
 * When it is held: its own days and times, or its church's when it has none of its own.
 * { days: [0], starts: '07:00', ends: '09:30', from } (from: the church it comes from, if any), or null.
 */
export function scheduleOf(service, services = []) {
    if (!service) return null;
    if (service.starts_at && service.ends_at) {
        return { days: service.days ?? [], starts: service.starts_at, ends: service.ends_at, from: null };
    }
    const parent = service.parent_id ? services.find((s) => s.id === service.parent_id) : null;
    if (parent?.starts_at && parent?.ends_at) {
        return { days: parent.days ?? [], starts: parent.starts_at, ends: parent.ends_at, from: parent };
    }
    return null;
}

/** A date such as "2026-12-20" for this Date, on this phone's calendar. */
export function ymdOf(date) {
    const pad = (n) => String(n).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

function at(ymd, hhmm, plusDays = 0) {
    const [y, m, d] = ymd.split('-').map(Number);
    const [h, min] = hhmm.split(':').map(Number);
    return new Date(y, m - 1, d + plusDays, h, min, 0, 0);
}

/**
 * When the list for this date can be marked, without being kept open: { starts, opens, closes }.
 * It opens before it starts and closes when it ends (the next morning, for one that ends after
 * midnight). Null when it isn't held on that day.
 */
export function windowOn(schedule, ymd, opensBefore = OPENS_BEFORE) {
    if (!schedule || !ymd) return null;
    const [y, m, d] = ymd.split('-').map(Number);
    if (schedule.days?.length && !schedule.days.includes(new Date(y, m - 1, d).getDay())) return null;
    const starts = at(ymd, schedule.starts);
    let closes = at(ymd, schedule.ends);
    if (closes <= starts) closes = at(ymd, schedule.ends, 1);
    return { starts, opens: new Date(starts.getTime() - opensBefore * 60_000), closes };
}

/**
 * Whether the list of this service for this date can be marked at this moment:
 *  - { timed: false, open: true }: it has no set time;
 *  - { timed: true, open: true, until, kept }: it's on, or kept open, until then;
 *  - { timed: true, open: false, opens }: it opens later that day;
 *  - { timed: true, open: false, closed }: it has closed (closed is null when it wasn't held that day).
 * keptOpen is the list's kept_open ({ until, name }), if someone kept it open.
 */
export function markingState(service, services, ymd, now = new Date(), keptOpen = null, opensBefore = OPENS_BEFORE) {
    const schedule = scheduleOf(service, services);
    if (!schedule) return { timed: false, open: true, schedule: null };
    const window = windowOn(schedule, ymd, opensBefore);
    const keptUntil = keptOpen?.until ? new Date(keptOpen.until) : null;
    const inWindow = Boolean(window && now >= window.opens && now <= window.closes);
    const kept = Boolean(keptUntil && now <= keptUntil);
    if (inWindow || kept) {
        const longer = kept && (!inWindow || keptUntil > window.closes);
        return { timed: true, open: true, until: longer ? keptUntil : window.closes, kept: longer, schedule, window };
    }
    if (window && now < window.opens) return { timed: true, open: false, opens: window.opens, schedule, window };
    const ends = [window?.closes, keptUntil].filter((t) => t && t <= now);
    const closed = ends.length ? new Date(Math.max(...ends.map((t) => t.getTime()))) : null;
    return { timed: true, open: false, closed, schedule, window };
}

/**
 * The date of its list that is on now: today's, yesterday's for one that runs past midnight, or
 * tomorrow's for one that starts just after midnight. Null when none is on.
 */
export function dateOnNow(schedule, now = new Date(), opensBefore = OPENS_BEFORE) {
    if (!schedule) return null;
    const today = ymdOf(now);
    for (const offset of [0, -1, 1]) {
        const ymd = addDays(today, offset);
        const window = windowOn(schedule, ymd, opensBefore);
        if (window && now >= window.opens && now <= window.closes) return ymd;
    }
    return null;
}

/** When marking next opens, within the coming week: a Date, or null. */
export function nextOpening(schedule, now = new Date(), opensBefore = OPENS_BEFORE) {
    if (!schedule) return null;
    const today = ymdOf(now);
    for (let offset = 0; offset <= 7; offset++) {
        const window = windowOn(schedule, addDays(today, offset), opensBefore);
        if (window && window.opens > now) return window.opens;
    }
    return null;
}

/** How long before the start marking opens, in words: "an hour", "30 minutes". */
export function beforeWords(minutes = OPENS_BEFORE) {
    if (minutes === 60) return 'an hour';
    if (minutes > 60 && minutes % 60 === 0) return `${minutes / 60} hours`;
    return `${minutes} minutes`;
}

/** "7:00am", "12:30pm", from "07:00" or a Date. */
export function clockTime(value) {
    const [h, m] = value instanceof Date ? [value.getHours(), value.getMinutes()] : value.split(':').map(Number);
    return `${h % 12 || 12}:${String(m).padStart(2, '0')}${h < 12 ? 'am' : 'pm'}`;
}

/** "Sundays", "Sundays and Wednesdays", or "Every day". */
export function daysLabel(days) {
    if (!days?.length || days.length === 7) return 'Every day';
    return joinList([...days].sort((a, b) => a - b).map((d) => `${DAYS[d]}s`));
}

/** "Sundays, 7:00am to 9:30am". */
export function scheduleLabel(schedule) {
    return schedule ? `${daysLabel(schedule.days)}, ${clockTime(schedule.starts)} to ${clockTime(schedule.ends)}` : '';
}

/** When marking opens for it, as a time of day: "6:00am". */
export function opensAt(schedule, opensBefore = OPENS_BEFORE) {
    const window = schedule ? windowOn({ ...schedule, days: [] }, '2026-01-01', opensBefore) : null;
    return window ? clockTime(window.opens) : '';
}

/** "9:30am" today, "yesterday at 9:30am", "tomorrow at 6:00am", "Sunday at 6:00am", or "27 December at 6:00am". */
export function whenLabel(date, now = new Date()) {
    const days = daysBetween(ymdOf(now), ymdOf(date));
    const time = clockTime(date);
    if (days === 0) return time;
    if (days === 1) return `tomorrow at ${time}`;
    if (days === -1) return `yesterday at ${time}`;
    if (days > 1 && days < 7) return `${DAYS[date.getDay()]} at ${time}`;
    return `${date.getDate()} ${monthName(date.getMonth())} at ${time}`;
}

/** "at 9:30am" today, otherwise as whenLabel: "yesterday at 9:30am", "Sunday at 6:00am". */
export function atWhen(date, now = new Date()) {
    const label = whenLabel(date, now);
    return /^\d/.test(label) && daysBetween(ymdOf(now), ymdOf(date)) === 0 ? `at ${label}` : label;
}

/**
 * The choices for keeping a list open longer: 1, 2 or 3 more hours, or the rest of the day.
 * Counted from when it would close, or from now once it has closed. Each says until when.
 */
export function keepOpenChoices(state, now = new Date()) {
    const longer = Boolean(state?.open && state.until > now);
    const from = longer ? state.until : now;
    const choices = [1, 2, 3].map((hours) => ({
        label: `${hours}${longer ? ' more' : ''} ${hours === 1 ? 'hour' : 'hours'}`,
        until: new Date(from.getTime() + hours * 3_600_000),
    }));
    const endOfDay = new Date(now.getFullYear(), now.getMonth(), now.getDate(), 23, 59, 0, 0);
    if (endOfDay > choices.at(-1).until) choices.push({ label: 'The rest of the day', until: endOfDay });
    return choices;
}

import { hasParts, serviceLabel } from './service-people';
import { DAYS, clockTime, dateOnNow, scheduleOf, windowOn, ymdOf } from './service-times';
import { addDays, daysBetween, parseDate } from './util';

/*
  What someone still has to do, worked out from this phone's copy: plain functions, so they can be
  tried on their own. See reminders.js, which gives them what the phone knows.

  Each is { key, icon, title, hint, to, notHeld }. `to` opens the very thing to do (see landing.js); one
  with nothing to do yet has none. It stays until the thing is done; only a
  service that wasn't marked can be waved away, because the church may not have met that day.
*/

/** How many days back a service nobody marked is still brought up. */
const UNMARKED_DAYS = 6;

const things = (n, one, many) => (n === 1 ? one : `${n} ${many}`);

/** Someone's changes that haven't reached the church: refused ones, and ones stuck on this phone. */
export function phoneReminders({ rejected = 0, pending = 0, online = true, error = null }) {
    const out = [];
    if (rejected) {
        out.push({
            key: 'rejected',
            icon: 'alert',
            title: things(rejected, "1 change wasn't saved", "changes weren't saved"),
            hint: 'Tap to see why.',
            to: '/settings/phone',
        });
    }
    if (pending && (!online || error)) {
        out.push({
            key: 'pending',
            icon: 'cloud-off',
            title: things(pending, '1 change is only on this phone', 'changes are only on this phone'),
            hint: online ? 'Tap to see what is stopping it.' : 'Connect to the internet to send it to the church.',
            to: '/settings/phone',
        });
    }
    return out;
}

const own = (services) => services.filter((s) => !hasParts(s, services));

/** "today", "yesterday", or "on Sunday": only for the last few days. */
function dayWords(ymd, today) {
    const days = daysBetween(ymd, today);
    if (days === 0) return 'today';
    if (days === 1) return 'yesterday';
    const p = parseDate(ymd);
    return `on ${DAYS[new Date(p.y, p.m - 1, p.d).getDay()]}`;
}

/**
 * Services that ended in the last few days with nobody marked, for the people who can still open
 * the list. Only the latest time each was held, only once it has been marked before (so a new
 * service isn't chased for days before it was set up), and only when this phone has heard from the
 * server since it ended: another phone may have marked it.
 */
export function unmarkedReminders({ services, gatherings, now, opensBefore, canOpen, lastSync, notHeld = [] }) {
    const today = ymdOf(now);
    const synced = lastSync ? new Date(lastSync) : null;
    const out = [];
    for (const s of own(services)) {
        const schedule = scheduleOf(s, services);
        if (!schedule || !canOpen(s)) continue;
        const theirs = gatherings.filter((g) => g.service_id === s.id && ((g.present_ids?.length ?? 0) > 0 || g.visitor_count > 0));
        if (!theirs.length) continue;
        for (let back = 0; back <= UNMARKED_DAYS; back++) {
            const ymd = addDays(today, -back);
            const window = windowOn(schedule, ymd, opensBefore);
            if (!window || window.closes > now) continue;
            const key = `unmarked:${s.id}:${ymd}`;
            const kept = gatherings.find((g) => g.service_id === s.id && g.held_on === ymd)?.kept_open?.until;
            const stillOpen = kept && new Date(kept) >= now;
            const before = theirs.some((g) => g.held_on < ymd);
            if (before && !stillOpen && !theirs.some((g) => g.held_on === ymd) && synced && synced > window.closes && !notHeld.includes(key)) {
                out.push({
                    key,
                    icon: 'attendance',
                    title: `No one was marked at ${serviceLabel(s, services)} ${dayWords(ymd, today)}`,
                    hint: 'Tap to mark who came.',
                    to: { path: '/attendance', query: { go: 'mark', service: s.id, day: ymd } },
                    notHeld: true,
                });
            }
            break;
        }
    }
    return out;
}

/** For someone assigned to mark: their services later today and tomorrow. */
export function comingReminders({ services, now, opensBefore, marks }) {
    const today = ymdOf(now);
    const out = [];
    for (const s of own(services)) {
        const schedule = scheduleOf(s, services);
        if (!schedule || !marks(s)) continue;
        for (const [ymd, word] of [[today, 'today'], [addDays(today, 1), 'tomorrow']]) {
            const window = windowOn(schedule, ymd, opensBefore);
            if (!window || window.opens <= now) continue;
            out.push({
                key: `coming:${s.id}`,
                icon: 'clock',
                title: `You mark ${serviceLabel(s, services)} ${word}`,
                hint: `It starts at ${clockTime(window.starts)}. From ${clockTime(window.opens)}, the button to mark it will be here.`,
                coming: true,
            });
            break;
        }
    }
    return out;
}

/**
 * For administrators: services that can't work well until something is set, one reminder for each,
 * so each opens the very thing to set. A church whose parts all lack it is asked about once, since
 * its parts use its own.
 */
export function setupReminders(services) {
    if (!services.length) {
        return [{ key: 'no-services', icon: 'attendance', title: 'Add your services', hint: 'Then people can be marked at them.', to: { path: '/services', query: { go: 'add' } } }];
    }
    const parentOf = (s) => services.find((p) => p.id === s.parent_id);
    const lacking = (lacks) => {
        const without = own(services).filter(lacks);
        const all = (church) => own(services).filter((s) => s.parent_id === church.id).every((s) => without.includes(s));
        return [...new Set(without.map((s) => (parentOf(s) && all(parentOf(s)) ? parentOf(s) : s)))];
    };
    const open = (s, go) => ({ path: `/services/${s.id}`, query: { go } });
    return [
        ...lacking((s) => !s.ushers?.length && !parentOf(s)?.ushers?.length).map((s) => ({
            key: `no-markers:${s.id}`,
            icon: 'worker',
            title: `Choose who marks ${serviceLabel(s, services)}`,
            hint: 'Until you do, only administrators can.',
            to: open(s, 'markers'),
        })),
        ...lacking((s) => !scheduleOf(s, services)).map((s) => ({
            key: `no-times:${s.id}`,
            icon: 'clock',
            title: `Set the day and time for ${serviceLabel(s, services)}`,
            hint: 'Then the app can remind people when it starts.',
            to: open(s, 'times'),
        })),
    ];
}

/** How many services on now this person marks that nobody has been marked at yet. */
export function waitingNow({ services, gatherings, now, opensBefore, canMark }) {
    return own(services).filter((s) => {
        const ymd = canMark(s) ? dateOnNow(scheduleOf(s, services), now, opensBefore) : null;
        return ymd && !gatherings.some((g) => g.service_id === s.id && g.held_on === ymd && g.present_ids?.length);
    }).length;
}

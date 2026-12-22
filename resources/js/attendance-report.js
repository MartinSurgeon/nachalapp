import { addDays, byName, daysBetween, monthName, parseDate, weekday } from './util';
import { hasParts, isIn, usualServices } from './service-people';
import { markingState, ymdOf } from './service-times';

/*
  Working things out from the attendance lists on this phone.

  Which lists someone is expected at: the lists of their own services and churches (the ones they
  were put in, the ones they usually come to, and open ones like a Midweek service everyone is on),
  plus lists that aren't a service's, such as those taken before services were set up. Someone
  with no service of their own yet (never put in one, never marked at one) is expected at every
  service. Ministry meetings count as being seen, but don't decide who is missing. Two lists on one
  day (first and second service) count as one day.
*/

/** The last date each person was at anything, keyed by member id. */
export function lastSeenDates(gatherings) {
    const last = new Map();
    for (const g of gatherings) {
        for (const id of g.present_ids ?? []) {
            if (!last.has(id) || last.get(id) < g.held_on) last.set(id, g.held_on);
        }
    }
    return last;
}

/** The days any church list (not a ministry meeting) was recorded, oldest first. */
export function serviceDays(gatherings, today) {
    // Today's list may still be filling up, so nobody has missed it yet.
    const days = new Set(gatherings.filter((g) => !g.ministry_id && g.held_on < today).map((g) => g.held_on));
    return [...days].sort();
}

/**
 * For working out each person's own days: the days of lists everyone is expected at, and the
 * days of each service's lists. Lists of a service deleted since count for no one. `usual` is
 * where each person usually comes (usualServices).
 */
function dayIndex(gatherings, services, usual) {
    const known = new Map(services.map((s) => [s.id, s]));
    // The services someone can be on the list of: not open to everyone, and not a church with parts.
    const ownable = services.filter((s) => !s.open && !hasParts(s, services));
    const everyone = new Set();
    const anyChurch = new Set();
    const byService = new Map();
    for (const g of gatherings) {
        if (g.ministry_id) continue;
        if (!g.service_id) {
            everyone.add(g.held_on);
            anyChurch.add(g.held_on);
        } else if (known.has(g.service_id)) {
            if (!byService.has(g.service_id)) byService.set(g.service_id, new Set());
            byService.get(g.service_id).add(g.held_on);
            anyChurch.add(g.held_on);
        }
    }
    return {
        /** The days this person was expected at church, as a set. */
        daysFor(member) {
            // Without the person, or with no service of their own yet: every day a church list was taken.
            if (!member || !ownable.some((s) => isIn(member, s, usual))) return new Set(anyChurch);
            const days = new Set(everyone);
            for (const [serviceId, serviceDays] of byService) {
                if (isIn(member, known.get(serviceId), usual)) {
                    for (const d of serviceDays) days.add(d);
                }
            }
            return days;
        },
    };
}

const dayOf = (iso) => (iso ? String(iso).slice(0, 10) : null);

/**
 * The latest follow-up note (`kind === 'note'`) for a member dated on or after `sinceYmd`
 * (or any date when `sinceYmd` is omitted). Returns null when there isn't one.
 */
export function latestNoteSince(notes, memberId, sinceYmd = null) {
    let latest = null;
    for (const n of notes ?? []) {
        if (n.kind !== 'note' || n.member_id !== memberId || !n.contacted_on) continue;
        if (sinceYmd && n.contacted_on < sinceYmd) continue;
        if (!latest) {
            latest = n;
            continue;
        }
        const byDate = (n.contacted_on ?? '').localeCompare(latest.contacted_on ?? '');
        if (byDate > 0 || (byDate === 0 && (n.updated_at ?? n.created_at ?? '') > (latest.updated_at ?? latest.created_at ?? ''))) {
            latest = n;
        }
    }
    return latest;
}

/**
 * How to name the missed day in a heading or card: "today", "yesterday", "Sunday",
 * or "Sunday 14 December".
 */
export function missedDayLabel(ymd, today = ymdOf(new Date())) {
    if (!ymd) return '';
    const diff = daysBetween(ymd, today);
    if (diff === 0) return 'today';
    if (diff === 1) return 'yesterday';
    const p = parseDate(ymd);
    if (!p) return ymd;
    const day = weekday(p.y, p.m, p.d);
    return diff > 1 && diff < 7 ? day : `${day} ${p.d} ${monthName(p.m - 1)}`;
}

/**
 * People who are missing: they haven't been to any service or meeting for at
 * least `weeks` weeks, and in that time they missed at least `weeks` days of
 * their own services. Counting missed services, not just weeks, means a Sunday
 * nobody took attendance for doesn't make anyone look absent, and a child of K
 * church isn't missed when only First service met.
 *
 * Someone never marked at all is included once they've missed that many
 * services since they were added to the directory.
 *
 * Returns [{ member, lastSeen (YYYY-MM-DD or null), missed, lastMissed (YYYY-MM-DD) }],
 * people seen most recently first (the easiest to welcome back), then those never marked.
 */
export function notSeenLately(members, gatherings, weeks, today, services = []) {
    const cutoff = addDays(today, -weeks * 7);
    const past = gatherings.filter((g) => g.held_on < today);
    const index = dayIndex(past, services, usualServices(gatherings, services));
    const last = lastSeenDates(gatherings);

    const list = [];
    for (const member of members) {
        const days = [...index.daysFor(member)];
        if (days.length < weeks) continue;
        const missedDays = (date) => days.filter((d) => d > date).sort();
        const lastSeen = last.get(member.id) ?? null;
        if (lastSeen) {
            if (lastSeen > cutoff) continue;
            const missed = missedDays(lastSeen);
            if (missed.length >= weeks) list.push({ member, lastSeen, missed: missed.length, lastMissed: missed.at(-1) });
        } else {
            // Only services after the day they were added count against them.
            const added = dayOf(member.created_at) ?? [...days].sort()[0];
            const missed = missedDays(added);
            if (missed.length >= weeks && added <= cutoff) {
                list.push({ member, lastSeen: null, missed: missed.length, lastMissed: missed.at(-1) });
            }
        }
    }

    return list.sort((a, b) => {
        if (a.lastSeen && b.lastSeen) return b.lastSeen.localeCompare(a.lastSeen);
        if (a.lastSeen || b.lastSeen) return a.lastSeen ? -1 : 1;
        return b.missed - a.missed;
    });
}

/**
 * People who missed the most recent closed church service day (within the last 6 days),
 * split into those who still need a follow-up (`pending`) and those who already have a
 * follow-up note dated on or after that day (`followedUp`).
 *
 * Timed services close as soon as their marking window (or kept-open time) ends, so someone
 * can appear the same Sunday. Untimed services and one-off church lists close the next day.
 */
export function latestClosedMissed(members, gatherings, services = [], now = new Date(), opensBefore = 60, notes = []) {
    const empty = { day: null, serviceNames: [], gatheringIds: [], pending: [], followedUp: [] };
    const today = ymdOf(now);
    const known = new Map(services.map((s) => [s.id, s]));

    const isClosed = (g) => {
        if (g.service_id) {
            const service = known.get(g.service_id);
            if (!service) return false;
            const state = markingState(service, services, g.held_on, now, g.kept_open, opensBefore);
            if (state.timed) return !state.open && ((state.closed && state.closed <= now) || g.held_on < today);
        }
        return g.held_on < today;
    };

    const recentChurch = (gatherings ?? []).filter(
        (g) => !g.ministry_id && g.held_on && g.held_on <= today && daysBetween(g.held_on, today) <= 6 && (!g.service_id || known.has(g.service_id)),
    );
    const closedGatherings = recentChurch.filter(isClosed);
    if (!closedGatherings.length) return empty;

    const latestDay = closedGatherings.reduce((max, g) => (g.held_on > max ? g.held_on : max), '');
    const closedOnDay = closedGatherings.filter((g) => g.held_on === latestDay);
    const openOnDay = recentChurch.filter((g) => g.held_on === latestDay && !isClosed(g));

    // Anyone marked present at any list on that day (church or ministry) was seen.
    const presentOnDay = new Set();
    for (const g of gatherings ?? []) {
        if (g.held_on !== latestDay) continue;
        for (const id of g.present_ids ?? []) presentOnDay.add(id);
    }

    // Use where people usually came BEFORE this day, so week 1 doesn't falsely narrow everyone else.
    const usualBefore = usualServices((gatherings ?? []).filter((g) => g.held_on < latestDay), services);
    const ownable = services.filter((s) => !s.open && !hasParts(s, services));

    // Wait for any service still open or starting later today if this person is expected there.
    const openOrUpcomingServices = new Set();
    if (latestDay === today) {
        for (const g of openOnDay) {
            if (g.service_id && known.has(g.service_id)) openOrUpcomingServices.add(g.service_id);
        }
        for (const s of services) {
            if (hasParts(s, services)) continue;
            if (closedOnDay.some((g) => g.service_id === s.id)) continue;
            const st = markingState(s, services, today, now, null, opensBefore);
            if (st.timed && (st.open || st.opens)) openOrUpcomingServices.add(s.id);
        }
    }

    const nameOf = (g) => (g.service_id ? known.get(g.service_id)?.name : null) || g.title || 'Service';
    const serviceNames = [...new Set(closedOnDay.map(nameOf))];
    const gatheringIds = closedOnDay.map((g) => ({ id: g.id, title: nameOf(g) }));

    const pending = [];
    const followedUp = [];

    for (const member of members ?? []) {
        const added = dayOf(member.created_at);
        if (added && added > latestDay) continue;
        if (presentOnDay.has(member.id)) continue;

        const hasOwnService = ownable.some((s) => isIn(member, s, usualBefore));

        if (latestDay === today && openOrUpcomingServices.size > 0) {
            const waitsForLater = !hasOwnService
                ? true
                : [...openOrUpcomingServices].some((id) => isIn(member, known.get(id), usualBefore));
            if (waitsForLater) continue;
        }

        const missedGatherings = closedOnDay.filter((g) => {
            if (!g.service_id || !hasOwnService) return true;
            return isIn(member, known.get(g.service_id), usualBefore);
        });
        if (!missedGatherings.length) continue;

        const note = latestNoteSince(notes, member.id, latestDay);
        const row = {
            member,
            missedServices: [...new Set(missedGatherings.map(nameOf))],
            gatheringId: missedGatherings[0].id,
            note,
        };
        if (note) followedUp.push(row);
        else pending.push(row);
    }

    const sortRows = (a, b) => byName(a.member, b.member);
    return {
        day: latestDay,
        serviceNames,
        gatheringIds,
        pending: pending.sort(sortRows),
        followedUp: followedUp.sort(sortRows),
    };
}

/**
 * How someone has been coming: last date seen, and on how many of the last 4 weeks' days of
 * their own services they came (to any church list that day). Today counts only once they're
 * marked. Without the member's record, every church list counts. `gatherings` must include
 * every list they were marked on, so where they usually come can be worked out.
 */
export function personSummary(memberId, gatherings, today, member = null, services = []) {
    const since = addDays(today, -28);
    const church = gatherings.filter((g) => !g.ministry_id && g.held_on > since && g.held_on <= today);
    const cameOn = new Set(church.filter((g) => g.present_ids?.includes(memberId)).map((g) => g.held_on));
    const expected = dayIndex(church, services, usualServices(gatherings, services)).daysFor(member);
    const days = [...expected].filter((d) => d < today || cameOn.has(d));

    let lastSeen = null;
    for (const g of gatherings) {
        if ((g.present_ids ?? []).includes(memberId) && (!lastSeen || g.held_on > lastSeen.held_on)) lastSeen = g;
    }
    return {
        lastSeen,
        came: days.filter((d) => cameOn.has(d)).length,
        of: days.length,
    };
}

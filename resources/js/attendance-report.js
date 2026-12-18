import { addDays } from './util';
import { hasParts, isIn, usualServices } from './service-people';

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
 * People who are missing: they haven't been to any service or meeting for at
 * least `weeks` weeks, and in that time they missed at least `weeks` days of
 * their own services. Counting missed services, not just weeks, means a Sunday
 * nobody took attendance for doesn't make anyone look absent, and a child of K
 * church isn't missed when only First service met.
 *
 * Someone never marked at all is included once they've missed that many
 * services since they were added to the directory.
 *
 * Returns [{ member, lastSeen (YYYY-MM-DD or null), missed }], people seen most
 * recently first (the easiest to welcome back), then those never marked.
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
        const missedSince = (date) => days.filter((d) => d > date).length;
        const lastSeen = last.get(member.id) ?? null;
        if (lastSeen) {
            if (lastSeen > cutoff) continue;
            const missed = missedSince(lastSeen);
            if (missed >= weeks) list.push({ member, lastSeen, missed });
        } else {
            // Only services after the day they were added count against them.
            const added = dayOf(member.created_at) ?? [...days].sort()[0];
            const missed = missedSince(added);
            if (missed >= weeks && added <= cutoff) list.push({ member, lastSeen: null, missed });
        }
    }

    return list.sort((a, b) => {
        if (a.lastSeen && b.lastSeen) return b.lastSeen.localeCompare(a.lastSeen);
        if (a.lastSeen || b.lastSeen) return a.lastSeen ? -1 : 1;
        return b.missed - a.missed;
    });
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

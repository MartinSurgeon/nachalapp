import { addDays } from './util';

/*
  Working things out from the attendance lists on this phone.
  Church-wide services are lists without a ministry; ministry meetings count
  as being seen, but don't decide who is missing.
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

/** The days a church-wide service was recorded, oldest first. Two services on one day count once. */
export function serviceDays(gatherings, today) {
    // Today's list may still be filling up, so nobody has missed it yet.
    const days = new Set(gatherings.filter((g) => !g.ministry_id && g.held_on < today).map((g) => g.held_on));
    return [...days].sort();
}

const dayOf = (iso) => (iso ? String(iso).slice(0, 10) : null);

/**
 * People who are missing: they haven't been to any service or meeting for at
 * least `weeks` weeks, and in that time they missed at least `weeks` recorded
 * services. Counting missed services, not just weeks, means a Sunday nobody
 * took attendance for doesn't make anyone look absent.
 *
 * Someone never marked at all is included once they've missed that many
 * services since they were added to the directory.
 *
 * Returns [{ member, lastSeen (YYYY-MM-DD or null), missed }], people seen most
 * recently first (the easiest to welcome back), then those never marked.
 */
export function notSeenLately(members, gatherings, weeks, today) {
    const cutoff = addDays(today, -weeks * 7);
    const days = serviceDays(gatherings, today);
    if (days.length < weeks) return [];

    const last = lastSeenDates(gatherings);
    const missedSince = (date) => days.filter((d) => d > date).length;

    const list = [];
    for (const member of members) {
        const lastSeen = last.get(member.id) ?? null;
        if (lastSeen) {
            if (lastSeen > cutoff) continue;
            const missed = missedSince(lastSeen);
            if (missed >= weeks) list.push({ member, lastSeen, missed });
        } else {
            // Only services after the day they were added count against them.
            const added = dayOf(member.created_at) ?? days[0];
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
 * How someone has been coming: last date seen, and church-wide services in the
 * last 4 weeks. Today's service counts only once they're marked at it.
 */
export function personSummary(memberId, gatherings, today) {
    const since = addDays(today, -28);
    const recent = gatherings.filter(
        (g) => !g.ministry_id && g.held_on > since && (g.held_on < today || (g.held_on === today && g.present_ids?.includes(memberId))),
    );
    let lastSeen = null;
    for (const g of gatherings) {
        if ((g.present_ids ?? []).includes(memberId) && (!lastSeen || g.held_on > lastSeen.held_on)) lastSeen = g;
    }
    return {
        lastSeen,
        came: recent.filter((g) => g.present_ids?.includes(memberId)).length,
        of: recent.length,
    };
}

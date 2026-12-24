import { computed } from 'vue';
import { latestClosedMissed, latestNoteSince, notSeenLately } from './attendance-report';
import { auth, can } from './auth';
import { backupReport } from './backup';
import { db, getMeta, setMeta } from './db';
import { useLiveQuery } from './live';
import { activeMembers } from './members';
import { useNow } from './now';
import { useOptions } from './options';
import { comingReminders, phoneReminders, setupReminders, unmarkedReminders, waitingNow } from './reminder-rules';
import { ymdOf } from './service-times';
import { canKeepOpen, canMarkService } from './services';
import { syncState } from './sync';

const NOT_HELD = 'not_held';

/**
 * What the signed-in person still has to do. `items` are the To do list on Home; `count` is the
 * number on the Home tab, which also counts what Home shows as its own cards: a service on now with
 * nobody marked, people to check on, and a backup that failed.
 */
export function useReminders() {
    const options = useOptions();
    const now = useNow(30_000);
    const services = useLiveQuery(() => db.services.toArray());
    const gatherings = useLiveQuery(() => db.gatherings.toArray());
    const members = useLiveQuery(() => activeMembers());
    const notes = useLiveQuery(() => db.notes.filter((n) => n.kind === 'note').toArray());
    const notHeld = useLiveQuery(() => getMeta(NOT_HELD));
    const backup = useLiveQuery(() => getMeta('backup'));

    // Before the first download there's nothing to go by, and everything would look undone.
    const ready = computed(() => Boolean(auth.user && syncState.lastSync) && [services, gatherings, members, notes].every((q) => q.value !== undefined));
    const about = computed(() => ({
        services: services.value ?? [],
        gatherings: gatherings.value ?? [],
        now: now.value,
        opensBefore: options.value.marking_opens_before ?? 60,
    }));

    const items = computed(() => {
        const phone = phoneReminders({
            rejected: syncState.rejected.length,
            pending: syncState.pending,
            online: syncState.online,
            error: syncState.error,
        });
        if (!ready.value) return phone;
        const all = about.value.services;
        return [
            ...phone,
            ...unmarkedReminders({ ...about.value, canOpen: (s) => canKeepOpen(s, all), lastSync: syncState.lastSync, notHeld: notHeld.value ?? [] }),
            // Administrators may mark everything, so "you mark" is only for people assigned to it.
            ...(can('manage') ? setupReminders(all) : comingReminders({ ...about.value, marks: (s) => canMarkService(s, all) })),
        ];
    });

    const cards = computed(() => {
        if (!ready.value) return 0;
        const { services: all, gatherings: lists, now: time, opensBefore } = about.value;
        const stopped = notSeenLately(members.value, lists, options.value.missing_after_weeks ?? 3, ymdOf(time), all).filter(
            (i) => !latestNoteSince(notes.value, i.member.id, i.lastMissed),
        );
        const ids = new Set(stopped.map((i) => i.member.id));
        const missed = latestClosedMissed(members.value, lists, all, time, opensBefore, notes.value).pending.some((r) => !ids.has(r.member.id));
        const backupFailed = can('manage') && backupReport(backup.value)?.ok === false;
        return waitingNow({ ...about.value, canMark: (s) => canMarkService(s, all) }) + (stopped.length ? 1 : 0) + (missed ? 1 : 0) + (backupFailed ? 1 : 0);
    });
    const count = computed(() => items.value.filter((i) => !i.coming).length + cards.value);

    /** "It wasn't held": stop asking about that one, on this phone. */
    async function wasNotHeld(key) {
        const before = (await getMeta(NOT_HELD)) ?? [];
        await setMeta(NOT_HELD, [...before.filter((k) => k !== key), key].slice(-50));
    }

    return { items, count, wasNotHeld };
}

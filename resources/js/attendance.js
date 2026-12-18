import { db, getMeta, setMeta } from './db';
import { auth } from './auth';
import { deviceId } from './device';
import { requestSync } from './sync';

/*
  Taking attendance, on this phone first. Every tap is saved straight away and
  queued; the queue keeps one entry per list, holding only the marks made here,
  so two ushers marking the same service on different phones add up. Each phone
  also keeps its own visitor count, and the server adds the phones' counts up.
*/

/**
 * The same service on the same day gets the same id on every phone, so two
 * ushers who start "Sunday service" offline end up with one list, not two.
 */
export function gatheringId(title, heldOn) {
    const key = `${heldOn}|${title.trim().toLowerCase().replace(/\s+/g, ' ')}`;
    const part = (seed) => {
        let h = 0x811c9dc5 ^ seed;
        for (let i = 0; i < key.length; i++) {
            h ^= key.charCodeAt(i);
            h = Math.imul(h, 0x01000193);
        }
        h ^= h >>> 16;
        h = Math.imul(h, 0x85ebca6b);
        h ^= h >>> 13;
        h = Math.imul(h, 0xc2b2ae35);
        h ^= h >>> 16;
        return (h >>> 0).toString(16).padStart(8, '0');
    };
    const hex = part(1) + part(2) + part(3) + part(4);
    // Shaped like any other UUID (version 8: made from a name).
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-8${hex.slice(13, 16)}-${((parseInt(hex[16], 16) & 0x3) | 0x8).toString(16)}${hex.slice(17, 20)}-${hex.slice(20, 32)}`;
}

let syncTimer = null;

/** Wait for a pause in tapping before uploading, so a run of marks goes up together. */
function syncSoon() {
    clearTimeout(syncTimer);
    syncTimer = setTimeout(() => requestSync(), 1200);
}

function detailsOf(gathering) {
    return {
        title: gathering.title,
        held_on: gathering.held_on,
        ministry_id: gathering.ministry_id ?? null,
        service_id: gathering.service_id ?? null,
        // When it was started here, so a list started during a service still counts if it uploads later.
        started_at: gathering.created_at,
    };
}

/**
 * Add to this list's queued change: the details (when started here), this phone's own visitor
 * count (only when changed here), the marks made here, and keeping it open longer (when chosen
 * here). Each mark and the visitor count say when they were made: a service with set times
 * counts only what was done while it was open.
 */
async function queue(id, { details = null, visitorsMine = null, marks = {}, keepOpen = null }) {
    const earlier = await db.outbox
        .where('gathering_id')
        .equals(id)
        .filter((op) => op.type === 'gathering')
        .toArray();
    const merged = { details: null, visitors: null, visitors_mine: null, visitors_at: null, marks: {}, times: {}, keep_open: null };
    for (const op of earlier) {
        if (op.details) merged.details = op.details;
        if (op.visitors !== null && op.visitors !== undefined) merged.visitors = op.visitors;
        if (op.visitors_mine !== null && op.visitors_mine !== undefined) {
            merged.visitors_mine = op.visitors_mine;
            merged.visitors_at = op.visitors_at ?? null;
        }
        Object.assign(merged.marks, op.marks);
        Object.assign(merged.times, op.times ?? {});
        if (op.keep_open) merged.keep_open = op.keep_open;
    }
    const now = new Date().toISOString();
    if (details) merged.details = details;
    if (visitorsMine !== null) {
        merged.visitors_mine = visitorsMine;
        merged.visitors_at = now;
    }
    Object.assign(merged.marks, marks);
    for (const memberId of Object.keys(marks)) merged.times[memberId] = now;
    if (keepOpen) merged.keep_open = keepOpen;

    await db.outbox.bulkDelete(earlier.map((op) => op.seq));
    await db.outbox.add({
        type: 'gathering',
        gathering_id: id,
        details: merged.details,
        visitors: merged.visitors,
        visitors_mine: merged.visitors_mine,
        visitors_at: merged.visitors_at,
        marks: merged.marks,
        times: merged.times,
        keep_open: merged.keep_open,
        queued_at: now,
    });
}

/** The same list's id on every phone: a service's list is named by the service, not its name. */
export function listId({ title, held_on, service_id = null }) {
    return gatheringId(service_id ? `service:${service_id}` : title, held_on);
}

/**
 * Open the list for a service, starting it if no one has yet. Returns its id.
 * keepOpenUntil (a Date) also keeps it open until then: for someone allowed to, when it has closed.
 */
export async function startGathering({ title, held_on, ministry_id = null, service_id = null, keepOpenUntil = null }) {
    const id = listId({ title, held_on, service_id });
    // Started and kept open in one queued change, so the server never sees one without the other.
    const chosen = keepOpenUntil ? { until: keepOpenUntil.toISOString(), at: new Date().toISOString() } : null;
    let existed = false;
    await db.transaction('rw', db.gatherings, db.outbox, async () => {
        if (await db.gatherings.get(id)) {
            existed = true;
            return;
        }
        const gathering = {
            id,
            title: title.trim(),
            held_on,
            ministry_id,
            service_id,
            kept_open: chosen ? keptOpenBy(chosen) : null,
            visitor_count: 0,
            visitor_counts: {},
            present_ids: [],
            marked: {},
            markers: {},
            created_at: new Date().toISOString(),
            updated_at: new Date().toISOString(),
            deleted_at: null,
            _pending: true,
        };
        await db.gatherings.put(gathering);
        await queue(id, { details: detailsOf(gathering), keepOpen: chosen });
    });
    if (existed && keepOpenUntil) await keepOpen(id, keepOpenUntil);
    requestSync();
    return id;
}

/** How this phone shows a list it kept open, until the server's copy comes back. */
function keptOpenBy(chosen) {
    return { until: chosen.until, by: auth.user?.id ?? null, name: auth.user?.name ?? null, at: chosen.at };
}

/**
 * Keep a list open for marking until this time (a Date), after its service's end time. On this
 * phone at once, even offline; the server checks that this person may, and the latest choice wins.
 */
export async function keepOpen(id, until) {
    const chosen = { until: until.toISOString(), at: new Date().toISOString() };
    await db.transaction('rw', db.gatherings, db.outbox, async () => {
        if (!(await db.gatherings.get(id))) return;
        await db.gatherings.update(id, { kept_open: keptOpenBy(chosen), _pending: true });
        await queue(id, { keepOpen: chosen });
    });
    requestSync();
}

/** Who marked someone, as this phone knows it: { by (user id or null), at, name }. */
export function markOf(gathering, memberId) {
    const mark = gathering?.marked?.[memberId];
    if (!mark) return null;
    const [by, at] = mark;
    return { by, at, name: by ? (gathering.markers?.[by] ?? null) : null };
}

/**
 * Mark someone present, or undo it. Flips what is stored (not what the screen last
 * showed), so a quick double tap always ends where it started.
 *
 * Undoing a tap made on this phone sends "not mine any more": on the server it removes only a
 * mark you made, so if another usher marked them meanwhile, theirs stays. Unticking someone
 * this phone shows as marked by another usher (and never ticked here) is a real correction,
 * and removes their mark.
 */
export async function togglePresent(id, memberId) {
    const me = auth.user?.id ?? null;
    await db.transaction('rw', db.gatherings, db.outbox, db.meta, async () => {
        const gathering = await db.gatherings.get(id);
        if (!gathering) return;
        const ids = new Set(gathering.present_ids ?? []);
        const marked = { ...(gathering.marked ?? {}) };
        const markers = { ...(gathering.markers ?? {}) };
        // Who this phone ticked itself, per list. Kept apart from the list, which the server's copy replaces.
        const tickedHere = (await getMeta('ticked_here')) ?? {};
        const here = new Set(tickedHere[id] ?? []);
        let mark;
        if (ids.has(memberId)) {
            const by = marked[memberId]?.[0] ?? null;
            mark = !here.has(memberId) && by && by !== me ? 'theirs' : false;
            ids.delete(memberId);
            delete marked[memberId];
            here.delete(memberId);
        } else {
            mark = true;
            ids.add(memberId);
            marked[memberId] = [me, new Date().toISOString()];
            if (me) markers[me] = auth.user.name;
            here.add(memberId);
        }
        delete tickedHere[id];
        if (here.size) tickedHere[id] = [...here];
        // Only the most recent lists matter: a mistaken tap is undone within minutes.
        const keep = Object.keys(tickedHere).slice(-20);
        await setMeta('ticked_here', Object.fromEntries(keep.map((k) => [k, tickedHere[k]])));
        await db.gatherings.update(id, { present_ids: [...ids], marked, markers, _pending: true });
        await queue(id, { marks: { [memberId]: mark } });
    });
    syncSoon();
}

/**
 * Count visitors (people who aren't in the directory) up or down. This phone keeps its own
 * count, so taps on two phones add up; the total never goes below none.
 */
export async function changeVisitors(id, by) {
    const device = deviceId();
    await db.transaction('rw', db.gatherings, db.outbox, async () => {
        const gathering = await db.gatherings.get(id);
        if (!gathering) return;
        const total = gathering.visitor_count ?? 0;
        const step = Math.max(-total, by);
        if (!step) return;
        const counts = { ...(gathering.visitor_counts ?? {}) };
        const mine = (counts[device] ?? 0) + step;
        counts[device] = mine;
        await db.gatherings.update(id, { visitor_count: total + step, visitor_counts: counts, _pending: true });
        await queue(id, { visitorsMine: mine });
    });
    syncSoon();
}

/** Administrators only: remove a list, on every phone. */
export async function deleteGathering(id) {
    await db.transaction('rw', db.gatherings, db.outbox, async () => {
        const earlier = await db.outbox.where('gathering_id').equals(id).primaryKeys();
        await db.outbox.bulkDelete(earlier);
        await db.gatherings.delete(id);
        await db.outbox.add({ type: 'gathering-delete', gathering_id: id, queued_at: new Date().toISOString() });
    });
    requestSync();
}


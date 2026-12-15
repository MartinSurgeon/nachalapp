import { db } from './db';
import { requestSync } from './sync';

/*
  Taking attendance, on this phone first. Every tap is saved straight away and
  queued; the queue keeps one entry per list, holding only the marks made here,
  so two ushers marking the same service on different phones add up.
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
    };
}

/**
 * Add to this list's queued change: the details (when started here), the visitor
 * count (only when changed here, so phones don't reset each other's) and the marks made here.
 */
async function queue(id, { details = null, visitors = null, marks = {} }) {
    const earlier = await db.outbox
        .where('gathering_id')
        .equals(id)
        .filter((op) => op.type === 'gathering')
        .toArray();
    const merged = { details: null, visitors: null, marks: {} };
    for (const op of earlier) {
        if (op.details) merged.details = op.details;
        if (op.visitors !== null && op.visitors !== undefined) merged.visitors = op.visitors;
        Object.assign(merged.marks, op.marks);
    }
    if (details) merged.details = details;
    if (visitors !== null) merged.visitors = visitors;
    Object.assign(merged.marks, marks);

    await db.outbox.bulkDelete(earlier.map((op) => op.seq));
    await db.outbox.add({
        type: 'gathering',
        gathering_id: id,
        details: merged.details,
        visitors: merged.visitors,
        marks: merged.marks,
        queued_at: new Date().toISOString(),
    });
}

/** Open the list for a service, starting it if no one has yet. Returns its id. */
export async function startGathering({ title, held_on, ministry_id = null }) {
    const id = gatheringId(title, held_on);
    await db.transaction('rw', db.gatherings, db.outbox, async () => {
        if (await db.gatherings.get(id)) return;
        const gathering = {
            id,
            title: title.trim(),
            held_on,
            ministry_id,
            visitor_count: 0,
            present_ids: [],
            created_at: new Date().toISOString(),
            updated_at: new Date().toISOString(),
            deleted_at: null,
            _pending: true,
        };
        await db.gatherings.put(gathering);
        await queue(id, { details: detailsOf(gathering) });
    });
    requestSync();
    return id;
}

/**
 * Mark someone present, or undo it. Flips what is stored (not what the screen last
 * showed), so a quick double tap always ends where it started.
 */
export async function togglePresent(id, memberId) {
    await db.transaction('rw', db.gatherings, db.outbox, async () => {
        const gathering = await db.gatherings.get(id);
        if (!gathering) return;
        const ids = new Set(gathering.present_ids ?? []);
        const present = !ids.has(memberId);
        if (present) ids.add(memberId);
        else ids.delete(memberId);
        await db.gatherings.update(id, { present_ids: [...ids], _pending: true });
        await queue(id, { marks: { [memberId]: present } });
    });
    syncSoon();
}

/**
 * Count visitors (people who aren't in the directory) up or down. Adds to the stored
 * count, so quick taps all count even before the screen catches up.
 */
export async function changeVisitors(id, by) {
    await db.transaction('rw', db.gatherings, db.outbox, async () => {
        const gathering = await db.gatherings.get(id);
        if (!gathering) return;
        const visitor_count = Math.max(0, Math.min(100000, (gathering.visitor_count ?? 0) + by));
        await db.gatherings.update(id, { visitor_count, _pending: true });
        await queue(id, { visitors: visitor_count });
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


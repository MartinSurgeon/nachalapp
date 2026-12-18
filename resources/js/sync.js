import { reactive } from 'vue';
import { liveQuery } from 'dexie';
import { db, getMeta, setMeta } from './db';
import { http, isNetworkError, errorMessage } from './api';
import { auth, sessionExpired, setUser } from './auth';
import { deviceId } from './device';
import { formatDate, fullName } from './util';

/*
  Keeps this device and the server in step.
  1. Push: send each change in the outbox, oldest first. A change that fails
     because there is no connection stays queued for next time.
  2. Pull: download whatever changed on the server since the last sync.
*/
export const syncState = reactive({
    online: navigator.onLine,
    syncing: false,
    pending: 0,
    lastSync: null,
    error: null,
    rejected: [],
});

liveQuery(() => db.outbox.count()).subscribe({ next: (n) => (syncState.pending = n) });
liveQuery(() => getMeta('rejected')).subscribe({ next: (list) => (syncState.rejected = list ?? []) });
liveQuery(() => getMeta('last_sync')).subscribe({ next: (time) => (syncState.lastSync = time ?? null) });

let running = null;
let again = false;

/** Start a sync, or note that another is wanted once the current one ends. */
export function requestSync() {
    // Someone who signed in with a one-time code chooses a password first.
    if (!auth.user || auth.user.must_set_password) return Promise.resolve();
    if (running) {
        again = true;
        return running;
    }
    running = (async () => {
        do {
            again = false;
            await syncOnce();
        } while (again && auth.user && syncState.online);
    })().finally(() => {
        running = null;
    });
    return running;
}

async function syncOnce() {
    syncState.syncing = true;
    try {
        await pushOutbox();
        await pull();
        syncState.online = true;
        syncState.error = null;
    } catch (error) {
        if (isNetworkError(error)) {
            syncState.online = false;
        } else if (error.response?.status === 401) {
            sessionExpired();
        } else {
            syncState.error = errorMessage(error, 'The server had a problem, so syncing stopped. It will try again shortly.');
        }
    } finally {
        syncState.syncing = false;
    }
}

async function pushOutbox() {
    for (;;) {
        const op = await db.outbox.orderBy('seq').first();
        if (!op) return;
        await pushOp(op);
    }
}

async function pushOp(op) {
    try {
        if (op.type === 'delete') {
            await http.delete(`/members/${op.member_id}`);
            await db.outbox.delete(op.seq);
        } else if (op.type === 'upsert') {
            const { data } = await http.post(`/members/${op.member_id}`, await buildForm(op));
            await db.transaction('rw', db.outbox, db.members, db.photos, async () => {
                await db.outbox.delete(op.seq);
                // If the person was edited again meanwhile, keep that newer local version.
                const newer = await db.outbox.where('member_id').equals(op.member_id).count();
                if (!newer) {
                    await db.members.put(data.member);
                    await db.photos.delete(op.member_id);
                }
            });
        } else if (op.type === 'gathering') {
            // People added on this phone and marked present must reach the server first.
            const newPeople = await db.outbox
                .where('member_id')
                .anyOf(Object.keys(op.marks ?? {}))
                .filter((other) => other.type === 'upsert')
                .toArray();
            for (const other of newPeople) await pushOp(other);

            const { data } = await http.post(`/gatherings/${op.gathering_id}`, gatheringPayload(op));
            await db.transaction('rw', db.outbox, db.gatherings, async () => {
                await db.outbox.delete(op.seq);
                // More marks made meanwhile: keep this phone's version until they upload too.
                const newer = await db.outbox.where('gathering_id').equals(op.gathering_id).count();
                if (!newer) await db.gatherings.put(data.gathering);
            });
            if (data.late) await noteLate(op, data.late);
        } else if (op.type === 'gathering-delete') {
            await http.delete(`/gatherings/${op.gathering_id}`);
            await db.outbox.delete(op.seq);
        } else if (op.type === 'archive' || op.type === 'restore') {
            const { data } = op.type === 'archive'
                ? await http.post(`/members/${op.member_id}/archive`, { reason: op.reason, note: op.note ?? '' })
                : await http.delete(`/members/${op.member_id}/archive`);
            await db.transaction('rw', db.outbox, db.members, async () => {
                await db.outbox.delete(op.seq);
                const newer = await db.outbox.where('member_id').equals(op.member_id).count();
                if (!newer && data.member) await db.members.put(data.member);
            });
        } else if (op.type === 'note') {
            const { data } = await http.post(`/notes/${op.note_id}`, op.data);
            await db.transaction('rw', db.outbox, db.notes, async () => {
                await db.outbox.delete(op.seq);
                const newer = await db.outbox.where('note_id').equals(op.note_id).count();
                if (newer) return;
                // Removed on another phone meanwhile: the server says so, and it goes here too.
                if (data.note.deleted_at) await db.notes.delete(op.note_id);
                else await db.notes.put(data.note);
            });
        } else if (op.type === 'note-delete') {
            await http.delete(`/notes/${op.note_id}`);
            await db.outbox.delete(op.seq);
        } else {
            await db.outbox.delete(op.seq);
        }
    } catch (error) {
        const status = error.response?.status;
        if ([403, 404, 413, 422].includes(status)) {
            // The server refused this change; retrying won't help. Record it and move on.
            await rejectChange(op, errorMessage(error));
            return;
        }
        throw error;
    }
}

/**
 * The request body for a queued attendance change: details when set here, this phone's own
 * visitor count when changed here, the marks made here, and keeping the list open when chosen
 * here. A mark is true (here), false (undo my own mark) or 'theirs' (remove a mark this phone
 * showed as someone else's). Times are this phone's clock; sent_at lets the server put them
 * right if the clock is wrong.
 */
function gatheringPayload(op) {
    const mine = op.visitors_mine ?? null;
    return {
        sent_at: new Date().toISOString(),
        details_sent: Boolean(op.details),
        ...(op.details ?? {}),
        ...(mine !== null ? { device_id: deviceId(), visitors_mine: mine, ...(op.visitors_at ? { visitors_at: op.visitors_at } : {}) } : {}),
        // Queued by the app before this update: the whole count, as it was then.
        ...(mine === null && op.visitors !== null && op.visitors !== undefined ? { visitor_count: op.visitors } : {}),
        ...(op.keep_open ? { keep_open_until: op.keep_open.until, keep_open_at: op.keep_open.at } : {}),
        marks: Object.entries(op.marks ?? {}).map(([member_id, mark]) => ({
            member_id,
            present: mark === true,
            ...(mark === 'theirs' ? { theirs: true } : {}),
            ...(op.times?.[member_id] ? { at: op.times[member_id] } : {}),
        })),
    };
}

/**
 * Some marks reached the server after the list had closed (on a phone whose clock was wrong, or
 * one that missed being told it was kept open), so they weren't saved: say so on This phone.
 */
async function noteLate(op, count) {
    const gathering = await db.gatherings.get(op.gathering_id);
    const name = gathering ? `Attendance for ${gathering.title}, ${formatDate(gathering.held_on)}` : 'An attendance list';
    const list = (await getMeta('rejected')) ?? [];
    list.push({
        name,
        action: 'gathering',
        message: `${count === 1 ? '1 mark was' : `${count} marks were`} made after it closed for marking, so ${count === 1 ? "it wasn't" : "they weren't"} saved. An administrator can add them.`,
        at: new Date().toISOString(),
    });
    await setMeta('rejected', list.slice(-20));
}

async function buildForm(op) {
    const form = new FormData();
    const data = op.data;
    for (const key of ['first_name', 'last_name', 'gender', 'date_of_birth', 'phone', 'email']) {
        form.append(key, data[key] ?? '');
    }
    // Where they live. A change queued by an older version of the app has only the typed place:
    // the server finds that area (or adds it), and leaves directions and digital address alone.
    if ('area_id' in data) form.append('area_id', data.area_id ?? '');
    else form.append('location', data.location ?? '');
    for (const key of ['directions', 'digital_address']) {
        if (key in data) form.append(key, data[key] ?? '');
    }
    // Changes queued before titles existed have no title_id: leave the person's title as it is.
    if ('title_id' in data) {
        form.append('title_id', data.title_id ?? '');
    }
    for (const id of data.ministry_ids ?? []) {
        form.append('ministry_ids[]', id);
    }
    // Services go only when they were changed, so this edit can't undo an administrator's change.
    if (op.services_changed) {
        form.append('services_sent', '1');
        for (const id of data.service_ids ?? []) form.append('service_ids[]', id);
    }
    // Family links go only when they were changed, so this edit can't undo links made on another phone.
    if (op.relatives_changed) {
        form.append('relatives_sent', '1');
        (data.relatives ?? []).forEach((link, i) => {
            form.append(`relatives[${i}][member_id]`, link.member_id);
            form.append(`relatives[${i}][kind]`, link.kind);
        });
    }
    if (op.remove_photo) {
        form.append('remove_photo', '1');
    }
    if (op.has_photo) {
        const photo = await db.photos.get(op.member_id);
        if (photo?.blob) form.append('photo', photo.blob, 'photo.jpg');
    }
    return form;
}

async function rejectChange(op, message) {
    let name;
    if (op.note_id) {
        const member = await db.members.get(op.data?.member_id ?? op.member_id);
        name = member ? `A note about ${fullName(member)}` : 'A note';
    } else if (op.gathering_id) {
        const gathering = await db.gatherings.get(op.gathering_id);
        name = gathering ? `Attendance for ${gathering.title}, ${formatDate(gathering.held_on)}` : 'An attendance list';
    } else {
        const member = await db.members.get(op.member_id);
        name = member ? fullName(member) : 'A member';
    }
    await db.transaction('rw', db.outbox, db.photos, db.meta, async () => {
        await db.outbox.delete(op.seq);
        if (op.member_id) {
            const newer = await db.outbox.where('member_id').equals(op.member_id).count();
            if (!newer) await db.photos.delete(op.member_id);
        }
        const list = (await getMeta('rejected')) ?? [];
        list.push({
            name,
            action: op.type,
            message,
            at: new Date().toISOString(),
        });
        await setMeta('rejected', list.slice(-20));
        // Download everything again so this device matches the server.
        await setMeta('needs_full_pull', true);
    });
}

export function dismissRejected() {
    return setMeta('rejected', []);
}

async function pull() {
    const full = (await getMeta('needs_full_pull')) || !(await getMeta('last_sync'));
    const since = full ? null : await getMeta('last_sync');
    // Which people this phone may hold. A ministry leader's changes when their ministry does;
    // the server then sends everything again, and anyone they may no longer see is removed.
    const scope = await getMeta('scope');
    const params = since ? { since, ...(scope ? { scope } : {}) } : {};
    const { data } = await http.get('/sync', { params });

    const photoUrls = [];

    await db.transaction('rw', db.members, db.ministries, db.titles, db.areas, db.services, db.gatherings, db.notes, db.outbox, db.meta, async () => {
        // People and attendance lists with unsent local changes keep the local version until it uploads.
        const queued = await db.outbox.toArray();
        const pendingIds = new Set(queued.map((op) => op.member_id).filter(Boolean));
        const pendingGatherings = new Set(queued.map((op) => op.gathering_id).filter(Boolean));
        const pendingNotes = new Set(queued.map((op) => op.note_id).filter(Boolean));

        const gatherings = (data.gatherings ?? []).filter((g) => !pendingGatherings.has(g.id));
        await db.gatherings.bulkPut(gatherings.filter((g) => !g.deleted_at));
        await db.gatherings.bulkDelete(gatherings.filter((g) => g.deleted_at).map((g) => g.id));

        const putMembers = [];
        const deleteMembers = [];
        for (const member of data.members) {
            if (pendingIds.has(member.id)) continue;
            if (member.deleted_at) {
                deleteMembers.push(member.id);
            } else {
                putMembers.push(member);
                if (member.photo_url) photoUrls.push(member.photo_url);
            }
        }
        await db.members.bulkPut(putMembers);
        await db.members.bulkDelete(deleteMembers);
        // Notes about someone deleted go with them.
        if (deleteMembers.length) await db.notes.where('member_id').anyOf(deleteMembers).delete();

        const notes = (data.notes ?? []).filter((n) => !pendingNotes.has(n.id));
        await db.notes.bulkPut(notes.filter((n) => !n.deleted_at));
        await db.notes.bulkDelete(notes.filter((n) => n.deleted_at).map((n) => n.id));

        await db.ministries.bulkPut(data.ministries.filter((m) => !m.deleted_at));
        await db.ministries.bulkDelete(data.ministries.filter((m) => m.deleted_at).map((m) => m.id));

        const titles = data.titles ?? [];
        await db.titles.bulkPut(titles.filter((t) => !t.deleted_at));
        await db.titles.bulkDelete(titles.filter((t) => t.deleted_at).map((t) => t.id));

        const services = data.services ?? [];
        await db.services.bulkPut(services.filter((s) => !s.deleted_at));
        await db.services.bulkDelete(services.filter((s) => s.deleted_at).map((s) => s.id));

        const areas = data.areas ?? [];
        const goneAreas = areas.filter((a) => a.deleted_at);
        await db.areas.bulkPut(areas.filter((a) => !a.deleted_at));
        await db.areas.bulkDelete(goneAreas.map((a) => a.id));
        // People on this phone in an area that was merged move with it, unsent changes included.
        // The server does the same when those changes upload.
        const mergedInto = new Map(goneAreas.filter((a) => a.merged_into_id).map((a) => [a.id, a.merged_into_id]));
        if (mergedInto.size) {
            await db.members
                .filter((m) => mergedInto.has(m.area_id))
                .modify((m) => {
                    m.area_id = mergedInto.get(m.area_id);
                });
        }

        if (data.full) {
            // Remove anything this device has that the server no longer does.
            const serverMembers = new Set(data.members.map((m) => m.id));
            const staleMembers = (await db.members.toCollection().primaryKeys()).filter(
                (id) => !serverMembers.has(id) && !pendingIds.has(id),
            );
            await db.members.bulkDelete(staleMembers);

            if (data.notes) {
                const serverNotes = new Set(data.notes.map((n) => n.id));
                const staleNotes = (await db.notes.toCollection().primaryKeys()).filter(
                    (id) => !serverNotes.has(id) && !pendingNotes.has(id),
                );
                await db.notes.bulkDelete(staleNotes);
            }

            const serverMinistries = new Set(data.ministries.map((m) => m.id));
            const staleMinistries = (await db.ministries.toCollection().primaryKeys()).filter(
                (id) => !serverMinistries.has(id),
            );
            await db.ministries.bulkDelete(staleMinistries);

            if (data.titles) {
                const serverTitles = new Set(data.titles.map((t) => t.id));
                const staleTitles = (await db.titles.toCollection().primaryKeys()).filter((id) => !serverTitles.has(id));
                await db.titles.bulkDelete(staleTitles);
            }

            if (data.services) {
                const serverServices = new Set(data.services.map((s) => s.id));
                const staleServices = (await db.services.toCollection().primaryKeys()).filter((id) => !serverServices.has(id));
                await db.services.bulkDelete(staleServices);
            }

            if (data.areas) {
                const serverAreas = new Set(data.areas.map((a) => a.id));
                const staleAreas = (await db.areas.toCollection().primaryKeys()).filter((id) => !serverAreas.has(id));
                await db.areas.bulkDelete(staleAreas);
            }

            const serverGatherings = new Set((data.gatherings ?? []).map((g) => g.id));
            const staleGatherings = (await db.gatherings.toCollection().primaryKeys()).filter(
                (id) => !serverGatherings.has(id) && !pendingGatherings.has(id),
            );
            await db.gatherings.bulkDelete(staleGatherings);
        }

        await setMeta('last_sync', data.server_time);
        if (data.scope) await setMeta('scope', data.scope);
        // Picks up permissions an administrator changed since this phone last synced.
        if (data.user && data.user.id === auth.user?.id) setUser(data.user);
        await setMeta('options', data.options);
        // When the last nightly backup was made. Only administrators are told; for anyone else it's null.
        await setMeta('backup', data.backup ? { ...data.backup, checked_at: data.server_time } : null);
        await setMeta('needs_full_pull', false);
    });

    warmPhotos(photoUrls);
}

/** Download photos now, so the service worker has them for offline use. */
function warmPhotos(urls) {
    const queue = [...urls];
    const worker = async () => {
        while (queue.length) {
            const url = queue.shift();
            try {
                await fetch(url, { credentials: 'same-origin' });
            } catch {
                return; // Offline again: stop; the next sync tries again.
            }
        }
    };
    for (let i = 0; i < 3; i++) worker();
}

let started = false;

/** Sync when the connection returns, when the app comes back to the front, and every minute. */
export function startAutoSync() {
    if (started) return;
    started = true;

    window.addEventListener('online', () => {
        syncState.online = true;
        requestSync();
    });
    window.addEventListener('offline', () => {
        syncState.online = false;
    });
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') requestSync();
    });
    setInterval(() => {
        if (document.visibilityState === 'visible') requestSync();
    }, 60_000);
}

import { db, getMeta } from './db';
import { requestSync } from './sync';
import { uuid } from './util';
import { DEFAULT_RELATIVES, inverseOf } from './relatives';

const FIELDS = ['title_id', 'first_name', 'last_name', 'gender', 'date_of_birth', 'area_id', 'directions', 'digital_address', 'phone', 'email'];

/**
 * Save a member on this device straight away, and queue the change for upload.
 * Works the same online and offline; returns the member's id.
 *
 * @param {object} input   the form fields (with id when editing), ministry_ids and relatives
 * @param {object} changes { photo: Blob|null, removePhoto: boolean, relativesChanged: boolean, servicesChanged: boolean }
 */
export async function saveMember(input, { photo = null, removePhoto = false, relativesChanged = false, servicesChanged = false } = {}) {
    const id = input.id || uuid();
    const now = new Date().toISOString();
    const kinds = (await getMeta('options'))?.relatives ?? DEFAULT_RELATIVES;

    const data = {
        ministry_ids: [...(input.ministry_ids ?? [])].map(Number),
        relatives: (input.relatives ?? [])
            .filter((link) => link.member_id && link.member_id !== id)
            .map(({ member_id, kind }) => ({ member_id, kind })),
    };
    for (const key of FIELDS) {
        const value = typeof input[key] === 'string' ? input[key].trim() : input[key];
        data[key] = value === '' || value === undefined ? null : value;
    }
    // A place not in the list of areas yet (or a record from before areas): send the name as
    // typed. The server puts them in the area with that name, adding it if there's none.
    const newArea = data.area_id === null ? (input.new_area ?? '').trim() : '';
    if (newArea) {
        delete data.area_id;
        data.location = newArea;
    }

    await db.transaction('rw', db.members, db.outbox, db.photos, async () => {
        const existing = await db.members.get(id);

        // Merge with any earlier unsent edit of this person, so only one upload is needed.
        const earlier = await db.outbox
            .where('member_id')
            .equals(id)
            .filter((op) => op.type === 'upsert')
            .toArray();

        let hasPhoto = Boolean(photo);
        let remove = removePhoto;
        if (!photo && !removePhoto) {
            hasPhoto = earlier.some((op) => op.has_photo);
            remove = !hasPhoto && earlier.some((op) => op.remove_photo);
        }
        const sendRelatives = relativesChanged || earlier.some((op) => op.relatives_changed);
        // Services go only when changed on this phone, here or in an earlier unsent edit.
        const earlierServices = earlier.filter((op) => op.services_changed).at(-1);
        if (servicesChanged) data.service_ids = [...(input.service_ids ?? [])].map(Number).sort((a, b) => a - b);
        else if (earlierServices) data.service_ids = earlierServices.data.service_ids ?? [];
        await db.outbox.bulkDelete(earlier.map((op) => op.seq));

        if (photo) {
            await db.photos.put({ member_id: id, blob: photo, saved_at: now });
        } else if (removePhoto) {
            await db.photos.delete(id);
        }

        await db.outbox.add({
            type: 'upsert',
            member_id: id,
            data,
            has_photo: hasPhoto,
            remove_photo: remove,
            relatives_changed: sendRelatives,
            services_changed: servicesChanged || Boolean(earlierServices),
            queued_at: now,
        });

        const record = {
            ...(existing ?? {}),
            ...data,
            id,
            photo_url: removePhoto ? null : (existing?.photo_url ?? null),
            created_at: existing?.created_at ?? now,
            updated_at: now,
            deleted_at: null,
            _pending: true,
        };
        // Until the server answers, the typed place is what this phone shows for them.
        if (newArea) delete record.area_id;
        await db.members.put(record);

        // Show the link on the other person too, straight away. The server does the
        // same when the change uploads, and sends their updated record back.
        if (relativesChanged) {
            const before = existing?.relatives ?? [];
            const affected = new Set([...before, ...data.relatives].map((link) => link.member_id));
            for (const relativeId of affected) {
                const link = data.relatives.find((l) => l.member_id === relativeId);
                await mirrorLink(relativeId, id, link ? inverseOf(link.kind, kinds) : null);
            }
        }
    });

    requestSync();
    return id;
}

/** Change (blob) or remove (null) just the photo, keeping everything else about them. */
export function setMemberPhoto(member, blob) {
    return saveMember({ ...member }, { photo: blob, removePhoto: !blob });
}

/** Remove a member on this device and queue the deletion for upload. */
export async function deleteMember(id) {
    await db.transaction('rw', db.members, db.outbox, db.photos, async () => {
        const member = await db.members.get(id);
        const earlier = await db.outbox.where('member_id').equals(id).primaryKeys();
        await db.outbox.bulkDelete(earlier);
        await db.photos.delete(id);
        await db.members.delete(id);
        for (const link of member?.relatives ?? []) {
            await mirrorLink(link.member_id, id, null);
        }
        await db.outbox.add({ type: 'delete', member_id: id, queued_at: new Date().toISOString() });
    });

    requestSync();
}

/** Set (or with kind null, remove) what memberId is to relativeId, on relativeId's local record. */
async function mirrorLink(relativeId, memberId, kind) {
    const relative = await db.members.get(relativeId);
    if (!relative) return;
    const links = (relative.relatives ?? []).filter((l) => l.member_id !== memberId);
    if (kind) links.push({ member_id: memberId, kind });
    await db.members.update(relativeId, { relatives: links });
}

/** Everyone still on the lists: archived people are left out (they have their own page). */
export function activeMembers() {
    return db.members.filter((m) => !m.archived_at).toArray();
}

/**
 * Take someone off the lists, on this device straight away, and queue it for upload.
 * Nothing about them is lost; restoreMember brings them back.
 *
 * @param {object} member
 * @param {{ reason: string, note?: string, byName?: string }} details
 */
export async function archiveMember(member, { reason, note = '', byName = null }) {
    const now = new Date().toISOString();
    await db.transaction('rw', db.members, db.outbox, async () => {
        await dropQueued(member.id, ['archive', 'restore']);
        await db.outbox.add({ type: 'archive', member_id: member.id, reason, note: note.trim(), queued_at: now });
        await db.members.update(member.id, {
            archived_at: now,
            archive_reason: reason,
            archive_note: note.trim() || null,
            archived_by_name: byName,
        });
    });
    requestSync();
}

/** Bring an archived person back onto the lists. */
export async function restoreMember(member) {
    const now = new Date().toISOString();
    await db.transaction('rw', db.members, db.outbox, async () => {
        // Archived and brought back before either reached the server: nothing to send.
        const undone = await dropQueued(member.id, ['archive']);
        if (!undone) {
            await dropQueued(member.id, ['restore']);
            await db.outbox.add({ type: 'restore', member_id: member.id, queued_at: now });
        }
        await db.members.update(member.id, {
            archived_at: null,
            archive_reason: null,
            archive_note: null,
            archived_by_name: null,
        });
    });
    requestSync();
}

/** Removes queued changes of these types for one person; returns how many there were. */
async function dropQueued(memberId, types) {
    const seqs = await db.outbox
        .where('member_id')
        .equals(memberId)
        .filter((op) => types.includes(op.type))
        .primaryKeys();
    await db.outbox.bulkDelete(seqs);
    return seqs.length;
}

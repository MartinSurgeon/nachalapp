import { db } from './db';
import { requestSync } from './sync';
import { uuid } from './util';
import { auth } from './auth';

/*
  Follow-up notes: what happened when someone called or visited a member.
  Saved on this device straight away (offline too) and uploaded in order.
*/

/** Suggested reasons, used until the first sync brings the list from the server. */
export const DEFAULT_NOTE_REASONS = [
    'Sick',
    'Travelled',
    'Working on Sundays',
    'Family matters',
    'Bereaved',
    'Moved away',
    'No answer',
    'Will come on Sunday',
];

/**
 * Write a new note (no id) or change your own.
 *
 * @param {{ id?: string, member_id: string, reason?: string, body?: string, confidential?: boolean, contacted_on?: string }} input
 */
export async function saveNote(input) {
    const id = input.id || uuid();
    const now = new Date().toISOString();
    const data = {
        member_id: input.member_id,
        reason: input.reason?.trim() || null,
        body: input.body?.trim() || null,
        confidential: Boolean(input.confidential),
        contacted_on: input.contacted_on || now.slice(0, 10),
    };

    await db.transaction('rw', db.notes, db.outbox, async () => {
        const existing = await db.notes.get(id);
        // Only the latest version of a note needs to go up.
        const earlier = await db.outbox.where('note_id').equals(id).filter((op) => op.type === 'note').primaryKeys();
        await db.outbox.bulkDelete(earlier);
        await db.outbox.add({ type: 'note', note_id: id, member_id: data.member_id, data, queued_at: now });
        await db.notes.put({
            kind: 'note',
            author_id: auth.user?.id ?? null,
            author_name: auth.user?.name ?? '',
            created_at: now,
            ...(existing ?? {}),
            ...data,
            id,
            updated_at: now,
            deleted_at: null,
            _pending: true,
        });
    });
    requestSync();
    return id;
}

export async function deleteNote(note) {
    await db.transaction('rw', db.notes, db.outbox, async () => {
        const earlier = await db.outbox.where('note_id').equals(note.id).primaryKeys();
        await db.outbox.bulkDelete(earlier);
        await db.notes.delete(note.id);
        // Sent even if the note never uploaded: removing a note the server doesn't have is harmless.
        await db.outbox.add({ type: 'note-delete', note_id: note.id, queued_at: new Date().toISOString() });
    });
    requestSync();
}

/** Whether the signed-in person may change (only the writer) or remove (writer or administrator) a note. */
export function noteRights(note, user = auth.user) {
    const mine = user && note.author_id !== null && Number(note.author_id) === Number(user.id);
    return {
        edit: Boolean(mine && note.kind === 'note'),
        remove: Boolean(mine || user?.can?.manage),
    };
}

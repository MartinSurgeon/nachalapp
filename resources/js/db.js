import Dexie from 'dexie';

/*
  The copy of the directory kept on this device (IndexedDB), so the app
  works without internet.

  members     people, as the server sends them, plus _pending while a local change is unsent
  ministries  the ministry list
  titles      titles such as Reverend (Rev.)
  outbox      changes made on this device, waiting to upload, in order
  photos      photos chosen on this device that have not uploaded yet
  meta        last sync time, form options, rejected changes
  gatherings  attendance lists: one service or meeting on one day, with present_ids
  notes       follow-up notes about members ("Called her: she's been sick")
  areas       areas where members live, such as Adenta
  services    services and churches whose attendance is taken (First service, K church),
              with their ministries and ushers; members carry service_ids
*/
export const db = new Dexie('nachal');

db.version(1).stores({
    members: 'id, first_name, *ministry_ids',
    ministries: 'id, name',
    outbox: '++seq, member_id',
    photos: 'member_id',
    meta: 'key',
});

// Attendance. present_ids is indexed so a person's attendance can be looked up quickly.
db.version(2).stores({
    outbox: '++seq, member_id, gathering_id',
    gatherings: 'id, held_on, *present_ids',
});

// Titles such as Reverend; members carry a title_id.
// The first sync after this update downloads everything once, so titles created before it arrive.
db.version(3)
    .stores({
        titles: 'id',
    })
    .upgrade((tx) => tx.table('meta').put({ key: 'needs_full_pull', value: true }));

// Follow-up notes, and archiving. Downloads everything once, for the new fields.
db.version(4)
    .stores({
        notes: 'id, member_id',
        outbox: '++seq, member_id, gathering_id, note_id',
    })
    .upgrade((tx) => tx.table('meta').put({ key: 'needs_full_pull', value: true }));

// Areas where members live; members carry an area_id, directions and a digital address.
// Downloads everything once, for the new fields.
db.version(5)
    .stores({
        areas: 'id',
    })
    .upgrade((tx) => tx.table('meta').put({ key: 'needs_full_pull', value: true }));

// Services and churches, who marked whom, and each phone's own visitor count.
// Downloads everything once, for the new fields.
db.version(6)
    .stores({
        services: 'id, parent_id',
    })
    .upgrade((tx) => tx.table('meta').put({ key: 'needs_full_pull', value: true }));

export async function getMeta(key) {
    return (await db.meta.get(key))?.value;
}

export function setMeta(key, value) {
    return db.meta.put({ key, value });
}

/** Removes everything this device holds: used when signing out. */
export async function wipeLocalData() {
    await db.transaction('rw', db.tables, () => Promise.all(db.tables.map((table) => table.clear())));
    if ('caches' in window) {
        await caches.delete('nachal-photos').catch(() => {});
    }
}

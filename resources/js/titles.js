import { liveQuery } from 'dexie';
import { db } from './db';
import { http } from './api';
import { setTitles } from './title-store';

/*
  Titles such as Reverend. Like ministries, changes go straight to the server (they need a
  connection) and are then copied into this device's directory.
*/

// Keep the in-memory list (title-store.js) in step with this device's copy.
liveQuery(() => db.titles.orderBy('id').toArray()).subscribe({
    next: setTitles,
    error: () => {},
});

export async function createTitle(fields) {
    const { data } = await http.post('/titles', fields);
    await db.titles.put(data.title);
    return data.title;
}

export async function updateTitle(id, fields) {
    const { data } = await http.put(`/titles/${id}`, fields);
    await db.titles.put(data.title);
    return data.title;
}

export async function deleteTitle(id) {
    await http.delete(`/titles/${id}`);
    await db.transaction('rw', db.titles, db.members, async () => {
        await db.titles.delete(id);
        await db.members
            .filter((member) => member.title_id === id)
            .modify((member) => {
                member.title_id = null;
            });
    });
}

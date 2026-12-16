import { liveQuery } from 'dexie';
import { db } from './db';
import { http } from './api';
import { setAreas } from './area-store';

/*
  Areas where members live. Like titles, changes go straight to the server (they need a
  connection) and are then copied into this device's directory.
*/

// Keep the in-memory list (area-store.js) in step with this device's copy.
liveQuery(() => db.areas.toArray()).subscribe({
    next: setAreas,
    error: () => {},
});

export async function createArea(name) {
    const { data } = await http.post('/areas', { name });
    await db.areas.put(data.area);
    return data.area;
}

export async function renameArea(id, name) {
    const { data } = await http.put(`/areas/${id}`, { name });
    await db.areas.put(data.area);
    return data.area;
}

/** Everyone in one area moves into another, and the first comes off the list. */
export async function mergeArea(id, intoId) {
    const { data } = await http.post(`/areas/${id}/merge`, { into: intoId });
    const into = data.area;
    await db.transaction('rw', db.areas, db.members, async () => {
        await db.areas.delete(id);
        if (into) await db.areas.put(into);
        await db.members
            .filter((member) => member.area_id === id)
            .modify((member) => {
                member.area_id = into?.id ?? null;
            });
    });
    return into;
}

export async function deleteArea(id) {
    await http.delete(`/areas/${id}`);
    await db.transaction('rw', db.areas, db.members, async () => {
        await db.areas.delete(id);
        await db.members
            .filter((member) => member.area_id === id)
            .modify((member) => {
                member.area_id = null;
            });
    });
}

import { db } from './db';
import { http } from './api';

/*
  Ministry changes go straight to the server (they need a connection) and are
  then copied into this device's directory.
*/

export async function createMinistry(name) {
    const { data } = await http.post('/ministries', { name });
    await db.ministries.put(data.ministry);
    return data.ministry;
}

export async function renameMinistry(id, name) {
    const { data } = await http.put(`/ministries/${id}`, { name });
    await db.ministries.put(data.ministry);
    return data.ministry;
}

export async function deleteMinistry(id) {
    await http.delete(`/ministries/${id}`);
    await db.transaction('rw', db.ministries, db.members, async () => {
        await db.ministries.delete(id);
        await db.members
            .where('ministry_ids')
            .equals(id)
            .modify((member) => {
                member.ministry_ids = member.ministry_ids.filter((x) => x !== id);
            });
    });
}

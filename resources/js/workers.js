import { http } from './api';

/*
  The people who can sign in. Managed online only: adding someone gives back a
  one-time sign-in code that the administrator passes on to them.
*/
/** Everyone who can sign in, and the permissions an administrator can switch on for a worker. */
export async function listWorkers() {
    const { data } = await http.get('/workers');
    return data; // { workers, permissions: [{ key, label, hint, default }] }
}

export async function addWorker(fields) {
    const { data } = await http.post('/workers', fields);
    return data; // { worker, code }
}

export async function updateWorker(id, fields) {
    const { data } = await http.put(`/workers/${id}`, fields);
    return data.worker;
}

export async function newCode(id) {
    const { data } = await http.post(`/workers/${id}/code`);
    return data; // { worker, code }
}

export async function removeWorker(id) {
    await http.delete(`/workers/${id}`);
}

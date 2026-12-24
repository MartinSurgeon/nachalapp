import { reactive } from 'vue';
import { http } from './api';
import { wipeLocalData } from './db';

const USER_KEY = 'nachal.user';
const LAST_USER_KEY = 'nachal.lastUserId';

function cachedUser() {
    try {
        return JSON.parse(localStorage.getItem(USER_KEY));
    } catch {
        return null;
    }
}

/*
  The signed-in person. Kept in localStorage so the app opens offline
  straight into the directory without asking to sign in again.
*/
export const auth = reactive({
    user: cachedUser(),
    expired: false,
});

export function setUser(user) {
    auth.user = user;
    auth.expired = false;
    localStorage.setItem(USER_KEY, JSON.stringify(user));
    localStorage.setItem(LAST_USER_KEY, String(user.id));
}

/**
 * Whether the signed-in person may do something: 'manage' (administrators), or a
 * permission an administrator can switch on for a worker or ministry leader:
 * 'take_attendance', 'edit_members', 'add_members', 'send_messages',
 * 'manage_ministries', 'archive_members', 'keep_open'. The server checks again; this only
 * hides buttons that wouldn't work.
 */
export function can(ability) {
    const user = auth.user;
    if (!user) return false;
    if (user.can) return Boolean(user.can[ability]);
    // Saved on this phone before permissions existed: administrators could do everything, workers take attendance.
    return Boolean(user.can_manage) || ability === 'take_attendance';
}

/** Refresh the user's details; offline, keep the copy we have. */
export async function verifySession() {
    try {
        const { data } = await http.get('/me');
        setUser(data.user);
    } catch (error) {
        if (error.response?.status === 401) sessionExpired();
    }
}

/**
 * The server no longer recognises this device. Keep the local copy and any
 * unsent changes: they upload once the same person signs in again.
 */
export function sessionExpired() {
    auth.user = null;
    auth.expired = true;
    localStorage.removeItem(USER_KEY);
}

/** Choose a password (after signing in with a one-time code) or change it. */
export async function changePassword(fields) {
    const { data } = await http.put('/password', fields);
    setUser(data.user);
}

/** Change the signed-in administrator's own name and sign-in number (which needs their password). */
export async function updateProfile(fields) {
    const { data } = await http.put('/profile', fields);
    setUser(data.user);
}

export async function login(phone, password, remember) {
    const { data } = await http.post('/login', { phone, password, remember });

    // A different person on this device: don't show them the last person's data.
    const lastUserId = localStorage.getItem(LAST_USER_KEY);
    if (lastUserId && lastUserId !== String(data.user.id)) {
        await wipeLocalData();
    }

    setUser(data.user);

    // Ask the browser not to clear the offline copy when space runs low.
    navigator.storage?.persist?.().catch(() => {});
}

export async function logout() {
    try {
        await http.post('/logout');
    } catch {
        // Offline: still clear this device.
    }
    await wipeLocalData();
    localStorage.removeItem(USER_KEY);
    localStorage.removeItem(LAST_USER_KEY);
    auth.expired = false;
    auth.user = null;
}

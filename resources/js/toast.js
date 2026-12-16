import { reactive } from 'vue';

export const toasts = reactive([]);
let nextId = 0;

/**
 * Show a short message at the bottom of the screen. With an action (such as Undo),
 * it stays a little longer so there is time to tap it.
 *
 * @param {string} message
 * @param {{ tone?: string, timeout?: number, action?: { label: string, run: Function } }} options
 */
export function toast(message, { tone = 'neutral', timeout, action = null } = {}) {
    const id = ++nextId;
    toasts.push({ id, message, tone, action });
    setTimeout(() => dismissToast(id), timeout ?? (action ? 7000 : 3500));
    return id;
}

export function dismissToast(id) {
    const index = toasts.findIndex((t) => t.id === id);
    if (index >= 0) toasts.splice(index, 1);
}

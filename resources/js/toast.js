import { reactive } from 'vue';

export const toasts = reactive([]);
let nextId = 0;

/** Show a short message at the bottom of the screen. */
export function toast(message, { tone = 'neutral', timeout = 3500 } = {}) {
    const id = ++nextId;
    toasts.push({ id, message, tone });
    setTimeout(() => {
        const index = toasts.findIndex((t) => t.id === id);
        if (index >= 0) toasts.splice(index, 1);
    }, timeout);
}

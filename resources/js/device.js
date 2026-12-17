import { uuid } from './util';

const KEY = 'nachal.device';

/**
 * This phone's own name tag, made once. Each phone sends its own visitor count under it, and
 * the server adds the phones' counts together, so two ushers counting at two doors add up.
 */
export function deviceId() {
    let id = localStorage.getItem(KEY);
    if (!id) {
        id = uuid();
        localStorage.setItem(KEY, id);
    }
    return id;
}

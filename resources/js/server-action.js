import { ref } from 'vue';
import { errorMessage, isNetworkError } from './api';

/**
 * For pages whose changes go straight to the server: runs one, with `busy` while it's on its way
 * and a sentence in `error` when it fails. Gives back what the change returned, or null.
 *
 * @param {string} offline what to say when the server can't be reached
 */
export function useServerAction(offline) {
    const busy = ref(false);
    const error = ref('');

    async function run(action, fallback) {
        error.value = '';
        busy.value = true;
        try {
            return await action();
        } catch (e) {
            error.value = isNetworkError(e) ? offline : errorMessage(e, fallback);
            return null;
        } finally {
            busy.value = false;
        }
    }

    return { busy, error, run };
}

import axios from 'axios';

/*
  Talks to Laravel on the same domain with the session cookie.
  Axios copies the XSRF-TOKEN cookie into a header, which Laravel checks.
*/
export const http = axios.create({
    baseURL: '/api',
    withCredentials: true,
    timeout: 30000,
    headers: {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    },
});

// A 419 means the CSRF token expired: fetch a fresh one and try once more.
http.interceptors.response.use(undefined, async (error) => {
    const { config, response } = error;
    if (response?.status === 419 && config && !config._retried) {
        config._retried = true;
        await http.get('/csrf');
        return http(config);
    }
    throw error;
});

/** True when the server could not be reached at all (offline, timeout, DNS). */
export function isNetworkError(error) {
    return !error?.response;
}

/** A sentence to show the person, taken from Laravel's response when there is one. */
export function errorMessage(error, fallback = 'Something went wrong on the server. Try again in a moment.') {
    if (isNetworkError(error)) {
        return "Can't reach the server. Check your internet connection and try again.";
    }
    const { status, data } = error.response;
    if (status === 429) return 'Too many attempts. Wait a minute, then try again.';
    if (status === 403) {
        return data?.message && data.message !== 'This action is unauthorized.' ? data.message : 'Only administrators can do that.';
    }
    if (data?.errors) return Object.values(data.errors)[0]?.[0] ?? fallback;
    if (status < 500 && data?.message) return data.message;
    return fallback;
}

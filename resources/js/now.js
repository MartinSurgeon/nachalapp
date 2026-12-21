import { onBeforeUnmount, ref } from 'vue';

/**
 * The time now, kept up to date every second while visible and refreshed straight away when
 * returning from the background, so On now and open/closed states end right on time.
 */
export function useNow(every = 1_000) {
    const now = ref(new Date());
    const refresh = () => {
        if (document.visibilityState === 'visible') now.value = new Date();
    };
    const wake = () => {
        now.value = new Date();
    };
    const timer = setInterval(refresh, every);
    document.addEventListener('visibilitychange', refresh);
    window.addEventListener('focus', wake);
    window.addEventListener('pageshow', wake);
    onBeforeUnmount(() => {
        clearInterval(timer);
        document.removeEventListener('visibilitychange', refresh);
        window.removeEventListener('focus', wake);
        window.removeEventListener('pageshow', wake);
    });
    return now;
}

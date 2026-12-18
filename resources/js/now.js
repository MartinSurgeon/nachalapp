import { onBeforeUnmount, ref } from 'vue';

/** The time now, kept up to date every half minute, so lists open and close on screen by themselves. */
export function useNow(every = 30_000) {
    const now = ref(new Date());
    const timer = setInterval(() => (now.value = new Date()), every);
    onBeforeUnmount(() => clearInterval(timer));
    return now;
}

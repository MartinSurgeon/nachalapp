import { onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';

/*
  A reminder opens the very thing to do, not just the page it's on: /services/3?go=times opens the
  days and times. The page calls this with what it can open; `go` is taken off the address, so Back
  or a refresh doesn't open it again.
*/
export function useLanding(places) {
    const route = useRoute();
    const router = useRouter();
    onMounted(async () => {
        const place = places[route.query.go];
        if (!place) return;
        const query = { ...route.query };
        await router.replace({ path: route.path });
        place(query);
    });
}

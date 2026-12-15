import { liveQuery } from 'dexie';
import { onScopeDispose, shallowRef, watch } from 'vue';

/**
 * Run a Dexie query and keep its result up to date as the local data changes.
 * The value is undefined until the first result arrives.
 *
 * @param {() => Promise<any>} query
 * @param {() => any} deps  re-run the query when this changes (e.g. a route param)
 */
export function useLiveQuery(query, deps = () => null) {
    const value = shallowRef(undefined);
    let subscription = null;

    watch(
        deps,
        () => {
            subscription?.unsubscribe();
            subscription = liveQuery(query).subscribe({
                next: (result) => (value.value = result),
                error: (error) => console.error(error),
            });
        },
        { immediate: true },
    );

    onScopeDispose(() => subscription?.unsubscribe());

    return value;
}

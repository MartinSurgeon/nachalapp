<script setup>
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import Icon from './Icon.vue';
import { listId, startGathering } from '../attendance';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { useNow } from '../now';
import { useOptions } from '../options';
import { canKeepOpen, canMarkService, partsOf } from '../services';
import { dateOnNow, markingState, scheduleOf, whenLabel } from '../service-times';

/*
  "On now": the services this person marks that are open for marking right now, at the top of
  Home and Attendance, so nobody has to start a list or look for it. One tap opens the list,
  starting it if no one has yet (every phone gets the same list, so it doesn't matter who's first).
  Only services with set times appear; each one comes up an hour before it starts and goes away
  when it closes, unless someone kept it open. Works offline: it's worked out on the phone.
*/
// Tells the page how many are showing, so it can keep this the one main action.
const emit = defineEmits(['count']);
const router = useRouter();
const now = useNow();
const options = useOptions();
const services = useLiveQuery(() => db.services.toArray());
const gatherings = useLiveQuery(() => db.gatherings.toArray());

// Within this many minutes of closing, the card says so.
const SOON = 15;

const items = computed(() => {
    const all = services.value ?? [];
    const lists = gatherings.value ?? [];
    const before = options.value.marking_opens_before ?? 60;
    const out = [];
    for (const service of all) {
        // A church with parts has no list of its own; each part shows on its own.
        if (partsOf(service, all).length || !canMarkService(service, all)) continue;
        const schedule = scheduleOf(service, all);
        if (!schedule) continue;
        let heldOn = dateOnNow(schedule, now.value, before);
        let list = heldOn ? (lists.find((g) => g.id === listId({ title: service.name, held_on: heldOn, service_id: service.id })) ?? null) : null;
        if (!heldOn) {
            // Its time is over, but someone kept a list of it open.
            list = lists.find((g) => g.service_id === service.id && g.kept_open?.until && new Date(g.kept_open.until) >= now.value) ?? null;
            if (!list) continue;
            heldOn = list.held_on;
        }
        const state = markingState(service, all, heldOn, now.value, list?.kept_open, before);
        if (!state.open) continue;
        const parent = service.parent_id ? all.find((s) => s.id === service.parent_id) : null;
        out.push({ service, parent, heldOn, list, state, keeper: canKeepOpen(service, all) });
    }
    // The one closing soonest first.
    return out.sort((a, b) => a.state.until - b.state.until);
});

watch(() => items.value.length, (count) => emit('count', count), { immediate: true });

const minutesLeft = (item) => Math.max(0, Math.ceil((item.state.until - now.value) / 60_000));
const closingSoon = (item) => minutesLeft(item) <= SOON;

const hasStarted = (item) => !item.state.window || now.value >= item.state.window.starts;

/** "Morning service has started", or in the hour before: "Morning service starts at 9:00am". */
function headlineOf(item) {
    const name = item.service.name;
    if (hasStarted(item)) return `${name} has started`;
    return `${name} starts at ${whenLabel(item.state.window.starts, now.value)}`;
}

/** "Closes in 10 minutes", "Kept open until 10:30am", "Marking closes at 9:30am", or before it starts "You can mark attendance now". */
function statusOf(item) {
    const { state } = item;
    if (closingSoon(item)) {
        const left = minutesLeft(item);
        return left <= 1 ? 'Closes in a minute' : `Closes in ${left} minutes`;
    }
    if (state.kept) return `Kept open until ${whenLabel(state.until, now.value)}`;
    if (!hasStarted(item)) return 'You can mark attendance now';
    return `Marking closes at ${whenLabel(state.until, now.value)}`;
}

function progressOf(item) {
    const count = item.list?.present_ids?.length ?? 0;
    if (!count) return 'No one marked yet';
    return count === 1 ? '1 marked so far' : `${count} marked so far`;
}

const opening = ref(null);

async function open(item) {
    if (opening.value) return;
    opening.value = item.service.id;
    try {
        const id = item.list?.id ?? (await startGathering({ title: item.service.name, held_on: item.heldOn, service_id: item.service.id }));
        router.push(`/attendance/${id}`);
    } finally {
        opening.value = null;
    }
}
</script>

<template>
    <section v-if="items.length" class="rounded-2xl bg-brand px-3 pt-3 pb-3 text-on-brand" aria-labelledby="on-now-heading">
        <h2 id="on-now-heading" class="flex items-center gap-2 px-1 font-bold">
            <span class="relative flex size-2.5" aria-hidden="true">
                <span class="absolute inline-flex size-full animate-ping rounded-full bg-on-brand opacity-60 motion-reduce:animate-none" />
                <span class="relative inline-flex size-2.5 rounded-full bg-on-brand" />
            </span>
            On now
        </h2>
        <ul class="mt-2 grid grid-cols-1 gap-2">
            <li v-for="item in items" :key="item.service.id">
                <button
                    type="button"
                    class="block w-full rounded-xl bg-on-brand/12 px-3 py-3 text-left active:bg-on-brand/20 disabled:opacity-70"
                    :disabled="opening === item.service.id"
                    @click="open(item)"
                >
                    <span v-if="item.parent" class="block text-meta opacity-85">{{ item.parent.name }}</span>
                    <span class="block text-name leading-tight font-bold break-words">{{ headlineOf(item) }}</span>
                    <span class="mt-0.5 block text-meta" :class="closingSoon(item) ? 'font-bold' : ''">
                        <Icon v-if="closingSoon(item)" name="clock" class="mr-1 inline size-4 align-[-3px]" />{{ statusOf(item) }}
                    </span>
                    <span class="block text-meta opacity-85">{{ progressOf(item) }}</span>
                    <span v-if="closingSoon(item) && item.keeper" class="mt-1 block text-meta opacity-85">
                        Running late? Open the list to keep it open longer.
                    </span>
                    <span class="mt-3 flex min-h-12 items-center justify-center gap-1.5 rounded-full bg-on-brand px-4 font-bold text-brand">
                        Mark attendance
                        <Icon name="chevron" class="size-4" />
                    </span>
                </button>
            </li>
        </ul>
    </section>
</template>

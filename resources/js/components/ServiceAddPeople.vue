<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import FilterChips from './FilterChips.vue';
import FilterFields from './FilterFields.vue';
import Icon from './Icon.vue';
import MemberPhoto from './MemberPhoto.vue';
import PersonName from './PersonName.vue';
import SearchField from './SearchField.vue';
import Sheet from './Sheet.vue';
import { placeOf } from '../area-store';
import { useOptions } from '../options';
import { applyFilters, chosenFilters, countFilters, filterIndex, filterSections, knownFilters, matchesWords, noFilters } from '../people-filter';
import { useServerAction } from '../server-action';
import { changePeople } from '../services';
import { byName, fullName, people } from '../util';

/*
  Choosing people to put in a service by hand. Search or filter, tap people or take everyone
  found at once, then add them together. People already put in by hand aren't offered. The filter
  opens inside this same pop-up, in place of the list, so there's never one pop-up on another.
*/
const props = defineProps({
    open: { type: Boolean, default: false },
    service: { type: Object, required: true },
    services: { type: Array, required: true },
    members: { type: Array, required: true },
    ministries: { type: Array, required: true },
    visits: { type: Map, required: true }, // lastVisits
});
const emit = defineEmits(['close', 'added']);

const { busy, error, run } = useServerAction("You're offline. Connect to the internet to add people.");
const options = useOptions();

const PAGE = 40;
const query = ref('');
const typedFilters = ref(noFilters());
const filtering = ref(false);
const chosen = ref(new Set());
const limit = ref(PAGE);

watch(
    () => props.open,
    (open) => {
        if (!open) return;
        query.value = '';
        typedFilters.value = noFilters();
        filtering.value = false;
        chosen.value = new Set();
        error.value = '';
    },
);

const usual = computed(() => new Map([...props.visits].map(([id, theirs]) => [id, new Set(theirs.map((v) => v.service_id))])));
// Worked out only while it's open: this is everyone in the church.
const candidates = computed(() => (props.open ? props.members.filter((m) => !m.service_ids?.includes(props.service.id)).sort(byName) : []));
const index = computed(() =>
    filterIndex(candidates.value, { ministries: props.ministries, services: props.services, usual: usual.value, genders: options.value.genders }),
);
const filters = computed({
    get: () => knownFilters(typedFilters.value, index.value),
    set: (value) => (typedFilters.value = value),
});
const chips = computed(() => chosenFilters(filters.value, index.value));
const searched = computed(() =>
    query.value.trim() ? candidates.value.filter((m) => matchesWords(`${fullName(m)} ${placeOf(m)}`, query.value)) : candidates.value,
);
const found = computed(() => applyFilters(searched.value, filters.value, index.value));
const sections = computed(() => (filtering.value ? filterSections(searched.value, filters.value, index.value) : []));
const narrowed = computed(() => Boolean(query.value.trim() || countFilters(filters.value)));
watch([query, typedFilters, () => props.open], () => (limit.value = PAGE));

// Going to the filter and back starts at the top, with the keyboard still inside the pop-up.
const top = ref(null);
watch(filtering, async () => {
    await nextTick();
    const panel = top.value?.closest('[role="dialog"]');
    panel?.scrollTo({ top: 0 });
    panel?.focus();
});

const allChosen = computed(() => found.value.length > 0 && found.value.every((m) => chosen.value.has(m.id)));

function choose(m) {
    const next = new Set(chosen.value);
    if (!next.delete(m.id)) next.add(m.id);
    chosen.value = next;
}

function chooseFound() {
    const next = new Set(chosen.value);
    const off = allChosen.value;
    for (const m of found.value) off ? next.delete(m.id) : next.add(m.id);
    chosen.value = next;
}

function about(m) {
    if (props.service.ministry_ids?.some((id) => m.ministry_ids?.includes(id))) return 'On the list through a ministry';
    if (usual.value.get(m.id)?.has(props.service.id)) return 'On the list from attendance';
    return placeOf(m);
}

// How many of those chosen the search or filter is hiding, so the number on the button is never a surprise.
const hidden = computed(() => {
    const seen = new Set(found.value.map((m) => m.id));
    return [...chosen.value].filter((id) => !seen.has(id)).length;
});

async function add() {
    // Only people still in the directory: someone may have been removed while this was open.
    const ids = candidates.value.filter((m) => chosen.value.has(m.id)).map((m) => m.id);
    if (!ids.length) return;
    const done = await run(() => changePeople(props.service, { add: ids }), "They couldn't be added. Try again in a moment.");
    if (done) emit('added', ids.length);
}
</script>

<template>
    <Sheet :open="open" :title="filtering ? 'Filter' : `Add people to ${service.name}`" @close="emit('close')">
        <span ref="top" hidden />
        <template v-if="filtering">
            <FilterFields v-model="filters" :sections="sections" class="mt-3" />
            <div class="sheet-foot mt-6 flex flex-wrap gap-2">
                <button type="button" class="btn btn-primary flex-1 basis-44" @click="filtering = false">
                    {{ found.length === 1 ? 'Show 1 person' : found.length ? `Show ${found.length} people` : 'No one fits these' }}
                </button>
                <button v-if="chips.length" type="button" class="btn btn-outline flex-1 basis-28" @click="filters = noFilters()">Clear all</button>
            </div>
        </template>

        <template v-else>
            <SearchField v-model="query" class="mt-3" placeholder="Name or area" autofocus />
            <FilterChips v-model="filters" :chosen="chips" class="mt-2" @open="filtering = true" />

            <div v-if="found.length" class="mt-2 flex min-h-11 flex-wrap items-center justify-between gap-x-3">
                <p class="text-meta text-ink-soft" aria-live="polite">{{ narrowed ? `${people(found.length)} found` : people(found.length) }}</p>
                <button v-if="narrowed" type="button" class="min-h-11 font-semibold text-brand" @click="chooseFound">
                    {{ allChosen ? 'Untick them' : found.length === 1 ? 'Tick them' : `Tick all ${found.length}` }}
                </button>
            </div>
            <ul class="-mx-3">
                <li v-for="m in found.slice(0, limit)" :key="m.id">
                    <button
                        type="button"
                        role="checkbox"
                        :aria-checked="chosen.has(m.id)"
                        class="flex w-full items-center gap-3 rounded-2xl px-3 py-2 text-left aria-checked:bg-brand-soft"
                        @click="choose(m)"
                    >
                        <MemberPhoto :member="m" :size="40" />
                        <span class="min-w-0 flex-1">
                            <span class="block font-semibold break-words"><PersonName :member="m" /></span>
                            <span v-if="about(m)" class="block truncate text-meta text-ink-soft">{{ about(m) }}</span>
                        </span>
                        <span class="tick" :class="chosen.has(m.id) && 'tick-on'" aria-hidden="true"><Icon name="check" class="size-4" /></span>
                    </button>
                </li>
            </ul>
            <button v-if="found.length > limit" type="button" class="btn btn-outline mt-3 w-full" @click="limit += PAGE * 2">Show more</button>
            <div v-if="!found.length" class="mt-4">
                <p>{{ narrowed ? 'No one fits that search and filter.' : 'Everyone is already put in by hand.' }}</p>
                <button v-if="narrowed" type="button" class="btn btn-outline mt-3" @click="query = ''; filters = noFilters()">Show everyone</button>
            </div>

            <div class="sheet-foot mt-4">
                <p v-if="error" class="field-error mb-3" role="alert">{{ error }}</p>
                <p v-if="hidden" class="mb-2 text-meta text-ink-soft">{{ hidden }} of those ticked {{ hidden === 1 ? "isn't" : "aren't" }} shown by this search or filter.</p>
                <button type="button" class="btn btn-primary w-full" :disabled="busy || !chosen.size" @click="add">
                    {{ busy ? 'Adding…' : chosen.size ? `Add ${people(chosen.size)}` : 'Tick people to add' }}
                </button>
            </div>
        </template>
    </Sheet>
</template>

<script setup>
import { computed, ref } from 'vue';
import FilterChips from './FilterChips.vue';
import FilterSheet from './FilterSheet.vue';
import Icon from './Icon.vue';
import MemberPhoto from './MemberPhoto.vue';
import PersonName from './PersonName.vue';
import SearchField from './SearchField.vue';
import ServiceAddPeople from './ServiceAddPeople.vue';
import Sheet from './Sheet.vue';
import VisitStones from './VisitStones.vue';
import { placeOf } from '../area-store';
import { useOptions } from '../options';
import { applyFilters, chosenFilters, countFilters, filterIndex, filterSections, knownFilters, matchesWords, noFilters } from '../people-filter';
import { useServerAction } from '../server-action';
import { USUAL_VISITS, changePeople, isChosen, lastVisits, serviceLabel, updateService, visitsUntilOff } from '../services';
import { toast } from '../toast';
import { byName, dayAndDate, fullName, joinList, people } from '../util';

/*
  Who comes to a service, in its two halves:
  - From attendance: learned from who was marked here. It fills itself and can't be changed by hand.
  - Put in by hand: people and whole ministries an administrator chose.
  Someone in both is under Put in by hand, so each person is listed once. Everyone's last visits
  show as stones; tapping someone says why they're listed and what can be done about it.
*/
const props = defineProps({
    service: { type: Object, required: true },
    services: { type: Array, required: true },
    members: { type: Array, required: true },
    ministries: { type: Array, required: true },
    lists: { type: Array, required: true }, // every attendance list on this phone
});

const { busy, error, run } = useServerAction("You're offline. Connect to the internet to change who is on this list.");
const options = useOptions();

const visits = computed(() => lastVisits(props.lists, props.services));
const visitsOf = (m) => visits.value.get(m.id) ?? [];
const comesHere = (m) => visitsOf(m).some((v) => v.service_id === props.service.id);
const direct = (m) => Boolean(m.service_ids?.includes(props.service.id));
const viaMinistries = (m) => props.ministries.filter((g) => props.service.ministry_ids?.includes(g.id) && m.ministry_ids?.includes(g.id)).map((g) => g.name);

const halves = computed(() => {
    const learned = [];
    const chosen = [];
    for (const m of [...props.members].sort(byName)) {
        if (isChosen(m, props.service)) chosen.push(m);
        else if (comesHere(m)) learned.push(m);
    }
    return { learned, chosen };
});
const everyone = computed(() => [...halves.value.learned, ...halves.value.chosen]);

// Starts on whichever half has people.
const picked = ref(null);
const half = computed(() => picked.value ?? (halves.value.learned.length || !halves.value.chosen.length ? 'learned' : 'chosen'));
const other = computed(() => (half.value === 'learned' ? 'chosen' : 'learned'));
const NAMES = { learned: 'From attendance', chosen: 'Put in by hand' };

// Finding someone: the search and filter look in both halves at once, and the tabs count what's found.
const query = ref('');
const typedFilters = ref(noFilters());
const filtering = ref(false);
const index = computed(() => filterIndex(everyone.value, { ministries: props.ministries, genders: options.value.genders }));
const filters = computed({
    get: () => knownFilters(typedFilters.value, index.value),
    set: (value) => (typedFilters.value = value),
});
const chips = computed(() => chosenFilters(filters.value, index.value));
const searched = (list) => (query.value.trim() ? list.filter((m) => matchesWords(`${fullName(m)} ${placeOf(m)}`, query.value)) : list);
const sections = computed(() => (filtering.value ? filterSections(searched(everyone.value), filters.value, index.value) : []));
const found = computed(() => ({
    learned: searched(applyFilters(halves.value.learned, filters.value, index.value)),
    chosen: searched(applyFilters(halves.value.chosen, filters.value, index.value)),
}));
const narrowed = computed(() => Boolean(query.value.trim() || countFilters(filters.value)));
const canNarrow = computed(() => narrowed.value || everyone.value.length > 8);

// A long half shows its first few until asked for the rest; when finding someone, more at once.
const FIRST = 10;
const showAll = ref({ learned: false, chosen: false });
const shown = computed(() => {
    const list = found.value[half.value];
    return showAll.value[half.value] ? list : list.slice(0, narrowed.value ? 50 : FIRST);
});

function clearFinding() {
    query.value = '';
    typedFilters.value = noFilters();
}

const hereCount = (m) => visitsOf(m).filter((v) => v.service_id === props.service.id).length;
const leavingSoon = (m) => half.value === 'learned' && visitsUntilOff(visitsOf(m), props.service.id) <= 2;

function onTabKey(e) {
    if (!['ArrowLeft', 'ArrowRight'].includes(e.key)) return;
    e.preventDefault();
    picked.value = other.value;
    e.currentTarget.querySelector(`[data-half="${picked.value}"]`)?.focus();
}

// One person

const openId = ref(null);
const person = computed(() => (openId.value ? (everyone.value.find((m) => m.id === openId.value) ?? null) : null));
const labelOf = (id) => serviceLabel(props.services.find((s) => s.id === id), props.services);

function openPerson(m) {
    error.value = '';
    openId.value = m.id;
}

const why = computed(() => {
    const m = person.value;
    if (!m) return '';
    const via = viaMinistries(m);
    if (direct(m)) return 'Put in by hand, so they stay on the list whether or not they come.';
    if (via.length) return `On the list because they're in ${joinList(via)}.`;
    const left = visitsUntilOff(visitsOf(m), props.service.id);
    return `On the list from attendance. They drop off after ${left} more ${left === 1 ? 'visit' : 'visits in a row'} to another service.`;
});

async function keep(m) {
    const done = await run(() => changePeople(props.service, { add: [m.id] }), "That didn't save. Try again in a moment.");
    if (!done) return;
    openId.value = null;
    toast(`${m.first_name} stays on the ${props.service.name} list`);
}

async function takeOff(m) {
    const done = await run(() => changePeople(props.service, { remove: [m.id] }), "They couldn't be taken off. Try again in a moment.");
    if (!done) return;
    openId.value = null;
    // They may still be listed for another reason; say so, or it looks like nothing happened.
    const via = viaMinistries(m);
    const still = via.length ? `, but still on the list through ${joinList(via)}` : comesHere(m) ? ', but still on the list from attendance' : '';
    toast(still ? `${m.first_name} is no longer put in by hand${still}` : `${m.first_name} taken off the ${props.service.name} list`, {
        action: {
            label: 'Undo',
            run: async () => {
                const back = await run(() => changePeople(props.service, { add: [m.id] }), "They couldn't be put back. Try again in a moment.");
                if (back) toast(`${m.first_name} put back`);
                else toast(error.value, { tone: 'error' });
            },
        },
    });
}

// Whole ministries

const choosingMinistry = ref(false);
const sizes = computed(() => {
    const map = new Map();
    for (const m of props.members) for (const id of m.ministry_ids ?? []) map.set(id, (map.get(id) ?? 0) + 1);
    return map;
});
const wholeMinistries = computed(() => props.ministries.filter((g) => props.service.ministry_ids?.includes(g.id)));

function toggleMinistry(id) {
    const now = props.service.ministry_ids ?? [];
    const ministry_ids = now.includes(id) ? now.filter((x) => x !== id) : [...now, id];
    run(() => updateService(props.service.id, { ministry_ids }), "That didn't save. Try again in a moment.");
}

// Adding people

const adding = ref(false);

function added(count) {
    adding.value = false;
    clearFinding();
    picked.value = 'chosen';
    toast(`${people(count)} added to ${props.service.name}`);
}
</script>

<template>
    <div class="mt-6">
        <!-- The two halves -->
        <div class="halves" role="tablist" :aria-label="`The people on the ${service.name} list`" @keydown="onTabKey">
            <button
                v-for="key in ['learned', 'chosen']"
                :id="`half-${key}`"
                :key="key"
                type="button"
                role="tab"
                class="half"
                :data-half="key"
                :aria-selected="half === key"
                :tabindex="half === key ? 0 : -1"
                aria-controls="half-panel"
                @click="picked = key"
            >
                <span>{{ NAMES[key] }}</span>
                <span class="half-count tabular-nums">{{ found[key].length }}</span>
            </button>
        </div>

        <div id="half-panel" role="tabpanel" :aria-labelledby="`half-${half}`" class="pt-4">
            <template v-if="half === 'learned'">
                <p class="text-meta text-ink-soft">
                    This half fills itself: anyone marked at {{ service.name }} on one of their last {{ USUAL_VISITS }} visits is on the list.
                </p>
                <p v-if="halves.learned.length" class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-meta text-ink-soft">
                    <span class="inline-flex items-center gap-1.5"><span class="stone stone-here pebble-0" aria-hidden="true" /> A visit here</span>
                    <span class="inline-flex items-center gap-1.5"><span class="stone pebble-1" aria-hidden="true" /> A visit to another service</span>
                </p>
            </template>
            <template v-else>
                <p class="text-meta text-ink-soft">People you know come here. They stay on the list until you take them off.</p>
                <div class="mt-3 flex flex-wrap gap-2">
                    <button type="button" class="btn btn-primary flex-1 basis-36 px-4" :disabled="busy" @click="adding = true">
                        <Icon name="plus" class="size-5" />
                        Add people
                    </button>
                    <button
                        v-if="ministries.length"
                        type="button"
                        class="btn btn-outline flex-1 basis-36 px-4"
                        :disabled="busy"
                        @click="error = ''; choosingMinistry = true"
                    >
                        <Icon name="ministries" class="size-5" />
                        Ministries
                    </button>
                </div>
                <p v-if="wholeMinistries.length" class="mt-3 text-meta">
                    <span class="font-semibold">Whole ministries:</span>
                    {{ joinList(wholeMinistries.map((g) => g.name)) }}. Anyone who joins {{ wholeMinistries.length === 1 ? 'it' : 'them' }} later is added too.
                </p>
            </template>

            <p v-if="error && !person && !choosingMinistry && !adding" class="mt-3 rounded-xl bg-marigold-soft px-4 py-3 text-umber" role="alert">{{ error }}</p>

            <template v-if="canNarrow">
                <SearchField v-model="query" class="mt-4" label="Find someone on this list" placeholder="Name or area" />
                <FilterChips v-model="filters" :chosen="chips" class="mt-2" @open="filtering = true" />
            </template>

            <ul v-if="shown.length" class="mt-2 divide-y divide-line">
                <li v-for="m in shown" :key="m.id">
                    <button type="button" class="person-row" aria-haspopup="dialog" @click="openPerson(m)">
                        <MemberPhoto :member="m" :size="44" />
                        <span class="flex min-w-0 flex-1 flex-wrap items-center gap-x-4 gap-y-1">
                            <span class="min-w-0 flex-1 basis-36">
                                <span class="block font-semibold break-words"><PersonName :member="m" /></span>
                                <span v-if="half === 'chosen' && !direct(m)" class="block text-meta text-brand">Through {{ joinList(viaMinistries(m)) }}</span>
                                <span v-if="placeOf(m)" class="block truncate text-meta text-ink-soft">{{ placeOf(m) }}</span>
                            </span>
                            <span class="shrink-0">
                                <VisitStones v-if="visitsOf(m).length" :visits="visitsOf(m)" :service-id="service.id" />
                                <span v-else class="text-meta text-ink-soft">Not marked yet</span>
                                <span v-if="leavingSoon(m)" class="block text-meta font-medium text-umber">Drops off soon</span>
                            </span>
                        </span>
                        <Icon name="chevron" class="size-5 shrink-0 text-ink-soft" />
                    </button>
                </li>
            </ul>
            <div v-else-if="narrowed" class="mt-4">
                <p>No one in this half fits.</p>
                <div class="mt-3 flex flex-wrap gap-2">
                    <button v-if="found[other].length" type="button" class="btn btn-outline" @click="picked = other">
                        See {{ found[other].length }} in {{ NAMES[other] }}
                    </button>
                    <button type="button" class="btn btn-outline" @click="clearFinding">Show everyone</button>
                </div>
            </div>
            <p v-else class="mt-4 rounded-xl bg-brand-soft px-4 py-3">
                {{ half === 'learned'
                    ? `No one has been marked at ${service.name} yet. People join this list the first time they're marked.`
                    : 'No one is put in by hand. That\'s fine: the list still fills itself from attendance.' }}
            </p>
            <button v-if="found[half].length > shown.length" type="button" class="btn btn-outline mt-3 w-full" @click="showAll[half] = true">
                Show all {{ found[half].length }}
            </button>
        </div>

        <FilterSheet
            v-model="filters"
            :open="filtering"
            :sections="sections"
            :matches="found.learned.length + found.chosen.length"
            @close="filtering = false"
        />

        <ServiceAddPeople
            :open="adding"
            :service="service"
            :services="services"
            :members="members"
            :ministries="ministries"
            :visits="visits"
            @close="adding = false"
            @added="added"
        />

        <!-- Whole ministries -->
        <Sheet :open="choosingMinistry" title="Whole ministries" @close="choosingMinistry = false">
            <p class="mt-1 text-ink-soft">Everyone in a ministry you tick is on the {{ service.name }} list, and so is anyone who joins it later.</p>
            <ul class="mt-4 grid gap-2">
                <li v-for="g in ministries" :key="g.id">
                    <button
                        type="button"
                        role="checkbox"
                        class="option w-full justify-between gap-3 py-2"
                        :aria-checked="Boolean(service.ministry_ids?.includes(g.id))"
                        :disabled="busy"
                        @click="toggleMinistry(g.id)"
                    >
                        <span class="min-w-0">
                            <span class="block break-words">{{ g.name }}</span>
                            <span class="block text-meta font-normal text-ink-soft">{{ people(sizes.get(g.id) ?? 0) }}</span>
                        </span>
                        <span class="tick" :class="service.ministry_ids?.includes(g.id) && 'tick-on'" aria-hidden="true"><Icon name="check" class="size-4" /></span>
                    </button>
                </li>
            </ul>
            <div class="sheet-foot mt-4">
                <p v-if="error" class="field-error mb-3" role="alert">{{ error }}</p>
                <button type="button" class="btn btn-primary w-full" @click="choosingMinistry = false">Done</button>
            </div>
        </Sheet>

        <!-- One person: why they're listed -->
        <Sheet :open="Boolean(person)" :title="person ? fullName(person) : ''" @close="openId = null">
            <template v-if="person">
                <p class="mt-1">{{ why }}</p>
                <template v-if="visitsOf(person).length">
                    <h3 class="mt-5 font-bold">
                        {{ visitsOf(person).length === 1 ? 'Their only visit so far' : `Last ${visitsOf(person).length} visits, ${hereCount(person)} here` }}
                    </h3>
                    <ol class="mt-2">
                        <li v-for="(v, i) in visitsOf(person)" :key="`${v.held_on}-${v.service_id}-${i}`" class="flex items-start gap-3 py-1.5">
                            <span class="stone mt-1.5" :class="[`pebble-${i % 4}`, v.service_id === service.id && 'stone-here']" aria-hidden="true" />
                            <span class="flex min-w-0 flex-1 flex-wrap justify-between gap-x-4" :class="v.service_id !== service.id && 'text-ink-soft'">
                                <span>{{ dayAndDate(v.held_on) }}</span>
                                <span class="font-medium">{{ labelOf(v.service_id) }}</span>
                            </span>
                        </li>
                    </ol>
                </template>
                <p v-else class="mt-3 text-ink-soft">They haven't been marked at any service yet.</p>
                <p v-if="error" class="field-error" role="alert">{{ error }}</p>
                <div class="mt-6 grid gap-3">
                    <button v-if="direct(person)" type="button" class="btn btn-outline" :disabled="busy" @click="takeOff(person)">Take off the list</button>
                    <button v-else type="button" class="btn btn-primary" :disabled="busy" @click="keep(person)">Always keep on this list</button>
                    <RouterLink :to="`/members/${person.id}`" class="btn btn-outline">Open {{ person.first_name }}'s page</RouterLink>
                </div>
            </template>
        </Sheet>
    </div>
</template>

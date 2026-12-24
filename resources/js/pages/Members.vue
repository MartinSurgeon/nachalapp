<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import ArchiveSheet from '../components/ArchiveSheet.vue';
import FilterChips from '../components/FilterChips.vue';
import FilterSheet from '../components/FilterSheet.vue';
import Icon from '../components/Icon.vue';
import MemberActions from '../components/MemberActions.vue';
import MemberRow from '../components/MemberRow.vue';
import PageHeader from '../components/PageHeader.vue';
import SearchField from '../components/SearchField.vue';
import Sheet from '../components/Sheet.vue';
import SwipeRow from '../components/SwipeRow.vue';
import { can } from '../auth';
import { db } from '../db';
import { GROUPINGS, groupMembers } from '../grouping';
import { useLiveQuery } from '../live';
import { activeMembers } from '../members';
import { useOptions } from '../options';
import {
    applyFilters,
    chosenFilters,
    countFilters,
    filterIndex,
    filterSections,
    filtersFromQuery,
    filtersToQuery,
    knownFilters,
    matchesWords,
    noFilters,
} from '../people-filter';
import { displayPhone } from '../phone';
import { usualServices } from '../services';
import { syncState } from '../sync';
import { byName, fullName, people } from '../util';
import { titleOf } from '../title-store';
import { placeOf } from '../area-store';

const GROUP_KEY = 'nachal.groupBy';

// Kept alive between visits, so search and scroll position survive opening a member.
defineOptions({ name: 'MembersPage' });

const route = useRoute();
const router = useRouter();
const options = useOptions();

// Archived people are left out; they have their own page.
const members = useLiveQuery(() => activeMembers());
const archivedCount = useLiveQuery(() => db.members.filter((m) => Boolean(m.archived_at)).count());
const ministries = useLiveQuery(() => db.ministries.orderBy('name').toArray());
const ministryNames = computed(() => new Map((ministries.value ?? []).map((m) => [m.id, m.name])));

const query = ref('');

// Who usually comes to which service, so the list can be filtered by it.
const services = useLiveQuery(() => db.services.toArray());
const lists = useLiveQuery(() => db.gatherings.toArray());
const usual = computed(() => usualServices(lists.value ?? [], services.value ?? []));

// What's chosen in the filter lives in the page's address, so Back brings the same list.
// It's read only while this page is the one open: it stays alive behind the others.
const asked = ref(noFilters());
watch(
    () => [route.path, route.query],
    () => {
        if (route.path === '/members') asked.value = filtersFromQuery(route.query);
    },
    { immediate: true },
);
const ready = computed(() => [members, ministries, services, lists].every((q) => q.value !== undefined));
const index = computed(() =>
    filterIndex(members.value ?? [], {
        ministries: ministries.value ?? [],
        services: services.value ?? [],
        usual: usual.value,
        genders: options.value.genders,
    }),
);
const filters = computed({
    // Until everything is read from the phone, nothing can be called unknown.
    get: () => (ready.value ? knownFilters(asked.value, index.value) : asked.value),
    set: (value) => router.replace({ path: '/members', query: filtersToQuery(value) }),
});
const chips = computed(() => chosenFilters(filters.value, index.value));
const choosingFilter = ref(false);

// Typing part of a number finds them too: 024 123..., +233 24..., or the last few digits.
function phoneMatches(member, q) {
    const digits = q.replace(/\D/g, '');
    if (digits.length < 3 || !member.phone) return false;
    const stored = member.phone.replace(/\D/g, '');
    const local = displayPhone(member.phone, options.value.phone_country_code).replace(/\D/g, '');
    return stored.includes(digits) || local.includes(digits);
}

const searched = computed(() => {
    const q = query.value.trim();
    if (!q) return members.value ?? [];
    return (members.value ?? []).filter((m) => matchesWords(`${fullName(m)} ${titleOf(m)?.name ?? ''} ${placeOf(m)}`, q) || phoneMatches(m, q));
});
const filtered = computed(() => [...applyFilters(searched.value, filters.value, index.value)].sort(byName));
const sections = computed(() => (choosingFilter.value ? filterSections(searched.value, filters.value, index.value) : []));

function showEveryone() {
    query.value = '';
    filters.value = noFilters();
}

// How the list is arranged: by name (like a phone's contacts), area, family and more.
// Remembered on this phone. A link can ask for one (?group=location, from the Areas page).
const askedGroup = GROUPINGS.some((g) => g.key === route.query.group) ? String(route.query.group) : null;
if (askedGroup) localStorage.setItem(GROUP_KEY, askedGroup);
const groupBy = ref(askedGroup ?? (GROUPINGS.some((g) => g.key === localStorage.getItem(GROUP_KEY)) ? localStorage.getItem(GROUP_KEY) : 'name'));
const choosingGroup = ref(false);
const grouping = computed(() => GROUPINGS.find((g) => g.key === groupBy.value));

function chooseGroup(key) {
    groupBy.value = key;
    localStorage.setItem(GROUP_KEY, key);
    choosingGroup.value = false;
    window.scrollTo({ top: 0 });
}

const groups = computed(() => {
    const all = groupMembers(groupBy.value, filtered.value, {
        allMembers: members.value ?? [],
        ministries: ministries.value ?? [],
        genders: options.value.genders,
    });
    // Showing the Choir, grouped by ministry: only the Choir, not every other ministry its people are in.
    const only = filters.value.ministry;
    if (groupBy.value !== 'ministry' || !only.length) return all;
    return all.filter((g) => only.includes(g.key === '~none' ? 'none' : g.key.slice(1)));
});

const filtering = computed(() => Boolean(query.value.trim() || countFilters(filters.value)));
// "No one is in Choir yet" when that's all that was asked for.
const onlyMinistry = computed(() => (chips.value.length === 1 && chips.value[0].key === 'ministry' && chips.value[0].value !== 'none' ? chips.value[0].label : ''));
const downloading = computed(() => syncState.syncing && !syncState.lastSync);

// Swipe a row left (or double-click it) to archive; press and hold (or right-click) for everything else.
const canArchive = computed(() => can('archive_members'));
const archiveTarget = ref(null);
const menuTarget = ref(null);

// The first time, say how; after someone has used a gesture, stop saying it.
const HINT_KEY = 'nachal.archiveHintSeen';
const showHint = ref(canArchive.value && !localStorage.getItem(HINT_KEY));
const isMouse = typeof matchMedia === 'function' && matchMedia('(hover: hover) and (pointer: fine)').matches;

function hintSeen() {
    showHint.value = false;
    localStorage.setItem(HINT_KEY, '1');
}

function askArchive(member) {
    hintSeen();
    archiveTarget.value = member;
}

function openMenu(member) {
    hintSeen();
    menuTarget.value = member;
}
</script>

<template>
    <main class="page">
        <PageHeader title="Members" :subtitle="members?.length ? people(members.length) : ''" />

        <!-- On a phone held sideways there's no height to spare, so this scrolls away with the page. -->
        <div class="sticky-bar sticky top-0 z-10 -mx-5 px-5 pt-2 pb-3 [@media(max-height:480px)]:static">
            <SearchField v-model="query" label="Search members" placeholder="Name, area or phone" />
            <FilterChips v-if="members?.length" v-model="filters" :chosen="chips" class="mt-2" @open="choosingFilter = true">
                <button type="button" class="chip gap-1.5 px-3.5" aria-haspopup="dialog" @click="choosingGroup = true">
                    <Icon name="group" class="-ml-0.5 size-5" />
                    {{ groupBy === 'name' ? 'Group' : `By ${grouping.label.toLowerCase()}` }}
                    <span class="sr-only">. Grouped by {{ grouping.label.toLowerCase() }}. Change</span>
                </button>
            </FilterChips>
        </div>

        <template v-if="members !== undefined">
            <div v-if="!members.length" class="mt-10">
                <p class="text-section">{{ downloading ? 'Downloading the directory…' : archivedCount ? 'Everyone here is archived.' : 'No one is in the directory yet.' }}</p>
                <RouterLink v-if="archivedCount" to="/members/archived" class="btn btn-outline mt-4">See archived people</RouterLink>
                <p v-if="!downloading" class="mt-2 text-ink-soft">
                    {{ can('add_members') ? 'Add the first person to get started.' : 'People appear here once an administrator adds them.' }}
                </p>
                <RouterLink v-if="!downloading && can('add_members')" to="/members/new" class="btn btn-primary mt-6">
                    <Icon name="plus" class="size-5" />
                    Add member
                </RouterLink>
            </div>

            <div v-else-if="!filtered.length" class="mt-10">
                <p class="text-section">
                    {{ query.trim() ? `No one matches “${query.trim()}”` : onlyMinistry ? `No one is in ${onlyMinistry} yet` : 'No one fits this filter' }}
                </p>
                <p class="mt-2 text-ink-soft">
                    {{ query.trim() && chips.length
                        ? 'The filter is on too, so they may be hidden by it.'
                        : query.trim()
                          ? 'Check the spelling, or search for part of a name.'
                          : onlyMinistry
                            ? 'Add people to this ministry from their page.'
                            : 'Take off one of the choices above to see more people.' }}
                </p>
                <div class="mt-6 flex flex-wrap gap-3">
                    <button v-if="query.trim() && chips.length" type="button" class="btn btn-outline" @click="filters = noFilters()">Search everyone</button>
                    <button type="button" class="btn btn-outline" @click="showEveryone">Show everyone</button>
                </div>
            </div>

            <template v-else>
                <p v-if="showHint" class="mt-2 flex items-start gap-2 rounded-2xl bg-paper px-4 py-3 text-meta text-ink-soft shadow-[inset_0_0_0_1.5px_var(--color-line)]">
                    <Icon name="archive" class="mt-0.5 size-4 shrink-0 text-umber" />
                    <span class="flex-1">
                        {{ isMouse
                            ? 'Tip: double-click someone to archive them, or right-click for more.'
                            : 'Tip: swipe someone to the left to archive them, or press and hold for more.' }}
                    </span>
                    <button type="button" class="-my-1 -mr-2 font-semibold text-brand" @click="hintSeen">Got it</button>
                </p>
                <p v-if="filtering" class="mt-1 text-meta text-ink-soft" aria-live="polite">
                    {{ people(filtered.length) }} of {{ members.length }}
                </p>
                <section
                    v-for="group in groups"
                    :key="group.key"
                    class="mt-3"
                    :aria-label="group.letter ? `Names starting with ${group.title}` : undefined"
                >
                    <h2 v-if="group.letter" class="border-b border-line pb-1 text-name font-bold text-brand" aria-hidden="true">{{ group.title }}</h2>
                    <h2 v-else class="flex items-baseline justify-between gap-3 border-b border-line pt-3 pb-1.5">
                        <span class="text-name font-bold" :class="group.quiet ? 'text-ink-soft' : 'text-brand'">{{ group.title }}</span>
                        <span class="shrink-0 text-meta text-ink-soft">{{ people(group.members.length) }}</span>
                    </h2>
                    <ul>
                        <li v-for="m in group.members" :key="m.id">
                            <SwipeRow
                                :action-label="canArchive ? 'Archive' : ''"
                                :label="fullName(m)"
                                @action="askArchive(m)"
                                @menu="openMenu(m)"
                            >
                                <MemberRow :member="m" :ministry-names="ministryNames" />
                            </SwipeRow>
                        </li>
                    </ul>
                </section>
                <RouterLink
                    v-if="archivedCount && !filtering"
                    to="/members/archived"
                    class="mt-6 flex items-center gap-3 border-t border-line py-4 text-ink-soft active:bg-brand-soft/60"
                >
                    <Icon name="archive" class="size-5 shrink-0" />
                    <span class="flex-1">Archived ({{ archivedCount }})</span>
                    <Icon name="chevron" class="size-5 shrink-0" />
                </RouterLink>
            </template>
        </template>

        <ArchiveSheet :open="Boolean(archiveTarget)" :member="archiveTarget" @close="archiveTarget = null" />
        <MemberActions :open="Boolean(menuTarget)" :member="menuTarget" @close="menuTarget = null" @archive="askArchive" />

        <FilterSheet v-model="filters" :open="choosingFilter" :sections="sections" :matches="filtered.length" @close="choosingFilter = false" />

        <Sheet :open="choosingGroup" title="Group the list by" @close="choosingGroup = false">
            <ul class="mt-4 grid gap-2" role="radiogroup" aria-label="Group the list by">
                <li v-for="g in GROUPINGS" :key="g.key">
                    <button
                        type="button"
                        role="radio"
                        :aria-checked="groupBy === g.key"
                        class="option w-full justify-between gap-3 py-2.5 aria-checked:bg-brand aria-checked:text-on-brand aria-checked:shadow-none"
                        @click="chooseGroup(g.key)"
                    >
                        <span>
                            <span class="block">{{ g.label }}</span>
                            <span class="block text-meta font-normal opacity-80">{{ g.hint }}</span>
                        </span>
                        <Icon v-if="groupBy === g.key" name="check" class="size-5 shrink-0" />
                    </button>
                </li>
            </ul>
        </Sheet>

        <RouterLink
            v-if="can('add_members') && members?.length"
            to="/members/new"
            class="btn btn-primary fixed right-5 z-20 shadow-[0_8px_24px_rgb(94_13_105/0.3)]"
            style="bottom: calc(5.75rem + env(safe-area-inset-bottom))"
        >
            <Icon name="plus" class="size-5" />
            Add member
        </RouterLink>
    </main>
</template>

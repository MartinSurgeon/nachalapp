<script setup>
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import Icon from '../components/Icon.vue';
import KeepOpenSheet from '../components/KeepOpenSheet.vue';
import ScrollRow from '../components/ScrollRow.vue';
import MemberPhoto from '../components/MemberPhoto.vue';
import PersonName from '../components/PersonName.vue';
import Sheet from '../components/Sheet.vue';
import TopBar from '../components/TopBar.vue';
import { auth, can } from '../auth';
import { changeVisitors, deleteGathering, keepOpen, markOf, togglePresent } from '../attendance';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { useNow } from '../now';
import { useOptions } from '../options';
import { canKeepOpen, canMarkGathering, isIn, serviceLabel, usualServices } from '../services';
import { atWhen, markingState, whenLabel } from '../service-times';
import { toast } from '../toast';
import { byName, dayAndDate } from '../util';
import { placeOf } from '../area-store';

/*
  Taking attendance: tap a person to mark them present, tap again to undo.
  Each tap is saved on this phone at once and uploads when there's a connection.
  A service's list shows its own people first: those put in it, and those who usually come
  to it (learned from earlier lists). Everyone else is below and can be found by name; once
  marked they show under "Also here", and are on the list from next time.
*/
const props = defineProps({ id: { type: String, required: true } });
const router = useRouter();

// null once we know the list isn't on this phone; undefined while loading.
const gathering = useLiveQuery(
    () => db.gatherings.get(props.id).then((g) => g ?? null),
    () => props.id,
);
// Archived people drop off the list, unless they were marked at this one.
const allMembers = useLiveQuery(() => db.members.toArray());
const members = computed(() =>
    allMembers.value === undefined ? undefined : allMembers.value.filter((m) => !m.archived_at || present.value.has(m.id)),
);
const services = useLiveQuery(() => db.services.toArray());
const service = computed(() => (services.value ?? []).find((s) => s.id === gathering.value?.service_id) ?? null);
const parentName = computed(() => {
    const parentId = service.value?.parent_id;
    return parentId ? ((services.value ?? []).find((s) => s.id === parentId)?.name ?? '') : '';
});
// Only a service with people of its own narrows the list; an open one lists everyone.
const narrowed = computed(() => Boolean(service.value && !service.value.open));
// Who usually comes where, from the other lists on this phone. This list is left out, so
// someone found by name and marked today moves onto the list from next time, not mid-service.
const otherLists = useLiveQuery(() => db.gatherings.toArray());
const usual = computed(() =>
    usualServices((otherLists.value ?? []).filter((g) => g.id !== props.id), services.value ?? []),
);
const onList = (m) => !narrowed.value || isIn(m, service.value, usual.value);

const ministry = useLiveQuery(
    () => (gathering.value?.ministry_id ? db.ministries.get(gathering.value.ministry_id) : null),
    () => gathering.value?.ministry_id,
);

const present = computed(() => new Set(gathering.value?.present_ids ?? []));
const presentCount = computed(() => gathering.value?.present_ids?.length ?? 0);
const visitors = computed(() => gathering.value?.visitor_count ?? 0);

const query = ref('');
const show = ref('all'); // all, present, missing

const normalize = (text) =>
    (text ?? '')
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase();

const counts = computed(() => {
    const all = members.value ?? [];
    const listed = all.filter(onList);
    const here = listed.filter((m) => present.value.has(m.id)).length;
    const extra = all.filter((m) => !onList(m) && present.value.has(m.id)).length;
    return { all: listed.length, present: here + extra, missing: listed.length - here };
});

// A service's own people first, then anyone marked who isn't on its list, then everyone else.
// For a ministry's meeting, its own members come first.
const sections = computed(() => {
    const q = normalize(query.value.trim());
    const list = (members.value ?? [])
        .filter((m) => show.value === 'all' || (show.value === 'present') === present.value.has(m.id))
        .filter((m) => !q || normalize(`${m.first_name} ${m.last_name} ${placeOf(m)}`).includes(q))
        .sort(byName);
    if (narrowed.value) {
        const own = list.filter(onList);
        const others = list.filter((m) => !onList(m));
        // "Not marked" means this list's own people still to come; a search there still finds anyone.
        const extraHere = show.value === 'missing' ? [] : others.filter((m) => present.value.has(m.id));
        const rest = show.value === 'all' || (q && show.value === 'missing') ? others.filter((m) => !present.value.has(m.id)) : [];
        return [
            { key: 'own', title: '', members: own },
            { key: 'extra', title: 'Also here', note: `On the ${service.value.name} list from next time`, members: extraHere },
            { key: 'rest', title: 'Everyone else', note: `Not on the ${service.value.name} list yet`, members: rest },
        ].filter((s) => s.members.length);
    }
    const ministryId = gathering.value?.ministry_id;
    if (!ministryId || !ministry.value) return [{ key: 'all', title: '', members: list }];
    const inMinistry = list.filter((m) => m.ministry_ids?.includes(ministryId));
    const others = list.filter((m) => !m.ministry_ids?.includes(ministryId));
    return [
        { key: 'ministry', title: `${ministry.value.name} members`, members: inMinistry },
        { key: 'others', title: 'Everyone else', members: others },
    ].filter((s) => s.members.length);
});

// Until the people (and, for a service, who usually comes) have loaded, say nothing.
const loading = computed(() => members.value === undefined || (narrowed.value && otherLists.value === undefined));
const nothingShown = computed(() => !loading.value && sections.value.every((s) => !s.members.length));

// Anyone can look at a list; marking it is for its ushers (and administrators).
const canMark = computed(() => canMarkGathering(gathering.value, services.value ?? []));

const timeOf = (iso) =>
    iso ? new Date(iso).toLocaleTimeString('en-GB', { hour: 'numeric', minute: '2-digit', hour12: true }).replace(' ', '') : '';

/** "Marked by Esi at 9:14am", or "by you". Marks from before the app recorded it say nothing. */
function markedLine(m) {
    const mark = markOf(gathering.value, m.id);
    if (!mark?.by) return '';
    const who = mark.by === auth.user?.id ? 'you' : (mark.name ?? 'someone').split(' ')[0];
    return `Marked by ${who}${mark.at ? ` at ${timeOf(mark.at)}` : ''}`;
}

const canManage = computed(() => can('manage'));

// When it can be marked. A service with set times opens an hour before it starts and closes
// when it ends, unless someone allowed keeps it open longer. Administrators can always mark.
const now = useNow();
const options = useOptions();
const timeState = computed(() =>
    gathering.value && service.value
        ? markingState(service.value, services.value ?? [], gathering.value.held_on, now.value, gathering.value.kept_open, options.value.marking_opens_before ?? 60)
        : { timed: false, open: true },
);
const canTap = computed(() => canMark.value && (canManage.value || timeState.value.open));
const keeper = computed(() => Boolean(service.value && canKeepOpen(service.value, services.value ?? [])));

/** "Open for marking until 9:30am", "Kept open for marking until 10:30am by Kwame", "Closed for marking at 9:30am". */
const timeLine = computed(() => {
    const s = timeState.value;
    if (!s.timed) return '';
    if (s.open && s.kept) {
        const kept = gathering.value.kept_open ?? {};
        const by = kept.by && kept.by === auth.user?.id ? 'you' : (kept.name ?? '').split(' ')[0];
        return `Kept open for marking until ${whenLabel(s.until, now.value)}${by ? ` by ${by}` : ''}`;
    }
    if (s.open) return `Open for marking until ${whenLabel(s.until, now.value)}`;
    if (s.opens) return `Opens for marking ${atWhen(s.opens, now.value)}`;
    if (s.closed) return `Closed for marking ${atWhen(s.closed, now.value)}`;
    return `Closed for marking: ${service.value.name} isn't held on this day`;
});
// Someone assigned to mark it, while it is closed to them.
const closedToMe = computed(() => canMark.value && !canTap.value);

const keepingOpen = ref(false);

async function chooseKeepOpen(until) {
    keepingOpen.value = false;
    await keepOpen(props.id, until);
    toast(`${service.value.name} is open for marking until ${whenLabel(until, new Date())}`);
}

function toggle(member) {
    if (canTap.value) togglePresent(props.id, member.id);
}

function countVisitor(by) {
    if (canTap.value) changeVisitors(props.id, by);
}
const confirming = ref(false);

async function remove() {
    const title = gathering.value.title;
    confirming.value = false;
    router.replace('/attendance');
    await deleteGathering(props.id);
    toast(`Attendance for ${title} deleted`);
}
</script>

<template>
    <main class="page">
        <TopBar fallback="/attendance" />

        <div v-if="gathering === null" class="mt-10">
            <p class="text-section">This attendance list isn't on this phone.</p>
            <p class="mt-2 text-ink-soft">It may have been deleted by an administrator.</p>
            <RouterLink to="/attendance" class="btn btn-outline mt-6">See all attendance</RouterLink>
        </div>

        <template v-else-if="gathering">
            <p v-if="parentName" class="mt-2 text-meta font-semibold text-brand">{{ parentName }}</p>
            <h1 class="text-title font-bold tracking-tight" :class="parentName ? '' : 'mt-2'">{{ service?.name ?? gathering.title }}</h1>
            <p class="mt-1 text-ink-soft">{{ dayAndDate(gathering.held_on) }}</p>

            <!-- When it can be marked, for a service with set times -->
            <div v-if="timeState.timed" class="mt-2 flex flex-wrap items-center gap-x-2">
                <p class="flex min-h-11 items-center gap-1.5 text-meta font-semibold" :class="timeState.open ? 'text-brand' : 'text-umber'">
                    <Icon name="clock" class="size-4 shrink-0" />
                    {{ timeLine }}
                </p>
                <button v-if="keeper && !closedToMe" type="button" class="btn btn-quiet -ml-1 px-2 text-meta" @click="keepingOpen = true">
                    {{ timeState.open ? 'Keep open longer' : timeState.opens ? 'Open it now' : 'Open it again' }}
                </button>
            </div>
            <p v-if="timeState.timed && !timeState.open && canManage" class="text-meta text-ink-soft">
                As an administrator, you can still change it. Open it again to let the people who mark it carry on.
            </p>
            <div v-if="closedToMe" class="mt-3 rounded-xl bg-marigold-soft px-4 py-3 text-umber" role="status">
                <p>
                    {{ timeState.opens
                        ? `You can start marking ${atWhen(timeState.opens, now)}.`
                        : 'Marking is closed. You can still see who came.' }}
                    <template v-if="!keeper">
                        {{ timeState.opens ? 'An administrator can open it earlier.' : 'If someone was missed, an administrator can open it again.' }}
                    </template>
                </p>
                <button v-if="keeper" type="button" class="btn btn-outline mt-3 border-umber/40 text-umber" @click="keepingOpen = true">
                    <Icon name="clock" class="size-5" />
                    {{ timeState.opens ? 'Open it now' : 'Open it again' }}
                </button>
            </div>

            <div class="mt-5 grid grid-cols-2 gap-3">
                <div class="rounded-2xl bg-brand px-4 py-3.5 text-on-brand">
                    <p class="text-[2.25rem] leading-none font-bold tabular-nums" aria-live="polite">{{ presentCount }}</p>
                    <p class="mt-1.5 text-meta">{{ presentCount === 1 ? 'member' : 'members' }} present</p>
                </div>
                <div class="rounded-2xl bg-paper px-2 py-2 shadow-[inset_0_0_0_1.5px_var(--color-line)]">
                    <div class="flex items-center justify-between">
                        <button type="button" class="btn-icon text-brand" :disabled="!canTap || !visitors" @click="countVisitor(-1)">
                            <Icon name="minus" class="size-5" />
                            <span class="sr-only">One visitor fewer</span>
                        </button>
                        <span class="text-[2.25rem] leading-none font-bold tabular-nums" aria-live="polite">{{ visitors }}</span>
                        <button type="button" class="btn-icon text-brand" :disabled="!canTap" @click="countVisitor(1)">
                            <Icon name="plus" class="size-5" />
                            <span class="sr-only">One more visitor</span>
                        </button>
                    </div>
                    <p class="text-center text-meta text-ink-soft">{{ visitors === 1 ? 'visitor' : 'visitors' }}</p>
                </div>
            </div>
            <p class="mt-2 text-meta text-ink-soft">
                {{ presentCount + visitors }} in all. Visitors are people who aren't in the directory.
            </p>
            <p v-if="!canMark" class="mt-3 rounded-xl bg-marigold-soft px-4 py-3 text-umber">
                You can see who came.
                {{ service
                    ? `Only administrators and the people assigned to mark ${serviceLabel(service, services ?? [])} can mark it. Ask an administrator if you should.`
                    : 'Only administrators mark this list.' }}
            </p>

            <div class="sticky-bar below-top-bar sticky z-10 -mx-5 mt-4 px-5 pt-2 pb-3">
                <label class="relative block">
                    <span class="sr-only">Find a person</span>
                    <Icon name="search" class="pointer-events-none absolute top-1/2 left-3.5 size-5 -translate-y-1/2 text-ink-soft" />
                    <input
                        v-model="query"
                        type="search"
                        class="field-input pr-12 pl-11"
                        placeholder="Find a person"
                        autocomplete="off"
                        enterkeyhint="search"
                    />
                    <button v-if="query" type="button" class="btn-icon absolute top-0 right-0" aria-label="Clear search" @click="query = ''">
                        <Icon name="close" class="size-5" />
                    </button>
                </label>
                <ScrollRow class="mt-3" role="group" aria-label="Show">
                    <button type="button" class="chip px-3.5 text-[0.9375rem]" :aria-pressed="show === 'all'" @click="show = 'all'">{{ narrowed ? 'On this list' : 'All' }} {{ counts.all }}</button>
                    <button type="button" class="chip px-3.5 text-[0.9375rem]" :aria-pressed="show === 'present'" @click="show = 'present'">Present {{ counts.present }}</button>
                    <button type="button" class="chip px-3.5 text-[0.9375rem]" :aria-pressed="show === 'missing'" @click="show = 'missing'">Not marked {{ counts.missing }}</button>
                </ScrollRow>
            </div>

            <p v-if="members && !members.length" class="mt-6 text-ink-soft">No one is in the directory yet, so there's no one to mark.</p>
            <p v-else-if="narrowed && !loading && !counts.all && !query.trim() && show === 'all'" class="mt-6 rounded-xl bg-brand-soft px-4 py-3">
                No one is on the {{ service.name }} list yet. Tap the people who came below, or find them by name. Everyone marked here is
                on the list from next time.
            </p>
            <p v-else-if="nothingShown" class="mt-6 text-ink-soft">
                {{ query.trim() ? `No one matches “${query.trim()}”.` : show === 'present' ? 'No one is marked present yet.' : 'Everyone is marked present.' }}
            </p>

            <section v-for="section in loading ? [] : sections" :key="section.key" :aria-label="section.title || 'Members'" class="mt-1">
                <h2 v-if="section.title" class="mt-4 border-b border-line pb-1 text-name font-bold text-brand">
                    {{ section.title }}
                    <span v-if="section.note" class="ml-1 text-meta font-medium text-ink-soft">{{ section.note }}</span>
                </h2>
                <ul>
                    <li v-for="m in section.members" :key="m.id">
                        <button
                            type="button"
                            role="checkbox"
                            :aria-checked="present.has(m.id)"
                            :disabled="!canTap"
                            class="-mx-3 flex w-[calc(100%+1.5rem)] items-center gap-3 rounded-2xl px-3 py-2.5 text-left aria-checked:bg-brand-soft"
                            @click="toggle(m)"
                        >
                            <MemberPhoto :member="m" :size="44" />
                            <span class="min-w-0 flex-1">
                                <span class="block truncate font-semibold"><PersonName :member="m" /></span>
                                <span v-if="placeOf(m)" class="block truncate text-meta text-ink-soft">{{ placeOf(m) }}</span>
                                <span v-if="present.has(m.id) && markedLine(m)" class="block truncate text-meta text-brand">{{ markedLine(m) }}</span>
                            </span>
                            <span
                                class="grid size-9 shrink-0 place-items-center rounded-full"
                                :class="present.has(m.id) ? 'bg-brand text-on-brand' : 'text-transparent shadow-[inset_0_0_0_2px_var(--color-line)]'"
                                aria-hidden="true"
                            >
                                <Icon name="check" class="size-5" />
                            </span>
                        </button>
                    </li>
                </ul>
            </section>

            <button v-if="canManage" type="button" class="btn btn-danger-quiet mt-10 -ml-3" @click="confirming = true">
                <Icon name="trash" class="size-5" />
                Delete this list
            </button>
        </template>

        <KeepOpenSheet
            :open="keepingOpen"
            :name="service?.name ?? ''"
            :state="timeState"
            :now="now"
            @close="keepingOpen = false"
            @choose="chooseKeepOpen"
        />

        <Sheet :open="confirming" :title="`Delete attendance for ${gathering?.title ?? 'this'}?`" @close="confirming = false">
            <p class="mt-2 text-ink-soft">This removes the list and its {{ presentCount }} marks from every phone.</p>
            <div class="mt-6 grid gap-3">
                <button type="button" class="btn btn-danger" @click="remove">Delete list</button>
                <button type="button" class="btn btn-outline" @click="confirming = false">Keep it</button>
            </div>
        </Sheet>
    </main>
</template>

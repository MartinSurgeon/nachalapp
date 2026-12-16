<script setup>
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import Icon from '../components/Icon.vue';
import ScrollRow from '../components/ScrollRow.vue';
import MemberPhoto from '../components/MemberPhoto.vue';
import PersonName from '../components/PersonName.vue';
import Sheet from '../components/Sheet.vue';
import TopBar from '../components/TopBar.vue';
import { can } from '../auth';
import { changeVisitors, deleteGathering, togglePresent } from '../attendance';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { toast } from '../toast';
import { byName, dayAndDate } from '../util';
import { placeOf } from '../area-store';

/*
  Taking attendance: tap a person to mark them present, tap again to undo.
  Each tap is saved on this phone at once and uploads when there's a connection.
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
    const here = all.filter((m) => present.value.has(m.id)).length;
    return { all: all.length, present: here, missing: all.length - here };
});

// For a ministry's meeting, its own members come first.
const sections = computed(() => {
    const q = normalize(query.value.trim());
    const list = (members.value ?? [])
        .filter((m) => show.value === 'all' || (show.value === 'present') === present.value.has(m.id))
        .filter((m) => !q || normalize(`${m.first_name} ${m.last_name} ${placeOf(m)}`).includes(q))
        .sort(byName);
    const ministryId = gathering.value?.ministry_id;
    if (!ministryId || !ministry.value) return [{ key: 'all', title: '', members: list }];
    const inMinistry = list.filter((m) => m.ministry_ids?.includes(ministryId));
    const others = list.filter((m) => !m.ministry_ids?.includes(ministryId));
    return [
        { key: 'ministry', title: `${ministry.value.name} members`, members: inMinistry },
        { key: 'others', title: 'Everyone else', members: others },
    ].filter((s) => s.members.length);
});

const nothingShown = computed(() => sections.value.every((s) => !s.members.length));

// Anyone can look at a list; marking people needs permission.
const canMark = computed(() => can('take_attendance'));

function toggle(member) {
    if (canMark.value) togglePresent(props.id, member.id);
}

function countVisitor(by) {
    if (canMark.value) changeVisitors(props.id, by);
}

const canManage = computed(() => can('manage'));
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
            <h1 class="mt-2 text-title font-bold tracking-tight">{{ gathering.title }}</h1>
            <p class="mt-1 text-ink-soft">{{ dayAndDate(gathering.held_on) }}</p>

            <div class="mt-5 grid grid-cols-2 gap-3">
                <div class="rounded-2xl bg-brand px-4 py-3.5 text-on-brand">
                    <p class="text-[2.25rem] leading-none font-bold tabular-nums" aria-live="polite">{{ presentCount }}</p>
                    <p class="mt-1.5 text-meta">{{ presentCount === 1 ? 'member' : 'members' }} present</p>
                </div>
                <div class="rounded-2xl bg-paper px-2 py-2 shadow-[inset_0_0_0_1.5px_var(--color-line)]">
                    <div class="flex items-center justify-between">
                        <button type="button" class="btn-icon text-brand" :disabled="!canMark || !visitors" @click="countVisitor(-1)">
                            <Icon name="minus" class="size-5" />
                            <span class="sr-only">One visitor fewer</span>
                        </button>
                        <span class="text-[2.25rem] leading-none font-bold tabular-nums" aria-live="polite">{{ visitors }}</span>
                        <button type="button" class="btn-icon text-brand" :disabled="!canMark" @click="countVisitor(1)">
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
                You can see who came. To mark people, ask an administrator to let you take attendance.
            </p>

            <div class="sticky-bar sticky top-0 z-10 -mx-5 mt-4 px-5 pt-2 pb-3">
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
                    <button type="button" class="chip px-3.5 text-[0.9375rem]" :aria-pressed="show === 'all'" @click="show = 'all'">All {{ counts.all }}</button>
                    <button type="button" class="chip px-3.5 text-[0.9375rem]" :aria-pressed="show === 'present'" @click="show = 'present'">Present {{ counts.present }}</button>
                    <button type="button" class="chip px-3.5 text-[0.9375rem]" :aria-pressed="show === 'missing'" @click="show = 'missing'">Not marked {{ counts.missing }}</button>
                </ScrollRow>
            </div>

            <p v-if="members && !members.length" class="mt-6 text-ink-soft">No one is in the directory yet, so there's no one to mark.</p>
            <p v-else-if="nothingShown" class="mt-6 text-ink-soft">
                {{ query.trim() ? `No one matches “${query.trim()}”.` : show === 'present' ? 'No one is marked present yet.' : 'Everyone is marked present.' }}
            </p>

            <section v-for="section in sections" :key="section.key" :aria-label="section.title || 'Members'" class="mt-1">
                <h2 v-if="section.title" class="mt-4 border-b border-line pb-1 text-name font-bold text-brand">{{ section.title }}</h2>
                <ul>
                    <li v-for="m in section.members" :key="m.id">
                        <button
                            type="button"
                            role="checkbox"
                            :aria-checked="present.has(m.id)"
                            :disabled="!canMark"
                            class="-mx-3 flex w-[calc(100%+1.5rem)] items-center gap-3 rounded-2xl px-3 py-2.5 text-left aria-checked:bg-brand-soft"
                            @click="toggle(m)"
                        >
                            <MemberPhoto :member="m" :size="44" />
                            <span class="min-w-0 flex-1">
                                <span class="block truncate font-semibold"><PersonName :member="m" /></span>
                                <span v-if="placeOf(m)" class="block truncate text-meta text-ink-soft">{{ placeOf(m) }}</span>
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

        <Sheet :open="confirming" :title="`Delete attendance for ${gathering?.title ?? 'this'}?`" @close="confirming = false">
            <p class="mt-2 text-ink-soft">This removes the list and its {{ presentCount }} marks from every phone.</p>
            <div class="mt-6 grid gap-3">
                <button type="button" class="btn btn-danger" @click="remove">Delete list</button>
                <button type="button" class="btn btn-outline" @click="confirming = false">Keep it</button>
            </div>
        </Sheet>
    </main>
</template>

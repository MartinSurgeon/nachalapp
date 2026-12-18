<script setup>
import { computed, reactive, ref } from 'vue';
import Icon from '../components/Icon.vue';
import MemberPhoto from '../components/MemberPhoto.vue';
import Sheet from '../components/Sheet.vue';
import TopBar from '../components/TopBar.vue';
import { can } from '../auth';
import { errorMessage, isNetworkError } from '../api';
import { areaKey, lookAlikes, placeOf, tidyAreaName } from '../area-store';
import { createArea, deleteArea, mergeArea, renameArea } from '../areas';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { activeMembers } from '../members';
import { syncState } from '../sync';
import { toast } from '../toast';
import { byName, people } from '../util';

/*
  The church's list of areas where members live. Each person gets one, so grouping and texting by
  area reach everyone. Two names for one place ("Adenta" and "Adentan") can be merged: everyone
  moves into one, and the other comes off the list. Only administrators delete an area.
*/
const list = useLiveQuery(() => db.areas.toArray());
const members = useLiveQuery(() => activeMembers());
const canEdit = computed(() => can('manage_ministries'));
const canDelete = computed(() => can('manage'));

const rows = computed(() => {
    const inArea = new Map();
    for (const m of members.value ?? []) {
        if (m.area_id == null) continue;
        if (!inArea.has(m.area_id)) inArea.set(m.area_id, []);
        inArea.get(m.area_id).push(m);
    }
    return [...(list.value ?? [])]
        .sort((a, b) => a.name.localeCompare(b.name))
        .map((area) => ({ ...area, people: (inArea.get(area.id) ?? []).sort(byName) }));
});
const withoutArea = computed(() => (members.value ?? []).filter((m) => !placeOf(m)).length);

// Names so alike they may be one place. "They're different" is remembered on this phone.
const DIFFERENT_KEY = 'nachal.areasDifferent';
const pairKey = (a, b) => [a.id, b.id].sort((x, y) => x - y).join('-');
const different = ref(new Set(JSON.parse(localStorage.getItem(DIFFERENT_KEY) ?? '[]')));
const suggestions = computed(() =>
    canEdit.value ? lookAlikes(rows.value).filter(([a, b]) => !different.value.has(pairKey(a, b))).slice(0, 3) : [],
);

function keepBoth(a, b) {
    different.value = new Set([...different.value, pairKey(a, b)]);
    localStorage.setItem(DIFFERENT_KEY, JSON.stringify([...different.value]));
}

const OFFLINE = "You're offline. Connect to the internet to change areas.";
const describe = (e, fallback) => (isNetworkError(e) ? OFFLINE : errorMessage(e, fallback));

// One sheet, in steps: 'edit' (add or rename), 'merge' (choose where to), 'confirm-merge', 'delete'.
const step = ref(null);
const editing = ref(null); // the area being renamed, merged or deleted; null when adding
const form = reactive({ name: '' });
const mergeInto = ref(null);
const error = ref('');
const busy = ref(false);

const typedName = computed(() => tidyAreaName(form.name));
// Another area already has the typed name: offer to merge instead of making a second one.
const sameAs = computed(() =>
    typedName.value ? rows.value.find((r) => areaKey(r.name) === areaKey(typedName.value) && r.id !== editing.value?.id) ?? null : null,
);
const mergeChoices = computed(() => rows.value.filter((r) => r.id !== editing.value?.id));

const sheetTitle = computed(() => {
    switch (step.value) {
        case 'edit':
            return editing.value ? 'Edit area' : 'New area';
        case 'merge':
            return `Merge ${editing.value?.name} into…`;
        case 'confirm-merge':
            return `Merge ${editing.value?.name} into ${mergeInto.value?.name}?`;
        case 'delete':
            return `Delete ${editing.value?.name}?`;
        default:
            return '';
    }
});

function openEdit(row = null) {
    editing.value = row;
    form.name = row?.name ?? '';
    error.value = '';
    step.value = 'edit';
}

function openMerge(from, into = null) {
    editing.value = from;
    mergeInto.value = into;
    error.value = '';
    step.value = into ? 'confirm-merge' : 'merge';
}

function close() {
    step.value = null;
}

async function save() {
    const name = typedName.value;
    if (!name) {
        error.value = 'Type the name of the area, like Adenta.';
        return;
    }
    if (sameAs.value) return;
    busy.value = true;
    try {
        if (editing.value) {
            await renameArea(editing.value.id, name);
            toast('Area saved');
        } else {
            await createArea(name);
            toast(`${name} added`);
        }
        close();
    } catch (e) {
        error.value = describe(e, "The area couldn't be saved. Try again in a moment.");
    } finally {
        busy.value = false;
    }
}

async function merge() {
    const from = editing.value;
    const into = mergeInto.value;
    busy.value = true;
    try {
        await mergeArea(from.id, into.id);
        toast(`${from.name} merged into ${into.name}`);
        close();
    } catch (e) {
        error.value = describe(e, "The areas couldn't be merged. Try again in a moment.");
    } finally {
        busy.value = false;
    }
}

async function remove() {
    const { id, name } = editing.value;
    busy.value = true;
    try {
        await deleteArea(id);
        toast(`${name} deleted`);
        close();
    } catch (e) {
        error.value = describe(e, "The area couldn't be deleted. Try again in a moment.");
    } finally {
        busy.value = false;
    }
}

// "The 1 person in Adentan moves to Adenta" / "The 3 people in Adentan move to Adenta".
function whoMoves(from, into) {
    const n = from.people.length;
    if (!n) return `No one is in ${from.name}`;
    return n === 1 ? `The 1 person in ${from.name} moves to ${into.name}` : `The ${n} people in ${from.name} move to ${into.name}`;
}

function whoStays(area) {
    const n = area.people.length;
    if (!n) return `No one is in ${area.name}.`;
    const who = n === 1 ? `The 1 person in ${area.name} stays` : `The ${n} people in ${area.name} stay`;
    return `${who} in the directory, with no area. If ${area.name} is another name for a place in the list, merge it instead.`;
}
</script>

<template>
    <main class="page">
        <TopBar fallback="/settings" />
        <h1 class="mt-2 text-title font-bold tracking-tight">Areas</h1>
        <p class="mt-2 text-ink-soft">Where members live. Give each person an area, so you can group them and text everyone in one area.</p>

        <button v-if="canEdit" type="button" class="btn btn-outline mt-6" @click="openEdit()">
            <Icon name="plus" class="size-5" />
            Add area
        </button>

        <section v-if="suggestions.length" class="mt-6 space-y-3" aria-label="Areas that may be the same place">
            <div v-for="[a, b] in suggestions" :key="`${a.id}-${b.id}`" class="rounded-2xl bg-marigold-soft px-4 py-3.5 text-umber">
                <p class="font-semibold">“{{ a.name }}” and “{{ b.name }}” look alike. Are they the same place?</p>
                <p class="mt-0.5 text-meta">{{ a.name }}: {{ people(a.people.length).toLowerCase() }}. {{ b.name }}: {{ people(b.people.length).toLowerCase() }}.</p>
                <div class="mt-2 -ml-3 flex flex-wrap gap-x-1">
                    <button type="button" class="btn btn-quiet min-h-11 text-umber" @click="openMerge(b, a)">Merge into {{ a.name }}</button>
                    <button type="button" class="btn btn-quiet min-h-11 text-umber" @click="keepBoth(a, b)">They're different</button>
                </div>
            </div>
        </section>

        <template v-if="list !== undefined">
            <div v-if="!rows.length" class="mt-8">
                <p class="text-section">No areas yet.</p>
                <p class="mt-2 text-ink-soft">
                    {{ canEdit ? 'Add the areas your members live in, like Adenta or Kasoa.' : 'An administrator can add the areas your members live in.' }}
                </p>
            </div>

            <ul v-else class="mt-6 divide-y divide-line border-y border-line">
                <li v-for="row in rows" :key="row.id" class="flex items-center gap-3 py-3">
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-name font-semibold">{{ row.name }}</p>
                        <p class="text-meta text-ink-soft">{{ people(row.people.length) }}</p>
                    </div>
                    <div class="flex shrink-0 gap-1" aria-hidden="true">
                        <MemberPhoto v-for="person in row.people.slice(0, 3)" :key="person.id" :member="person" :size="34" />
                    </div>
                    <button
                        v-if="canEdit"
                        type="button"
                        class="btn-icon -mr-3 shrink-0 text-ink-soft"
                        :aria-label="`Change ${row.name}`"
                        @click="openEdit(row)"
                    >
                        <Icon name="edit" class="size-5" />
                    </button>
                </li>
            </ul>

            <div v-if="rows.length && withoutArea" class="mt-4">
                <p class="text-ink-soft">{{ withoutArea === 1 ? '1 person has' : `${withoutArea} people have` }} no area yet.</p>
                <RouterLink :to="{ path: '/members', query: { group: 'location' } }" class="btn btn-outline mt-3">
                    <Icon name="members" class="size-5" />
                    See who has no area
                </RouterLink>
            </div>
        </template>

        <Sheet :open="Boolean(step)" :title="sheetTitle" @close="close">
            <!-- Add or rename -->
            <form v-if="step === 'edit'" class="mt-5 space-y-5" novalidate @submit.prevent="save">
                <div>
                    <label for="area-name" class="field-label">Name</label>
                    <input
                        id="area-name"
                        v-model="form.name"
                        data-autofocus
                        class="field-input"
                        maxlength="80"
                        autocomplete="off"
                        autocapitalize="words"
                        placeholder="Adenta"
                        :aria-invalid="error ? 'true' : undefined"
                        :aria-describedby="error ? 'area-error' : sameAs ? 'area-same' : undefined"
                        @input="error = ''"
                    />
                </div>
                <div v-if="sameAs" id="area-same" class="rounded-xl bg-marigold-soft px-4 py-3 text-umber">
                    <p>{{ sameAs.name }} is already in the list.</p>
                    <button
                        v-if="editing"
                        type="button"
                        class="btn btn-quiet mt-1 -ml-3 min-h-11 text-umber"
                        @click="openMerge(editing, sameAs)"
                    >
                        Merge {{ editing.name }} into {{ sameAs.name }}
                    </button>
                    <p v-else class="mt-1 text-meta">Choose it on each person's page instead of adding it again.</p>
                </div>
                <p v-if="error" id="area-error" class="field-error">{{ error }}</p>
                <p v-else-if="!syncState.online" class="field-hint">{{ OFFLINE }}</p>
                <div class="grid gap-3 pt-1">
                    <button type="submit" class="btn btn-primary" :disabled="busy || Boolean(sameAs)">{{ editing ? 'Save area' : 'Add area' }}</button>
                    <button v-if="editing && mergeChoices.length" type="button" class="btn btn-outline" @click="openMerge(editing)">
                        Merge into another area
                    </button>
                    <button v-if="editing && canDelete" type="button" class="btn btn-danger-quiet" @click="step = 'delete'; error = ''">
                        <Icon name="trash" class="size-5" />
                        Delete area
                    </button>
                </div>
            </form>

            <!-- Choose where to merge -->
            <template v-else-if="step === 'merge' && editing">
                <p class="mt-2 text-ink-soft">Choose the area {{ editing.name }} is really part of. Everyone in it moves there.</p>
                <div class="mt-4 grid gap-2">
                    <button v-for="r in mergeChoices" :key="r.id" type="button" class="option justify-between gap-3" @click="openMerge(editing, r)">
                        <span class="min-w-0 truncate">{{ r.name }}</span>
                        <span class="shrink-0 text-meta font-medium text-ink-soft">{{ people(r.people.length) }}</span>
                    </button>
                </div>
            </template>

            <!-- Confirm the merge -->
            <template v-else-if="step === 'confirm-merge' && editing && mergeInto">
                <p class="mt-2 text-ink-soft">{{ whoMoves(editing, mergeInto) }}, and {{ editing.name }} comes off the list. This can't be undone.</p>
                <p v-if="error" class="field-error">{{ error }}</p>
                <div class="mt-6 grid gap-3">
                    <button type="button" class="btn btn-primary" :disabled="busy || !syncState.online" @click="merge">Merge areas</button>
                    <button type="button" class="btn btn-outline" @click="close">Keep both</button>
                </div>
                <p v-if="!syncState.online" class="field-hint">{{ OFFLINE }}</p>
            </template>

            <!-- Delete -->
            <template v-else-if="step === 'delete' && editing">
                <p class="mt-2 text-ink-soft">{{ whoStays(editing) }}</p>
                <p v-if="error" class="field-error">{{ error }}</p>
                <div class="mt-6 grid gap-3">
                    <button type="button" class="btn btn-danger" :disabled="busy || !syncState.online" @click="remove">Delete area</button>
                    <button type="button" class="btn btn-outline" @click="close">Keep {{ editing.name }}</button>
                </div>
                <p v-if="!syncState.online" class="field-hint">{{ OFFLINE }}</p>
            </template>
        </Sheet>
    </main>
</template>

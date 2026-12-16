<script setup>
import { computed, nextTick, ref } from 'vue';
import Icon from '../components/Icon.vue';
import MemberPhoto from '../components/MemberPhoto.vue';
import PageHeader from '../components/PageHeader.vue';
import Sheet from '../components/Sheet.vue';
import { auth, can } from '../auth';
import { errorMessage, isNetworkError } from '../api';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { activeMembers } from '../members';
import { createMinistry, deleteMinistry, renameMinistry } from '../ministries';
import { syncState } from '../sync';
import { toast } from '../toast';
import { byName, people } from '../util';
import { titleColour } from '../title-store';

const ministries = useLiveQuery(() => db.ministries.orderBy('name').toArray());
const members = useLiveQuery(() => activeMembers());
// Workers may be allowed to add and rename ministries; deleting one stays with administrators.
const canEdit = computed(() => can('manage_ministries'));
const canDelete = computed(() => can('manage'));
const titles = useLiveQuery(() => db.titles.orderBy('id').toArray());

const rows = computed(() =>
    (ministries.value ?? []).map((ministry) => ({
        ...ministry,
        people: (members.value ?? []).filter((m) => m.ministry_ids?.includes(ministry.id)).sort(byName),
    })),
);

const OFFLINE = "You're offline. Connect to the internet to change ministries.";
const describe = (e, fallback) => (isNetworkError(e) ? OFFLINE : errorMessage(e, fallback));

// Adding
const adding = ref(false);
const newName = ref('');
const addError = ref('');
const busy = ref(false);
const addInput = ref(null);

async function startAdding() {
    adding.value = true;
    addError.value = '';
    await nextTick();
    addInput.value?.focus();
}

async function add() {
    const name = newName.value.trim();
    if (!name) {
        addError.value = 'Enter a name for the ministry.';
        return;
    }
    busy.value = true;
    try {
        await createMinistry(name);
        toast(`${name} added`);
        newName.value = '';
        adding.value = false;
    } catch (e) {
        addError.value = describe(e, "The ministry couldn't be added. Try again in a moment.");
    } finally {
        busy.value = false;
    }
}

// Renaming and deleting
const editing = ref(null);
const editName = ref('');
const editError = ref('');
const confirmingDelete = ref(false);

function openEditor(row) {
    editing.value = row;
    editName.value = row.name;
    editError.value = '';
    confirmingDelete.value = false;
}

function closeEditor() {
    editing.value = null;
}

async function saveName() {
    const name = editName.value.trim();
    if (!name) {
        editError.value = 'Enter a name for the ministry.';
        return;
    }
    busy.value = true;
    try {
        await renameMinistry(editing.value.id, name);
        toast('Name saved');
        closeEditor();
    } catch (e) {
        editError.value = describe(e, "The name couldn't be saved. Try again in a moment.");
    } finally {
        busy.value = false;
    }
}

async function remove() {
    const { id, name } = editing.value;
    busy.value = true;
    try {
        await deleteMinistry(id);
        toast(`${name} deleted`);
        closeEditor();
    } catch (e) {
        editError.value = describe(e, "The ministry couldn't be deleted. Try again in a moment.");
        confirmingDelete.value = false;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <main class="page">
        <PageHeader
            title="Ministries"
            :subtitle="ministries?.length ? `${ministries.length} ${ministries.length === 1 ? 'ministry' : 'ministries'}` : ''"
        />

        <div v-if="canEdit" class="mb-4">
            <button v-if="!adding" type="button" class="btn btn-outline" @click="startAdding">
                <Icon name="plus" class="size-5" />
                Add ministry
            </button>
            <form v-else class="rounded-2xl bg-paper p-4 shadow-[inset_0_0_0_1.5px_var(--color-line)]" novalidate @submit.prevent="add">
                <label for="new-ministry" class="field-label">Name of the ministry</label>
                <input
                    id="new-ministry"
                    ref="addInput"
                    v-model="newName"
                    class="field-input"
                    maxlength="80"
                    autocapitalize="words"
                    :aria-invalid="addError ? 'true' : undefined"
                    aria-describedby="new-ministry-error"
                />
                <p v-if="addError" id="new-ministry-error" class="field-error">{{ addError }}</p>
                <p v-else-if="!syncState.online" class="field-hint">{{ OFFLINE }}</p>
                <div class="mt-4 flex gap-2">
                    <button type="submit" class="btn btn-primary" :disabled="busy">Add ministry</button>
                    <button type="button" class="btn btn-quiet" @click="adding = false; newName = ''; addError = ''">Cancel</button>
                </div>
            </form>
        </div>

        <template v-if="ministries !== undefined">
            <div v-if="!rows.length" class="mt-6">
                <p class="text-section">No ministries yet.</p>
                <p class="mt-2 text-ink-soft">
                    {{ auth.user?.scoped
                        ? "You don't lead a ministry yet. Ask an administrator to choose yours."
                        : canEdit ? 'Add the ministries your church runs, like Choir or Ushering.' : 'An administrator can add the ministries your church runs.' }}
                </p>
            </div>

            <ul v-else class="divide-y divide-line border-y border-line">
                <li v-for="row in rows" :key="row.id" class="flex items-center gap-2">
                    <RouterLink
                        :to="{ path: '/members', query: { ministry: row.id } }"
                        class="flex min-w-0 flex-1 items-center gap-4 py-4"
                    >
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-name font-semibold">{{ row.name }}</p>
                            <p class="text-meta text-ink-soft">{{ people(row.people.length) }}</p>
                            <p v-if="row.leader_names?.length" class="truncate text-meta text-brand">Led by {{ row.leader_names.join(' and ') }}</p>
                        </div>
                        <div class="flex shrink-0 gap-1" aria-hidden="true">
                            <MemberPhoto v-for="person in row.people.slice(0, 3)" :key="person.id" :member="person" :size="34" />
                        </div>
                    </RouterLink>
                    <button
                        v-if="canEdit"
                        type="button"
                        class="btn-icon -mr-3 shrink-0 text-ink-soft"
                        :aria-label="`${canDelete ? 'Rename or delete' : 'Rename'} ${row.name}`"
                        @click="openEditor(row)"
                    >
                        <Icon name="edit" class="size-5" />
                    </button>
                </li>
            </ul>
        </template>

        <RouterLink
            to="/titles"
            class="mt-8 flex min-h-16 items-center gap-3 rounded-2xl bg-paper px-4 py-3 shadow-[inset_0_0_0_1.5px_var(--color-line)] active:bg-brand-soft/60"
        >
            <span class="min-w-0 flex-1">
                <span class="block font-semibold">Titles</span>
                <span class="mt-1 flex flex-wrap gap-1.5">
                    <span v-for="t in titles ?? []" :key="t.id" class="title-badge" :class="titleColour(t).badge">{{ t.name }}</span>
                    <span v-if="titles && !titles.length" class="text-meta text-ink-soft">Such as Reverend or Pastor</span>
                </span>
            </span>
            <Icon name="chevron" class="size-5 shrink-0 text-ink-soft" />
        </RouterLink>

        <Sheet :open="Boolean(editing)" :title="confirmingDelete ? `Delete ${editing?.name}?` : 'Edit ministry'" @close="closeEditor">
            <template v-if="editing && !confirmingDelete">
                <form class="mt-5" novalidate @submit.prevent="saveName">
                    <label for="edit-ministry" class="field-label">Name</label>
                    <input
                        id="edit-ministry"
                        v-model="editName"
                        class="field-input"
                        maxlength="80"
                        :aria-invalid="editError ? 'true' : undefined"
                        aria-describedby="edit-ministry-error"
                    />
                    <p v-if="editError" id="edit-ministry-error" class="field-error">{{ editError }}</p>
                    <div class="mt-6 grid gap-3">
                        <button type="submit" class="btn btn-primary" :disabled="busy">Save name</button>
                        <button v-if="canDelete" type="button" class="btn btn-danger-quiet" @click="confirmingDelete = true">
                            <Icon name="trash" class="size-5" />
                            Delete ministry
                        </button>
                    </div>
                </form>
            </template>
            <template v-else-if="editing">
                <p class="mt-2 text-ink-soft">
                    {{ editing.people.length
                        ? `The ${people(editing.people.length).toLowerCase()} in it stay in the directory. Only the ministry is removed.`
                        : 'No one is in this ministry.' }}
                </p>
                <p v-if="editError" class="field-error">{{ editError }}</p>
                <div class="mt-6 grid gap-3">
                    <button type="button" class="btn btn-danger" :disabled="busy" @click="remove">Delete ministry</button>
                    <button type="button" class="btn btn-outline" @click="confirmingDelete = false">Keep {{ editing.name }}</button>
                </div>
            </template>
        </Sheet>
    </main>
</template>

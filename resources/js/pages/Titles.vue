<script setup>
import { computed, nextTick, reactive, ref } from 'vue';
import Icon from '../components/Icon.vue';
import MemberPhoto from '../components/MemberPhoto.vue';
import Sheet from '../components/Sheet.vue';
import TopBar from '../components/TopBar.vue';
import { can } from '../auth';
import { errorMessage, isNetworkError } from '../api';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { activeMembers } from '../members';
import { syncState } from '../sync';
import { titleColour } from '../title-store';
import { createTitle, deleteTitle, updateTitle } from '../titles';
import { toast } from '../toast';
import { byName, people } from '../util';

/*
  Titles such as Reverend (Rev.). The short form goes before each holder's name everywhere in the
  app and in texts' greetings. Each title keeps the colour the app gives it.
*/
const titles = useLiveQuery(() => db.titles.orderBy('id').toArray());
const members = useLiveQuery(() => activeMembers());
const canEdit = computed(() => can('manage_ministries'));
const canDelete = computed(() => can('manage'));

const rows = computed(() =>
    (titles.value ?? []).map((title) => ({
        ...title,
        people: (members.value ?? []).filter((m) => m.title_id === title.id).sort(byName),
    })),
);

const OFFLINE = "You're offline. Connect to the internet to change titles.";
const describe = (e, fallback) => (isNetworkError(e) ? OFFLINE : errorMessage(e, fallback));

// One sheet for adding and editing: editing is null when adding.
const open = ref(false);
const editing = ref(null);
const form = reactive({ name: '', short_name: '' });
const error = ref('');
const busy = ref(false);
const confirmingDelete = ref(false);
const nameInput = ref(null);

// How a name will look, as it's typed.
const preview = computed(() => {
    const prefix = form.short_name.trim() || form.name.trim();
    return prefix ? `${prefix} Kwame Mensah` : 'Kwame Mensah';
});

async function openSheet(row = null) {
    editing.value = row;
    Object.assign(form, { name: row?.name ?? '', short_name: row?.short_name ?? '' });
    error.value = '';
    confirmingDelete.value = false;
    open.value = true;
    await nextTick();
    nameInput.value?.focus();
}

function close() {
    open.value = false;
}

async function save() {
    const fields = { name: form.name.trim(), short_name: form.short_name.trim() };
    if (!fields.name) {
        error.value = 'Enter the title, like Reverend.';
        return;
    }
    busy.value = true;
    try {
        if (editing.value) {
            await updateTitle(editing.value.id, fields);
            toast('Title saved');
        } else {
            await createTitle(fields);
            toast(`${fields.name} added`);
        }
        close();
    } catch (e) {
        error.value = describe(e, "The title couldn't be saved. Try again in a moment.");
    } finally {
        busy.value = false;
    }
}

async function remove() {
    const { id, name } = editing.value;
    busy.value = true;
    try {
        await deleteTitle(id);
        toast(`${name} deleted`);
        close();
    } catch (e) {
        error.value = describe(e, "The title couldn't be deleted. Try again in a moment.");
        confirmingDelete.value = false;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <main class="page">
        <TopBar fallback="/ministries" />
        <h1 class="mt-2 text-title font-bold tracking-tight">Titles</h1>
        <p class="mt-2 text-ink-soft">The short form goes before the name, like Rev. Kwame Mensah, everywhere in the app and in texts.</p>

        <button v-if="canEdit" type="button" class="btn btn-outline mt-6 mb-4" @click="openSheet()">
            <Icon name="plus" class="size-5" />
            Add title
        </button>

        <template v-if="titles !== undefined">
            <div v-if="!rows.length" class="mt-6">
                <p class="text-section">No titles yet.</p>
                <p class="mt-2 text-ink-soft">
                    {{ canEdit ? 'Add the titles your church uses, like Reverend or Pastor.' : 'An administrator can add titles such as Reverend or Pastor.' }}
                </p>
            </div>

            <ul v-else class="mt-2 divide-y divide-line border-y border-line">
                <li v-for="row in rows" :key="row.id" class="flex items-center gap-3 py-3.5">
                    <div class="min-w-0 flex-1">
                        <p class="flex flex-wrap items-center gap-2">
                            <span class="title-badge" :class="titleColour(row).badge">{{ row.name }}</span>
                            <span v-if="row.short_name" class="text-meta font-semibold" :class="titleColour(row).text">{{ row.short_name }}</span>
                        </p>
                        <p class="mt-1 text-meta text-ink-soft">{{ people(row.people.length) }}</p>
                    </div>
                    <div class="flex shrink-0 gap-1" aria-hidden="true">
                        <MemberPhoto v-for="person in row.people.slice(0, 3)" :key="person.id" :member="person" :size="34" />
                    </div>
                    <button
                        v-if="canEdit"
                        type="button"
                        class="btn-icon -mr-3 shrink-0 text-ink-soft"
                        :aria-label="`${canDelete ? 'Change or delete' : 'Change'} ${row.name}`"
                        @click="openSheet(row)"
                    >
                        <Icon name="edit" class="size-5" />
                    </button>
                </li>
            </ul>
        </template>

        <Sheet :open="open" :title="confirmingDelete ? `Delete ${editing?.name}?` : editing ? 'Edit title' : 'New title'" @close="close">
            <form v-if="!confirmingDelete" class="mt-5 space-y-5" novalidate @submit.prevent="save">
                <div>
                    <label for="title-name" class="field-label">Title</label>
                    <input
                        id="title-name"
                        ref="nameInput"
                        v-model="form.name"
                        class="field-input"
                        maxlength="40"
                        autocapitalize="words"
                        placeholder="Reverend"
                        :aria-invalid="error ? 'true' : undefined"
                        aria-describedby="title-error"
                    />
                </div>
                <div>
                    <label for="title-short" class="field-label">Short form</label>
                    <input
                        id="title-short"
                        v-model="form.short_name"
                        class="field-input"
                        maxlength="12"
                        autocapitalize="words"
                        placeholder="Rev."
                        aria-describedby="title-short-hint"
                    />
                    <p id="title-short-hint" class="field-hint">
                        Shown before names: <span class="font-semibold text-ink">{{ preview }}</span>.
                        Leave it empty to use the whole title.
                    </p>
                </div>
                <p v-if="error" id="title-error" class="field-error">{{ error }}</p>
                <p v-else-if="!syncState.online" class="field-hint">{{ OFFLINE }}</p>
                <div class="grid gap-3 pt-1">
                    <button type="submit" class="btn btn-primary" :disabled="busy">{{ editing ? 'Save title' : 'Add title' }}</button>
                    <button v-if="editing && canDelete" type="button" class="btn btn-danger-quiet" @click="confirmingDelete = true">
                        <Icon name="trash" class="size-5" />
                        Delete title
                    </button>
                </div>
            </form>
            <template v-else-if="editing">
                <p class="mt-2 text-ink-soft">
                    {{ editing.people.length
                        ? `The ${people(editing.people.length).toLowerCase()} with this title stay in the directory. Only the title is removed from their names.`
                        : 'No one has this title.' }}
                </p>
                <p v-if="error" class="field-error">{{ error }}</p>
                <div class="mt-6 grid gap-3">
                    <button type="button" class="btn btn-danger" :disabled="busy" @click="remove">Delete title</button>
                    <button type="button" class="btn btn-outline" @click="confirmingDelete = false">Keep {{ editing.name }}</button>
                </div>
            </template>
        </Sheet>
    </main>
</template>

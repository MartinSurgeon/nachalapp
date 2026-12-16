<script setup>
import { computed, ref } from 'vue';
import Icon from './Icon.vue';
import Sheet from './Sheet.vue';
import { can } from '../auth';
import { errorMessage, isNetworkError } from '../api';
import { areaKey, tidyAreaName } from '../area-store';
import { createArea } from '../areas';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { activeMembers } from '../members';
import { syncState } from '../sync';
import { people } from '../util';

/*
  Choosing where someone lives from the church's list of areas, so everyone in Adenta is filed
  under the same Adenta. Search to find it quickly. Someone allowed to manage areas can add a
  missing one from here (it needs a connection); anyone else is told who can.
*/
const props = defineProps({
    modelValue: { type: Number, default: null },
    id: { type: String, default: 'area' },
    describedBy: { type: String, default: undefined },
});
const emit = defineEmits(['update:modelValue']);

const list = useLiveQuery(() => db.areas.toArray());
const members = useLiveQuery(() => activeMembers());
const canAdd = computed(() => can('manage_ministries'));

const counts = computed(() => {
    const map = new Map();
    for (const m of members.value ?? []) if (m.area_id != null) map.set(m.area_id, (map.get(m.area_id) ?? 0) + 1);
    return map;
});
const sorted = computed(() => [...(list.value ?? [])].sort((a, b) => a.name.localeCompare(b.name)));
const chosen = computed(() => sorted.value.find((a) => a.id === props.modelValue) ?? null);

const open = ref(false);
const query = ref('');
const error = ref('');
const adding = ref(false);

const fold = (text) => areaKey(text).normalize('NFD').replace(/[̀-ͯ]/g, '');
const typed = computed(() => tidyAreaName(query.value));
const matches = computed(() => {
    const q = fold(typed.value);
    return q ? sorted.value.filter((a) => fold(a.name).includes(q)) : sorted.value;
});
const exact = computed(() => sorted.value.find((a) => areaKey(a.name) === areaKey(typed.value)) ?? null);

// On a computer the search box is ready to type in; on a phone the keyboard waits for a tap, so the list stays in view.
const startInSearch = typeof window !== 'undefined' && window.matchMedia?.('(pointer: fine)').matches;

function openPicker() {
    query.value = '';
    error.value = '';
    open.value = true;
}

function choose(id) {
    emit('update:modelValue', id);
    open.value = false;
}

async function addTyped() {
    if (exact.value) return choose(exact.value.id);
    adding.value = true;
    error.value = '';
    try {
        const area = await createArea(typed.value);
        choose(area.id);
    } catch (e) {
        error.value = isNetworkError(e)
            ? "You're offline. Connect to the internet to add a new area."
            : errorMessage(e, "The area couldn't be added. Try again in a moment.");
    } finally {
        adding.value = false;
    }
}
</script>

<template>
    <button
        :id="id"
        type="button"
        class="field-input field-select flex items-center text-left"
        :aria-describedby="describedBy"
        aria-haspopup="dialog"
        @click="openPicker"
    >
        <span class="min-w-0 truncate" :class="!chosen && 'text-placeholder'">{{ chosen?.name ?? 'Choose an area' }}</span>
    </button>

    <Sheet :open="open" title="Which area?" @close="open = false">
        <label class="relative mt-4 block">
            <span class="sr-only">Search the areas</span>
            <Icon name="search" class="pointer-events-none absolute top-1/2 left-3.5 size-5 -translate-y-1/2 text-ink-soft" />
            <input
                v-model="query"
                type="search"
                class="field-input pl-11"
                placeholder="Search or type an area"
                autocomplete="off"
                autocapitalize="words"
                enterkeyhint="done"
                :data-autofocus="startInSearch ? '' : undefined"
                @keydown.enter.prevent="matches.length === 1 ? choose(matches[0].id) : exact && choose(exact.id)"
            />
        </label>

        <div class="mt-3 grid gap-2" role="radiogroup" aria-label="Areas">
            <button v-if="!typed" type="button" role="radio" class="option justify-between gap-3" :aria-checked="modelValue === null" @click="choose(null)">
                <span class="text-ink-soft">No area</span>
                <Icon v-if="modelValue === null" name="check" class="size-5 shrink-0 text-brand" />
            </button>
            <button
                v-for="a in matches"
                :key="a.id"
                type="button"
                role="radio"
                class="option justify-between gap-3"
                :aria-checked="modelValue === a.id"
                @click="choose(a.id)"
            >
                <span class="min-w-0 truncate">{{ a.name }}</span>
                <span class="flex shrink-0 items-center gap-2 text-meta font-medium text-ink-soft">
                    {{ counts.get(a.id) ? people(counts.get(a.id)) : '' }}
                    <Icon v-if="modelValue === a.id" name="check" class="size-5 text-brand" />
                </span>
            </button>
        </div>

        <template v-if="typed && !exact">
            <button v-if="canAdd" type="button" class="btn btn-outline mt-4 w-full" :disabled="adding || !syncState.online" @click="addTyped">
                <Icon name="plus" class="size-5" />
                {{ adding ? 'Adding…' : `Add “${typed}” as a new area` }}
            </button>
            <p v-if="error" class="field-error" role="alert">{{ error }}</p>
            <p v-else-if="canAdd && !syncState.online" class="field-hint">You're offline. Connect to the internet to add a new area.</p>
            <p v-else-if="!canAdd" class="mt-4 text-ink-soft">
                “{{ typed }}” isn't in the list. An administrator can add it. For now, write the place in Directions.
            </p>
        </template>
        <p v-else-if="!sorted.length" class="mt-4 text-ink-soft">
            No areas yet. {{ canAdd ? 'Type the first one above, like Adenta.' : 'An administrator can add them.' }}
        </p>
    </Sheet>
</template>

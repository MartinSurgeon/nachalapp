<script setup>
import { computed, ref } from 'vue';
import Icon from './Icon.vue';
import Sheet from './Sheet.vue';
import { areaKey, closeAreas, tidyAreaName } from '../area-store';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { activeMembers } from '../members';
import { people } from '../util';

/*
  Choosing where someone lives from the church's list of areas, so everyone in Adenta is filed
  under the same Adenta. Search to find it quickly. A place that isn't in the list yet is added
  right here, by anyone and even offline: the form keeps the new name (v-model:new-name) and the
  server adds the area when the person is saved. A name close to one already in the list
  ("Adentan" for Adenta) is offered first, so the list doesn't fill up with spellings.
*/
const props = defineProps({
    modelValue: { type: Number, default: null },
    id: { type: String, default: 'area' },
    describedBy: { type: String, default: undefined },
    newName: { type: String, default: '' },
});
const emit = defineEmits(['update:modelValue', 'update:newName']);

const list = useLiveQuery(() => db.areas.toArray());
const members = useLiveQuery(() => activeMembers());

const counts = computed(() => {
    const map = new Map();
    for (const m of members.value ?? []) if (m.area_id != null) map.set(m.area_id, (map.get(m.area_id) ?? 0) + 1);
    return map;
});
const sorted = computed(() => [...(list.value ?? [])].sort((a, b) => a.name.localeCompare(b.name)));
const chosen = computed(() => sorted.value.find((a) => a.id === props.modelValue) ?? null);

const open = ref(false);
const query = ref('');

const fold = (text) => areaKey(text).normalize('NFD').replace(/[̀-ͯ]/g, '');
const typed = computed(() => tidyAreaName(query.value));
const matches = computed(() => {
    const q = fold(typed.value);
    return q ? sorted.value.filter((a) => fold(a.name).includes(q)) : sorted.value;
});
const exact = computed(() => sorted.value.find((a) => areaKey(a.name) === areaKey(typed.value)) ?? null);
// Spelled a little differently from one already in the list: "Adentan", "Kasao".
const similar = computed(() => (typed.value && !exact.value ? closeAreas(typed.value, sorted.value).filter((a) => !matches.value.includes(a)) : []));

// On a computer the search box is ready to type in; on a phone the keyboard waits for a tap, so the list stays in view.
const startInSearch = typeof window !== 'undefined' && window.matchMedia?.('(pointer: fine)').matches;

function openPicker() {
    query.value = '';
    open.value = true;
}

function choose(id) {
    emit('update:modelValue', id);
    emit('update:newName', '');
    open.value = false;
}

// A place not in the list yet: kept with the person and added to the list when they're saved.
function addTyped() {
    if (exact.value) return choose(exact.value.id);
    if (!typed.value) return;
    emit('update:modelValue', null);
    emit('update:newName', typed.value.slice(0, 80));
    open.value = false;
}

function onEnter() {
    if (matches.value.length === 1) choose(matches.value[0].id);
    else addTyped();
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
        <span v-if="chosen" class="min-w-0 truncate">{{ chosen.name }}</span>
        <span v-else-if="newName" class="min-w-0 truncate">{{ newName }} <span class="text-meta font-medium text-brand">(new)</span></span>
        <span v-else class="min-w-0 truncate text-placeholder">Choose or type an area</span>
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
                @keydown.enter.prevent="onEnter"
            />
        </label>

        <div class="mt-3 grid gap-2" role="radiogroup" aria-label="Areas">
            <button v-if="!typed && newName" type="button" role="radio" class="option justify-between gap-3" aria-checked="true" @click="open = false">
                <span class="min-w-0 truncate">{{ newName }} <span class="text-meta font-medium text-brand">(new)</span></span>
                <Icon name="check" class="size-5 shrink-0 text-brand" />
            </button>
            <button v-if="!typed" type="button" role="radio" class="option justify-between gap-3" :aria-checked="modelValue === null && !newName" @click="choose(null)">
                <span class="text-ink-soft">No area</span>
                <Icon v-if="modelValue === null && !newName" name="check" class="size-5 shrink-0 text-brand" />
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

        <!-- Not in the list: add it here, without leaving the form. -->
        <template v-if="typed && !exact">
            <template v-if="similar.length">
                <p class="mt-4 text-meta font-semibold text-ink-soft">Did you mean</p>
                <div class="mt-2 grid gap-2">
                    <button v-for="a in similar" :key="a.id" type="button" class="option justify-between gap-3" @click="choose(a.id)">
                        <span class="min-w-0 truncate">{{ a.name }}</span>
                        <span class="shrink-0 text-meta font-medium text-ink-soft">{{ counts.get(a.id) ? people(counts.get(a.id)) : '' }}</span>
                    </button>
                </div>
            </template>
            <button type="button" class="btn mt-4 w-full" :class="matches.length || similar.length ? 'btn-outline' : 'btn-primary'" @click="addTyped">
                <Icon name="plus" class="size-5" />
                Add “{{ typed }}” as a new area
            </button>
            <p class="field-hint">It's added to the list when you save this person. It works without internet too.</p>
        </template>
        <p v-if="!typed && !sorted.length" class="mt-4 text-ink-soft">No areas yet. Type the first one above, like Adenta.</p>
    </Sheet>
</template>

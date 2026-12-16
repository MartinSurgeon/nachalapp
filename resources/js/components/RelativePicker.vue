<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import Icon from './Icon.vue';
import MemberPhoto from './MemberPhoto.vue';
import PersonName from './PersonName.vue';
import Sheet from './Sheet.vue';
import { relativeChoices } from '../relatives';
import { byName, fullName } from '../util';
import { placeOf } from '../area-store';

/*
  Adding a relative takes two taps: first the word (Husband, Mother, Brother...),
  then the person, from a list narrowed to the right gender. With a "person"
  given, only the first step is shown: changing how someone is related.
*/
const props = defineProps({
    open: { type: Boolean, default: false },
    members: { type: Array, default: () => [] },
    kinds: { type: Object, required: true },
    selfId: { type: String, default: null },
    selfName: { type: String, default: '' },
    exclude: { type: Array, default: () => [] },
    person: { type: Object, default: null },
});
const emit = defineEmits(['close', 'pick']);

const step = ref('kind');
const choice = ref(null);
const query = ref('');
const search = ref(null);

watch(
    () => props.open,
    (open) => {
        if (open) {
            step.value = 'kind';
            choice.value = null;
            query.value = '';
        }
    },
);

const who = computed(() => props.selfName || 'this person');
const possessive = computed(() => (props.selfName ? `${props.selfName}'s` : 'their'));

const choices = computed(() => {
    const all = relativeChoices(props.kinds);
    if (!props.person) return all;
    // Changing an existing link: only the words that fit that person's gender.
    const fits = (c) => !c.gender || c.gender === props.person.gender;
    return { close: all.close.filter(fits), more: all.more.filter(fits) };
});

const title = computed(() => {
    if (step.value === 'person') return `Choose ${possessive.value} ${choice.value.label.toLowerCase()}`;
    if (props.person) return `What is ${props.person.first_name} to ${who.value}?`;
    return `Who are they to ${who.value}?`;
});

async function chooseKind(c) {
    if (props.person) {
        emit('pick', { member_id: props.person.id, kind: c.kind });
        return;
    }
    choice.value = c;
    step.value = 'person';
    await nextTick();
    search.value?.focus({ preventScroll: true });
}

const candidates = computed(() => {
    if (step.value !== 'person') return [];
    const q = query.value.trim().toLowerCase();
    const excluded = new Set([props.selfId, ...props.exclude]);
    return props.members
        .filter((m) => !excluded.has(m.id))
        .filter((m) => !choice.value.gender || m.gender === choice.value.gender)
        .filter((m) => !q || fullName(m).toLowerCase().includes(q) || placeOf(m).toLowerCase().includes(q))
        .sort(byName);
});
</script>

<template>
    <Sheet :open="open" :title="title" @close="emit('close')">
        <div v-if="step === 'kind'" class="-mx-6 mt-4 max-h-[62dvh] overflow-y-auto px-6 pb-1">
            <div class="grid grid-cols-2 gap-2">
                <button v-for="c in choices.close" :key="c.label" type="button" class="option" @click="chooseKind(c)">
                    {{ c.label }}
                </button>
            </div>
            <template v-if="choices.more.length">
                <h3 class="mt-6 mb-2 text-meta font-semibold text-ink-soft">More family</h3>
                <div class="grid grid-cols-2 gap-2">
                    <button v-for="c in choices.more" :key="c.label" type="button" class="option option-small" @click="chooseKind(c)">
                        {{ c.label }}
                    </button>
                </div>
            </template>
        </div>

        <div v-else class="mt-3">
            <button type="button" class="btn btn-quiet -ml-3 min-h-10" @click="step = 'kind'">
                <Icon name="back" class="size-5" />
                Pick another word
            </button>
            <div class="relative mt-2">
                <label for="relative-search" class="sr-only">Search members</label>
                <Icon name="search" class="pointer-events-none absolute top-1/2 left-3.5 size-5 -translate-y-1/2 text-ink-soft" />
                <input
                    id="relative-search"
                    ref="search"
                    v-model="query"
                    type="search"
                    class="field-input pl-11"
                    placeholder="Search by name"
                    autocomplete="off"
                    enterkeyhint="search"
                />
            </div>
            <ul class="-mx-6 mt-2 max-h-[48dvh] divide-y divide-line overflow-y-auto px-6">
                <li v-for="m in candidates" :key="m.id">
                    <button
                        type="button"
                        class="flex w-full items-center gap-3 py-2.5 text-left active:bg-brand-soft/60"
                        @click="emit('pick', { member_id: m.id, kind: choice.kind })"
                    >
                        <MemberPhoto :member="m" :size="44" />
                        <span class="min-w-0 flex-1">
                            <span class="block truncate font-semibold"><PersonName :member="m" /></span>
                            <span v-if="placeOf(m)" class="block truncate text-meta text-ink-soft">{{ placeOf(m) }}</span>
                        </span>
                    </button>
                </li>
            </ul>
            <p v-if="!candidates.length" class="py-6 text-ink-soft">
                {{ query ? 'No one matches that name.' : `No ${choice.gender === 'male' ? 'men' : choice.gender === 'female' ? 'women' : 'members'} to choose from.` }}
                If they're not in the directory yet, add them as a member first, then link them here.
            </p>
        </div>
    </Sheet>
</template>

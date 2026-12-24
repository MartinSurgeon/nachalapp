<script setup>
import Icon from './Icon.vue';
import ScrollRow from './ScrollRow.vue';
import { noFilters, toggleFilter } from '../people-filter';

/*
  The row over a list of people: the Filter button, anything else the page puts beside it (slot),
  then what's chosen, each with a tap to take it off. It scrolls sideways, so it stays one line
  at any width, however much is chosen.
*/
defineProps({ chosen: { type: Array, required: true } });
const filters = defineModel({ type: Object, required: true });
const emit = defineEmits(['open']);
</script>

<template>
    <ScrollRow role="group" aria-label="Filter">
        <button
            type="button"
            class="chip gap-1.5 px-3.5"
            :class="chosen.length && 'bg-brand-soft text-brand shadow-[inset_0_0_0_1.5px_var(--color-brand)]'"
            aria-haspopup="dialog"
            @click="emit('open')"
        >
            <Icon name="filter" class="-ml-0.5 size-5" />
            Filter
            <span v-if="chosen.length" class="tabular-nums">
                {{ chosen.length }}<span class="sr-only"> chosen</span>
            </span>
        </button>
        <slot />
        <button
            v-for="c in chosen"
            :key="`${c.key}-${c.value}`"
            type="button"
            class="chip gap-1.5 bg-brand pr-3 pl-3.5 text-on-brand shadow-none"
            :aria-label="`Stop filtering by ${c.label}`"
            @click="filters = toggleFilter(filters, c.key, c.value)"
        >
            {{ c.label }}
            <Icon name="close" class="size-4" />
        </button>
        <button v-if="chosen.length > 1" type="button" class="chip px-3.5 text-brand" @click="filters = noFilters()">Clear all</button>
    </ScrollRow>
</template>

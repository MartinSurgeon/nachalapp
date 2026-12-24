<script setup>
import FilterFields from './FilterFields.vue';
import Sheet from './Sheet.vue';
import { countFilters, noFilters } from '../people-filter';

// The filter as a pop-up. Choices take effect as they're tapped; the button says how many people are left.
defineProps({
    open: { type: Boolean, default: false },
    sections: { type: Array, required: true },
    matches: { type: Number, required: true },
});
const filters = defineModel({ type: Object, required: true });
const emit = defineEmits(['close']);
</script>

<template>
    <Sheet :open="open" title="Filter" @close="emit('close')">
        <FilterFields v-model="filters" :sections="sections" class="mt-3" />
        <div class="sheet-foot mt-6 flex flex-wrap gap-2">
            <button type="button" class="btn btn-primary flex-1 basis-44" @click="emit('close')">
                {{ matches === 1 ? 'Show 1 person' : matches ? `Show ${matches} people` : 'No one fits these' }}
            </button>
            <button v-if="countFilters(filters)" type="button" class="btn btn-outline flex-1 basis-28" @click="filters = noFilters()">Clear all</button>
        </div>
    </Sheet>
</template>

<script setup>
import { computed } from 'vue';

/*
  Someone's last few visits as stepping stones, oldest first: filled when the visit was to this
  service, an outline when it was to another. It shows at a glance why they're on its list, and
  who is drifting to another service.
*/
const props = defineProps({
    visits: { type: Array, required: true }, // newest first, as lastVisits gives them
    serviceId: { type: Number, required: true },
});

const stones = computed(() => [...props.visits].reverse().map((v) => v.service_id === props.serviceId));
const here = computed(() => stones.value.filter(Boolean).length);
</script>

<template>
    <span
        class="inline-flex items-center gap-1"
        role="img"
        :aria-label="`Here on ${here} of their last ${stones.length} ${stones.length === 1 ? 'visit' : 'visits'}`"
    >
        <span v-for="(on, i) in stones" :key="i" class="stone" :class="[`pebble-${i % 4}`, on && 'stone-here']" />
    </span>
</template>

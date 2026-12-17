<script setup>
import { computed } from 'vue';
import Icon from './Icon.vue';
import { parseDate } from '../util';

const props = defineProps({
    gathering: { type: Object, required: true },
    // The line under the name: the church a part belongs to, or the ministry.
    subtitle: { type: String, default: '' },
});

const date = computed(() => {
    const p = parseDate(props.gathering.held_on);
    return {
        day: p.d,
        weekday: new Date(p.y, p.m - 1, p.d).toLocaleDateString('en-GB', { weekday: 'short' }),
    };
});
const present = computed(() => props.gathering.present_ids?.length ?? 0);
</script>

<template>
    <RouterLink :to="`/attendance/${gathering.id}`" class="flex items-center gap-4 py-3 active:bg-brand-soft/60">
        <span class="grid w-11 shrink-0 justify-items-center rounded-xl bg-paper py-1.5 shadow-[inset_0_0_0_1.5px_var(--color-line)]" aria-hidden="true">
            <span class="text-[0.6875rem] font-semibold text-ink-soft">{{ date.weekday }}</span>
            <span class="text-name leading-tight font-bold">{{ date.day }}</span>
        </span>
        <span class="min-w-0 flex-1">
            <span class="block truncate font-semibold">{{ gathering.title }}</span>
            <span v-if="subtitle" class="block truncate text-meta text-brand">{{ subtitle }}</span>
            <span v-if="gathering._pending" class="mt-0.5 flex items-center gap-1 text-meta text-umber">
                <Icon name="clock" class="size-3.5" />
                Waiting to upload
            </span>
        </span>
        <span class="shrink-0 text-right">
            <span class="block text-name font-bold tabular-nums">{{ present }}</span>
            <span class="block text-meta text-ink-soft">
                {{ gathering.visitor_count ? `+${gathering.visitor_count} visitor${gathering.visitor_count === 1 ? '' : 's'}` : 'present' }}
            </span>
        </span>
    </RouterLink>
</template>

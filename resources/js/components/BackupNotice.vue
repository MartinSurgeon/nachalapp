<script setup>
import { computed } from 'vue';
import Icon from './Icon.vue';
import { can } from '../auth';
import { backupReport } from '../backup';
import { getMeta } from '../db';
import { useLiveQuery } from '../live';

/*
  On Home, for administrators, only when the nightly backup needs attention.
  It opens the details and what to do, which are in Settings, under Backups.
*/
const status = useLiveQuery(() => getMeta('backup'));
const report = computed(() => (can('manage') ? backupReport(status.value) : null));
</script>

<template>
    <RouterLink
        v-if="report && !report.ok"
        :to="{ path: '/settings', query: { go: 'backup' } }"
        class="flex items-center gap-3 rounded-2xl border border-marigold/35 bg-marigold-soft px-4 py-4 text-umber active:brightness-95"
    >
        <Icon name="alert" class="size-6 shrink-0" />
        <span class="min-w-0 flex-1">
            <span class="block font-bold">{{ report.title }}</span>
            <span class="block text-meta">Tap to see what to do.</span>
        </span>
        <Icon name="chevron" class="size-5 shrink-0" />
    </RouterLink>
</template>

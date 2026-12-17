<script setup>
import { computed } from 'vue';
import Icon from './Icon.vue';
import { syncState } from '../sync';

// Shown only when something needs attention: offline, or changes not uploaded yet.
const label = computed(() => {
    const n = syncState.pending;
    const changes = `${n} change${n === 1 ? '' : 's'}`;
    if (!syncState.online) return n ? `Offline, ${changes} waiting` : 'Offline';
    if (n) return syncState.syncing ? `Uploading ${changes}` : `${changes} waiting`;
    if (syncState.error) return 'Sync paused';
    return null;
});
</script>

<template>
    <RouterLink
        v-if="label"
        to="/settings/phone"
        class="inline-flex min-h-8 items-center gap-1.5 rounded-full bg-paper px-3 text-meta font-medium shadow-[inset_0_0_0_1.5px_var(--color-line)]"
    >
        <Icon
            :name="syncState.online ? 'refresh' : 'cloud-off'"
            class="size-4"
            :class="syncState.syncing && syncState.online && 'animate-spin'"
        />
        {{ label }}
    </RouterLink>
</template>

<script setup>
import SyncBadge from './SyncBadge.vue';

defineProps({
    title: { type: String, required: true },
    subtitle: { type: String, default: '' },
});
</script>

<template>
    <header class="pb-4">
        <div class="flex min-h-9 items-center justify-end">
            <SyncBadge />
        </div>
        <h1 class="text-title font-bold tracking-tight">{{ title }}</h1>
        <p v-if="subtitle" class="mt-1 text-ink-soft">{{ subtitle }}</p>
    </header>
</template>

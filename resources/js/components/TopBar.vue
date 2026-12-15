<script setup>
import { useRouter } from 'vue-router';
import Icon from './Icon.vue';
import SyncBadge from './SyncBadge.vue';
import { goBack } from '../util';

const props = defineProps({
    backLabel: { type: String, default: 'Back' },
    fallback: { type: String, default: '/' },
});

const router = useRouter();
</script>

<template>
    <div class="-ml-3 flex min-h-12 items-center justify-between gap-2">
        <button type="button" class="btn-icon pr-3 font-medium" @click="goBack(router, props.fallback)">
            <Icon name="back" class="size-6" />
            {{ backLabel }}
        </button>
        <div class="flex items-center gap-1">
            <SyncBadge />
            <slot />
        </div>
    </div>
</template>

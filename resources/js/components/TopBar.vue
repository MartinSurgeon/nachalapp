<script setup>
import { useRouter } from 'vue-router';
import Icon from './Icon.vue';
import SyncBadge from './SyncBadge.vue';
import { goBack } from '../util';

/*
  The bar at the top of every page you open from a tab: Back (or Cancel), the sync badge, and
  the page's own buttons (like Edit). It stays pinned while the page scrolls under it, so
  they're always one tap away. It reaches up over the page's top padding, so nothing shows
  above it; anything else pinned on the page sits below it (top: var(--top-bar)).
*/
const props = defineProps({
    backLabel: { type: String, default: 'Back' },
    fallback: { type: String, default: '/' },
});

const router = useRouter();
</script>

<template>
    <div class="top-bar sticky-bar sticky top-0 z-20 -mx-5 px-5">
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
    </div>
</template>

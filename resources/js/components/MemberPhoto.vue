<script setup>
import { computed, ref, watch } from 'vue';
import { pendingPhotoUrl, useSteadySrc } from '../photos';
import { hash, initials } from '../util';

const props = defineProps({
    member: { type: Object, required: true },
    size: { type: Number, default: 48 },
    celebrate: { type: Boolean, default: false },
});

// Each person keeps the same pebble outline and colour everywhere in the app.
const TINTS = [
    'bg-brand-soft text-brand',
    'bg-marigold-soft text-umber',
    'bg-slate-soft text-slate',
    'bg-rose-soft text-rose',
];
const seed = computed(() => hash(props.member.id));
const shape = computed(() => `pebble-${seed.value % 4}`);
const tint = computed(() => TINTS[(seed.value >> 2) % TINTS.length]);

const failed = ref(false);
watch(
    () => props.member.photo_url,
    () => (failed.value = false),
);

const src = useSteadySrc(
    () => pendingPhotoUrl(props.member.id) ?? (failed.value ? null : props.member.photo_url) ?? null,
);
</script>

<template>
    <div
        class="relative grid shrink-0 place-items-center overflow-hidden"
        :class="[shape, tint, celebrate && 'ring-[3px] ring-marigold ring-offset-2 ring-offset-canvas']"
        :style="{ width: `${size}px`, height: `${size}px` }"
    >
        <img
            v-if="src"
            :src="src"
            alt=""
            class="size-full object-cover"
            loading="lazy"
            decoding="async"
            @error="failed = true"
        />
        <span v-else class="font-bold select-none" :style="{ fontSize: `${Math.round(size * 0.36)}px` }">
            {{ initials(member) }}
        </span>
    </div>
</template>

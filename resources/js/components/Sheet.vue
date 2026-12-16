<script setup>
import { nextTick, ref, useId, watch } from 'vue';

const props = defineProps({
    open: { type: Boolean, default: false },
    title: { type: String, required: true },
});
const emit = defineEmits(['close']);

const id = useId();
const panel = ref(null);
let returnFocus = null;

watch(
    () => props.open,
    async (open) => {
        if (open) {
            returnFocus = document.activeElement;
            await nextTick();
            // A sheet can name the field to start in (data-autofocus); otherwise the sheet itself.
            const start = panel.value?.querySelector('[data-autofocus]');
            (start ?? panel.value)?.focus();
        } else {
            returnFocus?.focus?.();
        }
    },
);
</script>

<template>
    <Teleport to="body">
        <Transition name="sheet" :duration="260">
            <div v-if="open" class="fixed inset-0 z-50 flex items-end justify-center" @keydown.esc="emit('close')">
                <div class="absolute inset-0 bg-scrim" @click="emit('close')" />
                <div
                    ref="panel"
                    role="dialog"
                    aria-modal="true"
                    :aria-labelledby="id"
                    tabindex="-1"
                    class="sheet-panel relative max-h-[calc(100dvh-env(safe-area-inset-top)-1rem)] w-full max-w-lg overflow-y-auto overscroll-contain rounded-t-[1.75rem] bg-paper px-6 pb-[calc(1.5rem+env(safe-area-inset-bottom))] outline-none"
                >
                    <!-- A tall sheet scrolls inside itself; its title stays at the top so you know where you are. -->
                    <h2 :id="id" class="sticky top-0 z-10 -mx-6 bg-paper px-6 pt-6 pb-1 text-section font-bold">{{ title }}</h2>
                    <slot />
                </div>
            </div>
        </Transition>
    </Teleport>
</template>

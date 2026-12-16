<script setup>
import { dismissToast, toasts } from '../toast';

function act(t) {
    dismissToast(t.id);
    t.action.run();
}
</script>

<template>
    <div
        class="pointer-events-none fixed inset-x-0 z-40 flex flex-col items-center gap-2 px-5"
        style="bottom: calc(5.75rem + env(safe-area-inset-bottom))"
        role="status"
        aria-live="polite"
    >
        <TransitionGroup name="toast">
            <div
                v-for="t in toasts"
                :key="t.id"
                class="pointer-events-auto flex max-w-md items-center gap-2 rounded-2xl py-1.5 pl-4 shadow-[0_6px_24px_rgb(34_21_42/0.25)]"
                :class="[t.tone === 'error' ? 'bg-danger text-on-danger' : 'bg-ink text-canvas', t.action ? 'pr-1.5' : 'pr-4']"
            >
                <p class="py-1.5">{{ t.message }}</p>
                <button
                    v-if="t.action"
                    type="button"
                    class="min-h-11 shrink-0 rounded-xl px-3.5 font-bold underline-offset-4 hover:underline active:bg-canvas/15"
                    @click="act(t)"
                >
                    {{ t.action.label }}
                </button>
            </div>
        </TransitionGroup>
    </div>
</template>

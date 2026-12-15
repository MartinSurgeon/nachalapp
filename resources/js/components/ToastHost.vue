<script setup>
import { toasts } from '../toast';
</script>

<template>
    <div
        class="pointer-events-none fixed inset-x-0 z-40 flex flex-col items-center gap-2 px-5"
        style="bottom: calc(5.75rem + env(safe-area-inset-bottom))"
        role="status"
        aria-live="polite"
    >
        <TransitionGroup name="toast">
            <p
                v-for="t in toasts"
                :key="t.id"
                class="pointer-events-auto max-w-md rounded-2xl px-4 py-3 shadow-[0_6px_24px_rgb(34_21_42/0.25)]"
                :class="t.tone === 'error' ? 'bg-danger text-on-danger' : 'bg-ink text-canvas'"
            >
                {{ t.message }}
            </p>
        </TransitionGroup>
    </div>
</template>

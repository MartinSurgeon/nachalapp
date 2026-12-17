<script setup>
import Icon from './Icon.vue';

/*
  One row in Settings, the way phone apps lay them out: an icon, what it is, and a short line
  saying what's there or how it's set. With `to` it opens a page; without, it's a button.
  tone "warn" marks something that needs attention; "danger" is for Sign out.
*/
defineProps({
    to: { type: String, default: '' },
    icon: { type: String, required: true },
    label: { type: String, required: true },
    hint: { type: String, default: '' },
    tone: { type: String, default: '' },
    chevron: { type: Boolean, default: true },
});
defineEmits(['click']);
</script>

<template>
    <component
        :is="to ? 'RouterLink' : 'button'"
        :to="to || undefined"
        :type="to ? undefined : 'button'"
        class="-mx-3 flex min-h-[4.25rem] w-[calc(100%+1.5rem)] items-center gap-4 rounded-xl px-3 py-2.5 text-left active:bg-brand-soft/60"
        @click="$emit('click')"
    >
        <Icon
            :name="icon"
            class="size-6 shrink-0"
            :class="tone === 'danger' ? 'text-danger' : tone === 'warn' ? 'text-umber' : 'text-ink-soft'"
        />
        <span class="min-w-0 flex-1">
            <span class="block font-semibold" :class="tone === 'danger' && 'text-danger'">{{ label }}</span>
            <span v-if="hint" class="block text-meta" :class="tone === 'warn' ? 'font-medium text-umber' : 'text-ink-soft'">{{ hint }}</span>
        </span>
        <Icon v-if="chevron && to" name="chevron" class="size-5 shrink-0 text-ink-soft" />
    </component>
</template>

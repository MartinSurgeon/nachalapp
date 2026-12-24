<script setup>
import Icon from './Icon.vue';

// The search box over a list of people, with a button to clear it.
const query = defineModel({ type: String, default: '' });
defineProps({
    label: { type: String, default: 'Find a person' },
    placeholder: { type: String, default: 'Find a person' },
    autofocus: { type: Boolean, default: false },
});
</script>

<template>
    <div class="relative">
        <label class="block">
            <span class="sr-only">{{ label }}</span>
            <Icon name="search" class="pointer-events-none absolute top-1/2 left-3.5 size-5 -translate-y-1/2 text-ink-soft" />
            <input
                v-model="query"
                type="search"
                class="field-input pr-12 pl-11"
                :data-autofocus="autofocus || undefined"
                :placeholder="placeholder"
                autocomplete="off"
                enterkeyhint="search"
            />
        </label>
        <button v-if="query" type="button" class="btn-icon absolute top-0 right-0" aria-label="Clear search" @click="query = ''">
            <Icon name="close" class="size-5" />
        </button>
    </div>
</template>

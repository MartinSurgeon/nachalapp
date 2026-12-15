<script setup>
import { computed } from 'vue';
import { NAME } from '../sms';

// A message as written, with {name} shown as a "first name" token.
const props = defineProps({ text: { type: String, required: true } });
const pieces = computed(() => props.text.split(NAME));
</script>

<template>
    <p class="bubble">
        <template v-for="(piece, i) in pieces" :key="i">{{ piece }}<span v-if="i < pieces.length - 1" class="rounded-md bg-brand-soft px-0.5 font-semibold text-brand">first name</span></template>
    </p>
</template>

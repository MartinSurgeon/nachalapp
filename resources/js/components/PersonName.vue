<script setup>
import { computed } from 'vue';
import { prefixOf, titleColour, titleOf } from '../title-store';
import { plainName } from '../util';

// A member's name with the short form of their title in its own colour: "Rev. Kwame Mensah".
const props = defineProps({ member: { type: Object, required: true } });

const title = computed(() => titleOf(props.member));
</script>

<template>
    <span><template v-if="title"><span :class="titleColour(title).text">{{ prefixOf(title) }}</span>{{ ' ' }}</template>{{ plainName(member) }}</span>
</template>

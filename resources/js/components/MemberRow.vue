<script setup>
import { computed } from 'vue';
import Icon from './Icon.vue';
import MemberPhoto from './MemberPhoto.vue';
import PersonName from './PersonName.vue';
import { placeOf } from '../area-store';

const props = defineProps({
    member: { type: Object, required: true },
    ministryNames: { type: Map, default: () => new Map() },
});

const ministries = computed(() =>
    (props.member.ministry_ids ?? [])
        .map((id) => props.ministryNames.get(id))
        .filter(Boolean)
        .join(', '),
);
</script>

<template>
    <RouterLink :to="`/members/${member.id}`" class="flex items-center gap-4 py-3 active:bg-brand-soft/60">
        <MemberPhoto :member="member" :size="52" />
        <div class="min-w-0 flex-1">
            <p class="truncate text-name font-semibold"><PersonName :member="member" /></p>
            <p v-if="placeOf(member)" class="truncate text-meta text-ink-soft">{{ placeOf(member) }}</p>
            <p v-if="ministries" class="truncate text-meta text-brand">{{ ministries }}</p>
        </div>
        <span v-if="member._pending" class="shrink-0 text-umber" title="Waiting to upload">
            <Icon name="clock" class="size-5" />
            <span class="sr-only">Waiting to upload</span>
        </span>
    </RouterLink>
</template>

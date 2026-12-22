<script setup>
import { computed } from 'vue';
import Icon from './Icon.vue';
import MemberPhoto from './MemberPhoto.vue';

/*
  The reminder that some people have stopped coming. Shown on Home and on
  Attendance; it opens the list of who they are.
*/
const props = defineProps({
    list: { type: Array, required: true },
    weeks: { type: Number, required: true },
    followedUp: { type: Number, default: 0 },
});

const faces = computed(() => props.list.slice(0, 3));
const more = computed(() => props.list.length - faces.value.length);
const title = computed(() => (props.list.length === 1 ? '1 person has stopped coming' : `${props.list.length} people have stopped coming`));
const subtitle = computed(() => {
    const base = `Missed ${props.weeks} or more services in a row`;
    return props.followedUp > 0 ? `${base} · ${props.followedUp} followed up` : base;
});
</script>

<template>
    <RouterLink
        to="/attendance/not-seen"
        class="flex items-center gap-3 rounded-2xl border border-marigold/35 bg-marigold-soft px-4 py-4 text-umber active:brightness-95"
    >
        <span class="min-w-0 flex-1">
            <span class="flex items-center gap-1.5" aria-hidden="true">
                <MemberPhoto v-for="item in faces" :key="item.member.id" :member="item.member" :size="36" />
                <span v-if="more > 0" class="pebble-1 grid size-9 place-items-center bg-umber text-[0.8125rem] font-bold text-marigold-soft">
                    +{{ more }}
                </span>
            </span>
            <span class="mt-3 block font-bold">{{ title }}</span>
            <span class="block text-meta">{{ subtitle }}</span>
        </span>
        <Icon name="chevron" class="size-5 shrink-0" />
    </RouterLink>
</template>

<script setup>
import { computed } from 'vue';
import Icon from './Icon.vue';
import MemberPhoto from './MemberPhoto.vue';
import { missedDayLabel } from '../attendance-report';

/*
  Reminder for the most recent closed church service day (including the same Sunday
  once marking closes). On Home, only people still needing a follow-up are shown;
  on Attendance, it stays visible once everyone is followed up so notes can be read.
*/
const props = defineProps({
    pending: { type: Array, required: true },
    followedUp: { type: Array, default: () => [] },
    day: { type: String, required: true },
    today: { type: String, required: true },
});

const dayLabel = computed(() => missedDayLabel(props.day, props.today));
const allDone = computed(() => props.pending.length === 0 && props.followedUp.length > 0);
const source = computed(() => (props.pending.length ? props.pending : props.followedUp));
const faces = computed(() => source.value.slice(0, 3));
const more = computed(() => source.value.length - faces.value.length);

const title = computed(() => {
    if (allDone.value) return `Everyone from ${dayLabel.value} followed up`;
    const n = props.pending.length;
    return n === 1 ? `1 person missed ${dayLabel.value}` : `${n} people missed ${dayLabel.value}`;
});

const subtitle = computed(() => {
    if (allDone.value) {
        const n = props.followedUp.length;
        return `${n} ${n === 1 ? 'note' : 'notes'} — tap to read`;
    }
    if (props.followedUp.length > 0) {
        return `Tap to check on them · ${props.followedUp.length} followed up`;
    }
    return 'Tap to check on them or mark present';
});
</script>

<template>
    <RouterLink
        to="/attendance/missed"
        class="flex items-center gap-3 rounded-2xl border px-4 py-4 active:brightness-95"
        :class="allDone ? 'border-sage/35 bg-sage-soft text-sage' : 'border-marigold/50 bg-paper text-ink'"
    >
        <span class="min-w-0 flex-1">
            <span class="flex items-center gap-1.5" aria-hidden="true">
                <MemberPhoto v-for="item in faces" :key="item.member.id" :member="item.member" :size="36" />
                <span
                    v-if="more > 0"
                    class="pebble-1 grid size-9 place-items-center text-[0.8125rem] font-bold"
                    :class="allDone ? 'bg-sage text-sage-soft' : 'bg-marigold-soft text-umber'"
                >
                    +{{ more }}
                </span>
            </span>
            <span class="mt-3 block font-bold">{{ title }}</span>
            <span class="block text-meta" :class="allDone ? 'text-sage' : 'text-umber'">{{ subtitle }}</span>
        </span>
        <Icon name="chevron" class="size-5 shrink-0" :class="allDone ? 'text-sage' : 'text-ink-soft'" />
    </RouterLink>
</template>

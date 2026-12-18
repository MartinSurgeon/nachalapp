<script setup>
import { computed } from 'vue';
import Sheet from './Sheet.vue';
import { atWhen, keepOpenChoices, whenLabel } from '../service-times';

/*
  Keeping a service's list open for marking: when it runs late (before it closes), to fix a
  mistake (after it closed), or to start it early. Choices of 1, 2 or 3 more hours, or the rest
  of the day; it can be done again. For administrators and people allowed to.
*/
const props = defineProps({
    open: { type: Boolean, default: false },
    name: { type: String, default: '' },
    // From markingState(): whether it's open now, until when, or when it opens or closed.
    state: { type: Object, default: null },
    now: { type: Date, required: true },
});
const emit = defineEmits(['close', 'choose']);

const choices = computed(() => keepOpenChoices(props.state, props.now));

const title = computed(() => {
    if (props.state?.open) return `Keep ${props.name} open longer`;
    if (props.state?.opens) return `Open ${props.name} now`;
    return `Open ${props.name} again`;
});

const intro = computed(() => {
    const s = props.state;
    if (s?.open) return `It closes for marking ${atWhen(s.until, props.now)}. Keep it open for:`;
    if (s?.opens) return `Marking opens ${atWhen(s.opens, props.now)}. Open it now for:`;
    if (s?.closed) return `It closed for marking ${atWhen(s.closed, props.now)}. Open it again for:`;
    return "It isn't held on this day. Open it for:";
});
</script>

<template>
    <Sheet :open="open" :title="title" @close="emit('close')">
        <p class="mt-2 text-ink-soft">{{ intro }}</p>
        <div class="mt-4 grid gap-2">
            <button
                v-for="choice in choices"
                :key="choice.label"
                type="button"
                class="option justify-between gap-3 py-3"
                @click="emit('choose', choice.until)"
            >
                <span class="font-semibold">{{ choice.label }}</span>
                <span class="text-meta text-ink-soft">until {{ whenLabel(choice.until, now) }}</span>
            </button>
        </div>
        <p class="field-hint">Everyone who marks it can mark until then. If it runs later still, you can do this again.</p>
        <button type="button" class="btn btn-outline mt-5 w-full" @click="emit('close')">Cancel</button>
    </Sheet>
</template>

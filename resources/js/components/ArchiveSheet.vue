<script setup>
import { computed, ref, useId, watch } from 'vue';
import Sheet from './Sheet.vue';
import { auth } from '../auth';
import { archiveMember, restoreMember } from '../members';
import { useOptions } from '../options';
import { toast } from '../toast';
import { fullName } from '../util';

/*
  Asks why someone is being archived, then takes them off the lists. Nothing is deleted:
  the toast offers Undo, and they can be brought back from Archived at any time.
*/
const props = defineProps({
    member: { type: Object, default: null },
    open: { type: Boolean, default: false },
});
const emit = defineEmits(['close', 'archived']);

const DEFAULT_REASONS = {
    stopped: 'Stopped coming',
    moved: 'Moved away',
    other_church: 'Joined another church',
    died: 'Passed away',
    other: 'Another reason',
};

const options = useOptions();
const reasons = computed(() => options.value.archive_reasons ?? DEFAULT_REASONS);
const reason = ref(null);
const note = ref('');
const error = ref('');
const saving = ref(false);
const noteId = useId();

watch(
    () => props.open,
    (open) => {
        if (open) {
            reason.value = null;
            note.value = '';
            error.value = '';
        }
    },
);

const name = computed(() => (props.member ? fullName(props.member) : ''));

async function confirm() {
    if (!reason.value) {
        error.value = 'Choose why, so others know.';
        return;
    }
    const member = props.member;
    saving.value = true;
    try {
        await archiveMember(member, { reason: reason.value, note: note.value, byName: auth.user?.name ?? null });
        emit('archived', member);
        emit('close');
        toast(`${fullName(member)} archived`, {
            action: { label: 'Undo', run: () => restoreMember(member).then(() => toast(`${member.first_name} is back on the lists`)) },
        });
    } catch {
        toast("Couldn't save on this phone. Free up some storage space, then try again.", { tone: 'error', timeout: 6000 });
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <Sheet :open="open && Boolean(member)" :title="`Archive ${name}?`" @close="emit('close')">
        <p class="mt-2 text-ink-soft">
            They come off the members list, attendance and texts. Nothing is deleted, and you can bring them back at any time from Archived.
        </p>

        <fieldset class="mt-5">
            <legend class="field-label">Why?</legend>
            <div class="mt-2 grid gap-2">
                <label
                    v-for="(label, key) in reasons"
                    :key="key"
                    class="option cursor-pointer justify-between gap-3 py-2.5 has-checked:bg-brand has-checked:text-on-brand has-checked:shadow-none has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-brand"
                >
                    <span>{{ label }}</span>
                    <input v-model="reason" type="radio" name="archive-reason" :value="key" class="sr-only" @change="error = ''" />
                </label>
            </div>
            <p v-if="error" class="field-error mt-2" role="alert">{{ error }}</p>
        </fieldset>

        <label :for="noteId" class="field-label mt-5 block">Anything others should know? <span class="font-normal text-ink-soft">(optional)</span></label>
        <textarea
            :id="noteId"
            v-model="note"
            rows="2"
            maxlength="500"
            class="field-input mt-2 min-h-20 py-3"
            :placeholder="reason === 'died' ? 'For example: funeral on Saturday at the cathedral' : 'For example: moved to Kumasi for work'"
        />

        <div class="mt-6 grid gap-3">
            <button type="button" class="btn btn-primary" :disabled="saving" @click="confirm">Archive {{ member?.first_name }}</button>
            <button type="button" class="btn btn-outline" @click="emit('close')">Cancel</button>
        </div>
    </Sheet>
</template>

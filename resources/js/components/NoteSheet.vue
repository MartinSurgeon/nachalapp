<script setup>
import { computed, nextTick, ref, useId, watch } from 'vue';
import Sheet from './Sheet.vue';
import { can } from '../auth';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { DEFAULT_NOTE_REASONS, deleteNote, saveNote } from '../notes';
import { useOptions } from '../options';
import { toast } from '../toast';
import { todayYmd } from '../util';

/*
  Writing down a follow-up: who you reached, when, and what you learned.
  One tap for a common reason ("Sick", "Travelled"), or type your own; reasons typed
  before are offered again. A confidential note is for administrators and the writer only.
*/
const props = defineProps({
    member: { type: Object, default: null },
    // The note to change; null to write a new one.
    note: { type: Object, default: null },
    open: { type: Boolean, default: false },
});
const emit = defineEmits(['close']);

const options = useOptions();
const ids = { reason: useId(), body: useId(), date: useId(), own: useId() };

// Reasons people here have typed themselves, most used first.
const typedBefore = useLiveQuery(async () => {
    const counts = new Map();
    await db.notes.each((n) => {
        if (n.kind === 'note' && n.reason) counts.set(n.reason, (counts.get(n.reason) ?? 0) + 1);
    });
    return [...counts.entries()].sort((a, b) => b[1] - a[1]).map(([reason]) => reason);
});

const suggestions = computed(() => {
    const base = options.value.note_reasons ?? DEFAULT_NOTE_REASONS;
    const known = new Set(base.map((r) => r.toLowerCase()));
    const extra = (typedBefore.value ?? []).filter((r) => !known.has(r.toLowerCase())).slice(0, 6);
    return [...base, ...extra];
});

const reason = ref('');
const writingOwn = ref(false);
const ownReason = ref('');
const body = ref('');
const contactedOn = ref(todayYmd());
const confidential = ref(false);
const error = ref('');
const confirmingRemove = ref(false);
const ownInput = ref(null);

watch(
    () => props.open,
    (open) => {
        if (!open) return;
        const n = props.note;
        const isSuggested = n?.reason && suggestions.value.includes(n.reason);
        reason.value = isSuggested ? n.reason : '';
        writingOwn.value = Boolean(n?.reason && !isSuggested);
        ownReason.value = writingOwn.value ? n.reason : '';
        body.value = n?.body ?? '';
        contactedOn.value = n?.contacted_on ?? todayYmd();
        confidential.value = Boolean(n?.confidential);
        error.value = '';
        confirmingRemove.value = false;
    },
);

function pick(value) {
    writingOwn.value = false;
    reason.value = reason.value === value ? '' : value;
    error.value = '';
}

async function writeOwn() {
    writingOwn.value = true;
    reason.value = '';
    await nextTick();
    ownInput.value?.focus();
}

const finalReason = computed(() => (writingOwn.value ? ownReason.value.trim() : reason.value));

async function save() {
    if (!finalReason.value && !body.value.trim()) {
        error.value = 'Choose a reason or write what happened.';
        return;
    }
    if (contactedOn.value > todayYmd()) {
        error.value = "The date can't be in the future.";
        return;
    }
    try {
        await saveNote({
            id: props.note?.id,
            member_id: props.member.id,
            reason: finalReason.value,
            body: body.value,
            confidential: confidential.value,
            contacted_on: contactedOn.value,
        });
        emit('close');
        toast(props.note ? 'Note saved' : 'Note added');
    } catch {
        toast("Couldn't save on this phone. Free up some storage space, then try again.", { tone: 'error', timeout: 6000 });
    }
}

async function remove() {
    await deleteNote(props.note);
    emit('close');
    toast('Note removed');
}

const isAdmin = computed(() => can('manage'));
</script>

<template>
    <Sheet :open="open && Boolean(member)" :title="note ? 'Change your note' : `Follow-up for ${member?.first_name ?? ''}`" @close="emit('close')">
        <form class="mt-4 max-h-[70dvh] overflow-y-auto pb-1" novalidate @submit.prevent="save">
            <fieldset>
                <legend :id="ids.reason" class="field-label">What did you find out?</legend>
                <div class="flex flex-wrap gap-2" role="group" :aria-labelledby="ids.reason">
                    <button
                        v-for="r in suggestions"
                        :key="r"
                        type="button"
                        class="chip"
                        :aria-pressed="!writingOwn && reason === r"
                        @click="pick(r)"
                    >
                        {{ r }}
                    </button>
                    <button type="button" class="chip" :aria-pressed="writingOwn" @click="writeOwn">Something else…</button>
                </div>
                <div v-if="writingOwn" class="mt-3">
                    <label :for="ids.own" class="sr-only">Your own reason</label>
                    <input
                        :id="ids.own"
                        ref="ownInput"
                        v-model="ownReason"
                        type="text"
                        maxlength="60"
                        class="field-input"
                        placeholder="In a few words, like: Lost her job"
                        @input="error = ''"
                    />
                </div>
            </fieldset>

            <label :for="ids.body" class="field-label mt-5">What happened? <span class="font-normal text-ink-soft">(optional)</span></label>
            <textarea
                :id="ids.body"
                v-model="body"
                rows="3"
                maxlength="2000"
                class="field-input min-h-24 py-3"
                placeholder="For example: Called her. She has malaria and will come when she's better."
                @input="error = ''"
            />

            <label :for="ids.date" class="field-label mt-5">When did you reach them?</label>
            <input :id="ids.date" v-model="contactedOn" type="date" class="field-input" :max="todayYmd()" />

            <button
                type="button"
                role="switch"
                :aria-checked="confidential"
                class="mt-5 flex w-full items-center gap-4 py-2 text-left"
                @click="confidential = !confidential"
            >
                <span class="min-w-0 flex-1">
                    <span class="block font-semibold">Only administrators can see this</span>
                    <span class="block text-meta text-ink-soft">
                        {{ isAdmin ? "Workers and leaders won't see it." : "You and the administrators will see it. Other workers and leaders won't." }}
                    </span>
                </span>
                <span class="switch" aria-hidden="true" />
            </button>

            <p v-if="error" class="field-error mt-4" role="alert">{{ error }}</p>

            <div class="mt-6 grid gap-3">
                <button type="submit" class="btn btn-primary">{{ note ? 'Save changes' : 'Add note' }}</button>
                <button type="button" class="btn btn-outline" @click="emit('close')">Cancel</button>
                <template v-if="note">
                    <button v-if="!confirmingRemove" type="button" class="btn btn-danger-quiet" @click="confirmingRemove = true">Remove note</button>
                    <div v-else class="rounded-2xl bg-danger-soft p-4">
                        <p class="font-medium">Remove this note for everyone?</p>
                        <div class="mt-3 grid grid-cols-2 gap-2">
                            <button type="button" class="btn btn-danger" @click="remove">Remove</button>
                            <button type="button" class="btn btn-outline" @click="confirmingRemove = false">Keep it</button>
                        </div>
                    </div>
                </template>
            </div>
        </form>
    </Sheet>
</template>

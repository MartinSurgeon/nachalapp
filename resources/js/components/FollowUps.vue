<script setup>
import { computed } from 'vue';
import Icon from './Icon.vue';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { noteRights } from '../notes';
import { dayAndDate } from '../util';

/*
  The follow-up notes about one person, newest first, with the app's own entries
  ("Archived: Moved away", "Brought back") in the same timeline.
*/
const props = defineProps({
    member: { type: Object, required: true },
});
const emit = defineEmits(['write', 'edit', 'remove']);

const notes = useLiveQuery(
    () => db.notes.where('member_id').equals(props.member.id).toArray(),
    () => props.member.id,
);

const sorted = computed(() =>
    [...(notes.value ?? [])].sort(
        (a, b) => (b.contacted_on ?? '').localeCompare(a.contacted_on ?? '') || (b.created_at ?? '').localeCompare(a.created_at ?? ''),
    ),
);

function heading(note) {
    if (note.kind === 'archived') return note.reason ? `Archived: ${note.reason}` : 'Archived';
    if (note.kind === 'restored') return 'Brought back to the lists';
    return note.reason;
}
</script>

<template>
    <section class="mt-10" aria-labelledby="followups-heading">
        <div class="flex items-center justify-between gap-3">
            <h2 id="followups-heading" class="text-section font-bold">Follow-ups</h2>
            <button v-if="!member.archived_at" type="button" class="btn btn-quiet -mr-3" @click="emit('write')">
                <Icon name="plus" class="size-5" />
                Write a note
            </button>
        </div>

        <p v-if="notes && !sorted.length" class="mt-2 text-ink-soft">
            After you call or visit {{ member.first_name }}, write down what you found out, so others don't call twice and can help.
        </p>

        <ol v-else class="mt-3 grid gap-3">
            <li
                v-for="note in sorted"
                :key="note.id"
                class="rounded-2xl px-4 py-3"
                :class="note.kind === 'note' ? 'bg-paper shadow-[inset_0_0_0_1.5px_var(--color-line)]' : 'bg-marigold-soft text-umber'"
            >
                <div class="flex items-start gap-3">
                    <div class="min-w-0 flex-1">
                        <p v-if="heading(note)" class="font-semibold">{{ heading(note) }}</p>
                        <p v-if="note.body" class="mt-0.5 break-words whitespace-pre-line">{{ note.body }}</p>
                        <p class="mt-1.5 text-meta" :class="note.kind === 'note' && 'text-ink-soft'">
                            {{ note.author_name || 'Someone' }}, {{ dayAndDate(note.contacted_on) }}
                            <span v-if="note._pending" class="text-umber">. Waiting to upload</span>
                        </p>
                        <p v-if="note.confidential" class="mt-1.5 inline-flex items-center gap-1.5 text-meta font-semibold text-rose">
                            <Icon name="lock" class="size-4" />
                            Only administrators can see this
                        </p>
                    </div>
                    <button
                        v-if="noteRights(note).edit || noteRights(note).remove"
                        type="button"
                        class="btn-icon -mt-1.5 -mr-2 shrink-0 text-ink-soft"
                        @click="noteRights(note).edit ? emit('edit', note) : emit('remove', note)"
                    >
                        <Icon :name="noteRights(note).edit ? 'edit' : 'trash'" class="size-5" />
                        <span class="sr-only">{{ noteRights(note).edit ? 'Change this note' : 'Remove this note' }}</span>
                    </button>
                </div>
            </li>
        </ol>
    </section>
</template>

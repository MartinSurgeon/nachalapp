<script setup>
import { computed, ref } from 'vue';
import Icon from './Icon.vue';
import { useReminders } from '../reminders';

// What this person still has to do, near the top of Home until it's done. Nothing to do: nothing shown.
// Each opens the very thing to do. One with nothing to do yet, like a service tomorrow, is only a note.
const { items, wasNotHeld } = useReminders();

// A long list starts with a few, so the rest of Home isn't pushed far down.
const FEW = 4;
const all = ref(false);
const shown = computed(() => (all.value || items.value.length <= FEW + 1 ? items.value : items.value.slice(0, FEW)));
</script>

<template>
    <section v-if="items.length" aria-labelledby="todo-heading">
        <h2 id="todo-heading" class="text-section font-bold">To do</h2>
        <ul class="mt-3 divide-y divide-line rounded-2xl bg-paper px-4 shadow-[inset_0_0_0_1.5px_var(--color-line)]">
            <li v-for="item in shown" :key="item.key">
                <component :is="item.to ? 'RouterLink' : 'div'" :to="item.to" class="flex items-center gap-3 py-3.5">
                    <Icon :name="item.icon" class="size-6 shrink-0 text-brand" />
                    <span class="min-w-0 flex-1">
                        <span class="block font-semibold break-words">{{ item.title }}</span>
                        <span class="block text-meta text-ink-soft">{{ item.hint }}</span>
                    </span>
                    <Icon v-if="item.to" name="chevron" class="size-5 shrink-0 text-ink-soft" />
                </component>
                <button v-if="item.notHeld" type="button" class="btn btn-outline mb-3.5 ml-9 min-h-11 px-4 text-meta" @click="wasNotHeld(item.key)">
                    We didn't meet that day
                </button>
            </li>
        </ul>
        <button v-if="shown.length < items.length" type="button" class="btn btn-outline mt-3" @click="all = true">
            Show {{ items.length - shown.length }} more
        </button>
    </section>
</template>

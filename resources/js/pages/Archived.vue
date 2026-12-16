<script setup>
import { computed, ref } from 'vue';
import Icon from '../components/Icon.vue';
import ScrollRow from '../components/ScrollRow.vue';
import MemberActions from '../components/MemberActions.vue';
import MemberPhoto from '../components/MemberPhoto.vue';
import PersonName from '../components/PersonName.vue';
import SwipeRow from '../components/SwipeRow.vue';
import TopBar from '../components/TopBar.vue';
import { can } from '../auth';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { restoreMember } from '../members';
import { useOptions } from '../options';
import { toast } from '../toast';
import { dayAndDate, fullName, people } from '../util';

/*
  People taken off the lists: stopped coming, moved away, joined another church or passed away.
  Everything about them is kept. Swipe left (or double-click) to bring someone back.
*/
const options = useOptions();
const archived = useLiveQuery(() => db.members.filter((m) => Boolean(m.archived_at)).toArray());
const reasons = computed(() => options.value.archive_reasons ?? {});
const canRestore = computed(() => can('archive_members'));

const reason = ref(null);
const query = ref('');

const normalize = (text) =>
    (text ?? '')
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase();

// Most recently archived first.
const list = computed(() => {
    const q = normalize(query.value.trim());
    return (archived.value ?? [])
        .filter((m) => !reason.value || m.archive_reason === reason.value)
        .filter((m) => !q || normalize(fullName(m)).includes(q))
        .sort((a, b) => (b.archived_at ?? '').localeCompare(a.archived_at ?? ''));
});

// Only the reasons someone is actually archived for, with how many.
const reasonCounts = computed(() => {
    const counts = new Map();
    for (const m of archived.value ?? []) counts.set(m.archive_reason, (counts.get(m.archive_reason) ?? 0) + 1);
    return Object.entries(reasons.value)
        .filter(([key]) => counts.has(key))
        .map(([key, label]) => ({ key, label, count: counts.get(key) }));
});

async function bringBack(member) {
    await restoreMember(member);
    toast(`${fullName(member)} is back on the lists`);
}

const menuTarget = ref(null);
</script>

<template>
    <main class="page">
        <TopBar fallback="/members" />
        <h1 class="mt-2 text-title font-bold tracking-tight">Archived</h1>
        <p class="mt-2 text-ink-soft">
            People taken off the lists. They don't appear in attendance or get texts, but nothing about them is lost.
            <template v-if="canRestore">Swipe someone left, or double-click them on a computer, to bring them back.</template>
        </p>

        <template v-if="archived !== undefined">
            <p v-if="!archived.length" class="mt-8 text-section">No one is archived.</p>

            <template v-else>
                <label class="relative mt-5 block">
                    <span class="sr-only">Search archived people</span>
                    <Icon name="search" class="pointer-events-none absolute top-1/2 left-3.5 size-5 -translate-y-1/2 text-ink-soft" />
                    <input v-model="query" type="search" class="field-input pl-11" placeholder="Name" autocomplete="off" />
                </label>
                <ScrollRow v-if="reasonCounts.length > 1" class="mt-3" role="group" aria-label="Show people archived for a reason">
                    <button type="button" class="chip" :aria-pressed="!reason" @click="reason = null">All {{ archived.length }}</button>
                    <button
                        v-for="r in reasonCounts"
                        :key="r.key"
                        type="button"
                        class="chip"
                        :aria-pressed="reason === r.key"
                        @click="reason = r.key"
                    >
                        {{ r.label }} ({{ r.count }})
                    </button>
                </ScrollRow>

                <p class="mt-4 text-meta text-ink-soft">{{ people(list.length) }}</p>
                <ul class="mt-1 divide-y divide-line">
                    <li v-for="m in list" :key="m.id">
                        <SwipeRow
                            :action-label="canRestore ? 'Bring back' : ''"
                            action-icon="restore"
                            :label="fullName(m)"
                            @action="bringBack(m)"
                            @menu="menuTarget = m"
                        >
                            <RouterLink :to="`/members/${m.id}`" class="flex items-center gap-4 py-3 active:bg-brand-soft/60">
                                <MemberPhoto :member="m" :size="48" class="opacity-80 grayscale-[35%]" />
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-name font-semibold"><PersonName :member="m" /></span>
                                    <span class="block text-meta font-semibold text-umber">{{ reasons[m.archive_reason] ?? 'Archived' }}</span>
                                    <span class="block truncate text-meta text-ink-soft">
                                        {{ dayAndDate(m.archived_at.slice(0, 10)) }}{{ m.archived_by_name ? `, by ${m.archived_by_name}` : '' }}
                                    </span>
                                </span>
                                <Icon v-if="m._pending" name="clock" class="size-5 shrink-0 text-umber" />
                            </RouterLink>
                        </SwipeRow>
                    </li>
                </ul>
            </template>
        </template>

        <MemberActions :open="Boolean(menuTarget)" :member="menuTarget" @close="menuTarget = null" />
    </main>
</template>

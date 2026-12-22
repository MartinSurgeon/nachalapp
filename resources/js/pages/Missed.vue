<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import Icon from '../components/Icon.vue';
import MemberPhoto from '../components/MemberPhoto.vue';
import NoteSheet from '../components/NoteSheet.vue';
import PersonName from '../components/PersonName.vue';
import Sheet from '../components/Sheet.vue';
import TopBar from '../components/TopBar.vue';
import { latestClosedMissed, missedDayLabel } from '../attendance-report';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { activeMembers } from '../members';
import { useNow } from '../now';
import { useOptions } from '../options';
import { contactLinks } from '../phone';
import { ymdOf } from '../service-times';
import { daysAgo, joinList } from '../util';

/*
  People who missed the latest closed church service day (including the same Sunday
  once marking closes). Writing a follow-up note clears them from Home right away,
  while keeping the note readable here and on their member page.
*/
const options = useOptions();
const now = useNow();
const today = computed(() => ymdOf(now.value));
const opensBefore = computed(() => options.value.marking_opens_before ?? 60);

const members = useLiveQuery(() => activeMembers());
const gatherings = useLiveQuery(() => db.gatherings.toArray());
const allServices = useLiveQuery(() => db.services.toArray());
const notes = useLiveQuery(() => db.notes.filter((n) => n.kind === 'note').toArray());

const report = computed(() =>
    latestClosedMissed(members.value ?? [], gatherings.value ?? [], allServices.value ?? [], now.value, opensBefore.value, notes.value ?? []),
);

const dayLabel = computed(() => missedDayLabel(report.value.day, today.value));
const heading = computed(() => (report.value.day ? `Missed ${dayLabel.value}` : 'Missed last service'));

function messageFor(row) {
    const first = row.member.first_name || 'friend';
    const serviceText = joinList(row.missedServices);
    return `Hello ${first}, we missed you at ${serviceText} ${dayLabel.value}. We hope you are doing well!`;
}

const pendingRows = computed(() =>
    report.value.pending.map((row) => ({
        ...row,
        serviceText: joinList(row.missedServices),
        links: contactLinks(row.member.phone, messageFor(row)),
    })),
);

const followedRows = computed(() =>
    report.value.followedUp.map((row) => ({
        ...row,
        serviceText: joinList(row.missedServices),
    })),
);

// After a call or WhatsApp, coming back to the app asks how it went, so the note gets written
// while it's fresh. Only once per call, and never straight away.
const reached = ref(null);
const asking = ref(null);
const writing = ref(null);
let leftAt = 0;

function contacted(member) {
    reached.value = member;
    leftAt = Date.now();
}

function onReturn() {
    if (document.visibilityState !== 'visible' || !reached.value) return;
    if (Date.now() - leftAt < 4000) return;
    asking.value = reached.value;
    reached.value = null;
}

function writeAboutIt() {
    writing.value = asking.value;
    asking.value = null;
}

onMounted(() => {
    document.addEventListener('visibilitychange', onReturn);
    window.addEventListener('focus', onReturn);
});
onBeforeUnmount(() => {
    document.removeEventListener('visibilitychange', onReturn);
    window.removeEventListener('focus', onReturn);
});
</script>

<template>
    <main class="page">
        <TopBar fallback="/attendance" />
        <h1 class="mt-2 text-title font-bold tracking-tight">{{ heading }}</h1>

        <template v-if="gatherings !== undefined && members !== undefined">
            <template v-if="!report.day">
                <p class="mt-6 text-section">No recently closed service yet.</p>
                <p class="mt-2 text-ink-soft">
                    As soon as a service finishes marking (including today), anyone who wasn't marked present shows up here.
                </p>
            </template>

            <template v-else>
                <p class="mt-2 text-ink-soft">
                    {{ joinList(report.serviceNames) }} · {{ dayLabel }}.
                    Saving a note clears them from Home, and the note stays here and on their page for everyone to read.
                </p>

                <div class="mt-4 rounded-2xl border border-line bg-paper px-4 py-3 text-meta text-ink-soft">
                    <p>If attendance was taken without internet, sync first. If someone actually came and was missed, open the list to mark them present.</p>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <RouterLink
                            v-for="g in report.gatheringIds"
                            :key="g.id"
                            :to="`/attendance/${g.id}`"
                            class="inline-flex min-h-11 max-w-full items-center gap-1.5 rounded-xl bg-brand-soft px-3.5 py-2 text-meta leading-snug font-semibold text-brand break-words active:brightness-95"
                        >
                            <Icon name="attendance" class="size-4 shrink-0" />
                            <span>Open {{ g.title }}</span>
                        </RouterLink>
                    </div>
                </div>

                <p v-if="!pendingRows.length && !followedRows.length" class="mt-6 text-section">
                    Everyone expected {{ dayLabel }} was marked present.
                </p>

                <section v-if="pendingRows.length" class="mt-6" aria-labelledby="needs-followup-heading">
                    <h2 id="needs-followup-heading" class="border-b border-line pb-1 text-name font-bold text-umber">
                        Needs follow-up ({{ pendingRows.length }})
                    </h2>
                    <ul class="divide-y divide-line">
                        <li v-for="row in pendingRows" :key="row.member.id" class="py-3.5">
                            <RouterLink :to="`/members/${row.member.id}`" class="flex min-w-0 items-center gap-4 active:opacity-70">
                                <MemberPhoto :member="row.member" :size="48" />
                                <span class="min-w-0 flex-1">
                                    <span class="block text-name font-semibold break-words"><PersonName :member="row.member" /></span>
                                    <span class="block text-meta text-umber break-words">Missed {{ row.serviceText }}</span>
                                </span>
                            </RouterLink>
                            <div class="mt-2.5 flex flex-wrap items-center gap-2 pl-16">
                                <button
                                    type="button"
                                    class="inline-flex min-h-11 items-center gap-1.5 rounded-xl bg-paper px-3.5 py-2 text-meta font-semibold text-brand shadow-[inset_0_0_0_1.5px_var(--color-line)] active:bg-brand-soft/60"
                                    @click="writing = row.member"
                                >
                                    <Icon name="note" class="size-4 shrink-0" />
                                    <span>Note</span>
                                </button>
                                <template v-if="row.links">
                                    <a
                                        :href="row.links.call"
                                        class="inline-flex min-h-11 items-center gap-1.5 rounded-xl bg-paper px-3.5 py-2 text-meta font-semibold text-brand shadow-[inset_0_0_0_1.5px_var(--color-line)] active:bg-brand-soft/60"
                                        @click="contacted(row.member)"
                                    >
                                        <Icon name="call" class="size-4 shrink-0" />
                                        <span>Call</span>
                                    </a>
                                    <a
                                        :href="row.links.whatsapp"
                                        target="_blank"
                                        rel="noopener"
                                        class="inline-flex min-h-11 items-center gap-1.5 rounded-xl bg-paper px-3.5 py-2 text-meta font-semibold text-brand shadow-[inset_0_0_0_1.5px_var(--color-line)] active:bg-brand-soft/60"
                                        @click="contacted(row.member)"
                                    >
                                        <Icon name="whatsapp" class="size-4 shrink-0" />
                                        <span>WhatsApp</span>
                                    </a>
                                </template>
                                <span v-else class="text-meta text-ink-soft">No phone number</span>
                            </div>
                        </li>
                    </ul>
                </section>

                <section v-if="followedRows.length" class="mt-8" aria-labelledby="followed-up-heading">
                    <h2 id="followed-up-heading" class="border-b border-line pb-1 text-name font-bold text-sage">
                        Followed up ({{ followedRows.length }})
                    </h2>
                    <ul class="divide-y divide-line">
                        <li v-for="row in followedRows" :key="row.member.id" class="py-3.5">
                            <RouterLink :to="`/members/${row.member.id}`" class="flex min-w-0 items-start gap-4 active:opacity-70">
                                <MemberPhoto :member="row.member" :size="48" />
                                <span class="min-w-0 flex-1">
                                    <span class="block text-name font-semibold break-words"><PersonName :member="row.member" /></span>
                                    <span class="block text-meta text-ink-soft break-words">{{ row.serviceText }}</span>
                                    <span class="mt-1.5 block rounded-xl bg-sage-soft/70 px-3 py-2 text-meta text-ink">
                                        <span class="flex items-center gap-1.5 font-semibold text-sage">
                                            <Icon v-if="row.note.confidential" name="lock" class="size-3.5 shrink-0" />
                                            <span>{{ row.note.reason || 'Follow-up note' }}</span>
                                        </span>
                                        <span v-if="row.note.body" class="mt-0.5 block whitespace-pre-line break-words">{{ row.note.body }}</span>
                                        <span class="mt-1 block text-[0.8125rem] text-ink-soft">
                                            {{ daysAgo(row.note.contacted_on, today) }} by {{ row.note.author_name || 'someone' }}
                                        </span>
                                    </span>
                                </span>
                            </RouterLink>
                            <div class="mt-2 flex flex-wrap items-center gap-3 pl-16">
                                <RouterLink
                                    :to="`/attendance/${row.gatheringId}`"
                                    class="inline-flex min-h-11 items-center gap-1.5 text-meta font-semibold text-brand active:opacity-70"
                                >
                                    <Icon name="check" class="size-4 shrink-0" />
                                    <span>Mark present instead</span>
                                </RouterLink>
                            </div>
                        </li>
                    </ul>
                </section>
            </template>
        </template>

        <Sheet :open="Boolean(asking)" :title="`How did it go with ${asking?.first_name ?? ''}?`" @close="asking = null">
            <p class="mt-2 text-ink-soft">A short note clears them from Home and lets everyone read what you found out.</p>
            <div class="mt-6 grid gap-3">
                <button type="button" class="btn btn-primary" @click="writeAboutIt">
                    <Icon name="note" class="size-5" />
                    Write a note
                </button>
                <button type="button" class="btn btn-outline" @click="asking = null">Not now</button>
            </div>
        </Sheet>
        <NoteSheet :open="Boolean(writing)" :member="writing" @close="writing = null" />
    </main>
</template>

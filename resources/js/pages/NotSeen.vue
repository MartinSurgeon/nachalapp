<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import Icon from '../components/Icon.vue';
import MemberPhoto from '../components/MemberPhoto.vue';
import NoteSheet from '../components/NoteSheet.vue';
import Sheet from '../components/Sheet.vue';
import PersonName from '../components/PersonName.vue';
import TopBar from '../components/TopBar.vue';
import { latestNoteSince, notSeenLately, serviceDays } from '../attendance-report';
import { can } from '../auth';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { activeMembers } from '../members';
import { useOptions } from '../options';
import { contactLinks } from '../phone';
import { textFor } from '../sms';
import { daysAgo, monthName, parseDate, todayYmd } from '../util';

/*
  People who have missed several services in a row, the ones seen most
  recently first (the easiest to welcome back), with a quick way to call them
  or send a "we've missed you" message.
*/
const options = useOptions();
const today = todayYmd();
const weeks = computed(() => options.value.missing_after_weeks ?? 3);

const members = useLiveQuery(() => activeMembers());
const gatherings = useLiveQuery(() => db.gatherings.toArray());
const allServices = useLiveQuery(() => db.services.toArray());

const recorded = computed(() => serviceDays(gatherings.value ?? [], today).length);
const list = computed(() => notSeenLately(members.value ?? [], gatherings.value ?? [], weeks.value, today, allServices.value ?? []));

// The latest follow-up for each person, so nobody calls someone who was called yesterday.
const notes = useLiveQuery(() => db.notes.filter((n) => n.kind === 'note').toArray());
const rows = computed(() =>
    list.value.map((item) => ({
        ...item,
        note: latestNoteSince(notes.value ?? [], item.member.id),
        links: contactLinks(item.member.phone, textFor(options.value.missed_text, item.member)),
    })),
);

function noteLine(note) {
    const what = [note.reason, note.body].filter(Boolean).join(' — ');
    return `${daysAgo(note.contacted_on)} by ${note.author_name || 'someone'}: ${what}`;
}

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

const services = (n) => (n === 1 ? '1 service' : `${n} services`);

// "15 November", with the year when it isn't this year.
function shortDate(ymd) {
    const p = parseDate(ymd);
    return `${p.d} ${monthName(p.m - 1)}${p.y === parseDate(today).y ? '' : ` ${p.y}`}`;
}
</script>

<template>
    <main class="page">
        <TopBar fallback="/attendance" />
        <h1 class="mt-2 text-title font-bold tracking-tight">Not seen lately</h1>

        <template v-if="gatherings !== undefined && members !== undefined">
            <template v-if="recorded < weeks">
                <p class="mt-6 text-section">Not enough services recorded yet.</p>
                <p class="mt-2 text-ink-soft">
                    Once attendance has been taken at {{ weeks }} services, anyone who misses {{ weeks }} in a row shows up here.
                    {{ recorded === 0 ? 'None has been taken yet.' : `So far: ${services(recorded)}.` }}
                </p>
            </template>

            <p v-else-if="!list.length" class="mt-6 text-section">Nobody has missed {{ weeks }} services in a row.</p>

            <template v-else>
                <p class="mt-2 text-ink-soft">
                    {{ list.length === 1 ? 'This person has' : `These ${list.length} people have` }} missed {{ weeks }} or more services in a row.
                    A call or a message lets them know they're missed. WhatsApp opens with a welcome-back message you can change before sending.
                </p>

                <RouterLink v-if="can('send_messages')" to="/messages/new?to=not-seen&template=missed" class="btn btn-outline mt-5 w-full">
                    <Icon name="message" class="size-5" />
                    {{ list.length === 1 ? 'Send them a text' : `Text all ${list.length}` }}
                </RouterLink>

                <ul class="mt-5 divide-y divide-line">
                    <li v-for="row in rows" :key="row.member.id" class="py-3.5">
                        <RouterLink :to="`/members/${row.member.id}`" class="flex min-w-0 items-center gap-4 active:opacity-70">
                            <MemberPhoto :member="row.member" :size="48" />
                            <span class="min-w-0 flex-1">
                                <span class="block text-name font-semibold break-words"><PersonName :member="row.member" /></span>
                                <span class="block text-meta font-semibold text-umber">Missed {{ services(row.missed) }}</span>
                                <span class="block text-meta text-ink-soft">{{ row.lastSeen ? `Last came ${shortDate(row.lastSeen)}` : 'Never marked present' }}</span>
                                <span v-if="row.note" class="mt-0.5 flex items-start gap-1 text-meta text-brand">
                                    <Icon name="note" class="mt-0.5 size-4 shrink-0" />
                                    <span class="break-words">Followed up {{ noteLine(row.note) }}</span>
                                </span>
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
            </template>
        </template>

        <Sheet :open="Boolean(asking)" :title="`How did it go with ${asking?.first_name ?? ''}?`" @close="asking = null">
            <p class="mt-2 text-ink-soft">A short note tells everyone what you found out, so they aren't called twice and others can help.</p>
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

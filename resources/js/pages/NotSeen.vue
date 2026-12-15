<script setup>
import { computed } from 'vue';
import Icon from '../components/Icon.vue';
import MemberPhoto from '../components/MemberPhoto.vue';
import PersonName from '../components/PersonName.vue';
import TopBar from '../components/TopBar.vue';
import { notSeenLately, serviceDays } from '../attendance-report';
import { can } from '../auth';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { useOptions } from '../options';
import { contactLinks } from '../phone';
import { textFor } from '../sms';
import { monthName, parseDate, todayYmd } from '../util';

/*
  People who have missed several services in a row, the ones seen most
  recently first (the easiest to welcome back), with a quick way to call them
  or send a "we've missed you" message.
*/
const options = useOptions();
const today = todayYmd();
const weeks = computed(() => options.value.missing_after_weeks ?? 3);

const members = useLiveQuery(() => db.members.toArray());
const gatherings = useLiveQuery(() => db.gatherings.toArray());

const recorded = computed(() => serviceDays(gatherings.value ?? [], today).length);
const list = computed(() => notSeenLately(members.value ?? [], gatherings.value ?? [], weeks.value, today));

const rows = computed(() =>
    list.value.map((item) => ({
        ...item,
        links: contactLinks(item.member.phone, textFor(options.value.missed_text, item.member)),
    })),
);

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
                    <li v-for="row in rows" :key="row.member.id" class="flex items-center gap-2 py-3">
                        <RouterLink :to="`/members/${row.member.id}`" class="flex min-w-0 flex-1 items-center gap-4 active:opacity-70">
                            <MemberPhoto :member="row.member" :size="48" />
                            <span class="min-w-0">
                                <span class="block truncate text-name font-semibold"><PersonName :member="row.member" /></span>
                                <span class="block text-meta font-semibold text-umber">Missed {{ services(row.missed) }}</span>
                                <span class="block text-meta text-ink-soft">{{ row.lastSeen ? `Last came ${shortDate(row.lastSeen)}` : 'Never marked present' }}</span>
                            </span>
                        </RouterLink>
                        <template v-if="row.links">
                            <a :href="row.links.call" class="btn-icon shrink-0 text-brand">
                                <Icon name="call" class="size-6" />
                                <span class="sr-only">Call {{ row.member.first_name }}</span>
                            </a>
                            <a :href="row.links.whatsapp" target="_blank" rel="noopener" class="btn-icon shrink-0 text-brand">
                                <Icon name="whatsapp" class="size-6" />
                                <span class="sr-only">WhatsApp {{ row.member.first_name }}</span>
                            </a>
                        </template>
                        <span v-else class="shrink-0 pr-1 text-meta text-ink-soft">No phone</span>
                    </li>
                </ul>
            </template>
        </template>
    </main>
</template>

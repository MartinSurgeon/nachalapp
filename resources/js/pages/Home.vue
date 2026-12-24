<script setup>
import { computed } from 'vue';
import BackupNotice from '../components/BackupNotice.vue';
import Icon from '../components/Icon.vue';
import Logo from '../components/Logo.vue';
import MemberPhoto from '../components/MemberPhoto.vue';
import PersonName from '../components/PersonName.vue';
import MissedCard from '../components/MissedCard.vue';
import NotSeenCard from '../components/NotSeenCard.vue';
import OnNowCard from '../components/OnNowCard.vue';
import SyncBadge from '../components/SyncBadge.vue';
import TodoList from '../components/TodoList.vue';
import { latestClosedMissed, latestNoteSince, notSeenLately } from '../attendance-report';
import { auth, can } from '../auth';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { activeMembers } from '../members';
import { useNow } from '../now';
import { useOptions } from '../options';
import { ymdOf } from '../service-times';
import { syncState } from '../sync';
import { byName, monthName, parseBirth, weekday } from '../util';
import { placeOf } from '../area-store';

const options = useOptions();
const now = useNow();
const todayStr = computed(() => ymdOf(now.value));
const opensBefore = computed(() => options.value.marking_opens_before ?? 60);

const members = useLiveQuery(() => activeMembers());
const ministries = useLiveQuery(() => db.ministries.toArray());
const gatherings = useLiveQuery(() => db.gatherings.toArray());
const services = useLiveQuery(() => db.services.toArray());
const notes = useLiveQuery(() => db.notes.filter((n) => n.kind === 'note').toArray());

// Home only shows people who haven't been followed up yet; notes stay readable inside Attendance.
const weeks = computed(() => options.value.missing_after_weeks ?? 3);
const notSeen = computed(() => notSeenLately(members.value ?? [], gatherings.value ?? [], weeks.value, todayStr.value, services.value ?? []));
const unfollowedNotSeen = computed(() => notSeen.value.filter((item) => !latestNoteSince(notes.value ?? [], item.member.id, item.lastMissed)));
const unfollowedNotSeenIds = computed(() => new Set(unfollowedNotSeen.value.map((item) => item.member.id)));

const missed = computed(() =>
    latestClosedMissed(members.value ?? [], gatherings.value ?? [], services.value ?? [], now.value, opensBefore.value, notes.value ?? []),
);
const homeMissedPending = computed(() => missed.value.pending.filter((row) => !unfollowedNotSeenIds.value.has(row.member.id)));

const year = computed(() => now.value.getFullYear());
const month = computed(() => now.value.getMonth() + 1);
const today = computed(() => now.value.getDate());
const thisMonth = computed(() => monthName(month.value - 1));

const downloading = computed(() => syncState.syncing && !syncState.lastSync);

const summary = computed(() => {
    const count = members.value?.length ?? 0;
    const groups = ministries.value?.length ?? 0;
    const has = `${count} ${count === 1 ? 'member' : 'members'}`;
    // A ministry leader sees only their own members and ministries.
    if (auth.user?.scoped) return `You lead ${has}${groups ? ` in your ${groups === 1 ? 'ministry' : `${groups} ministries`}` : ''}.`;
    return `We have ${has}${groups ? ` and ${groups} ${groups === 1 ? 'ministry' : 'ministries'}` : ''}.`;
});

const birthdays = computed(() =>
    (members.value ?? [])
        .map((member) => ({ member, date: parseBirth(member.date_of_birth) }))
        .filter(({ date }) => date && date.m === month.value)
        .map(({ member, date }) => ({
            member,
            day: date.d,
            // Null when only the day and month are known.
            turns: date.y ? year.value - date.y : null,
            isToday: date.d === today.value,
            past: date.d < today.value,
        }))
        .sort((a, b) => a.day - b.day || byName(a.member, b.member)),
);

// Today's and upcoming birthdays come first; ones already past this month follow.
const upcoming = computed(() => birthdays.value.filter((b) => !b.past));
const earlier = computed(() => birthdays.value.filter((b) => b.past));

function birthdayText(b) {
    const when = b.isToday ? 'today' : `on ${weekday(year.value, month.value, b.day)} ${b.day} ${thisMonth.value}`;
    return b.turns === null ? `Birthday ${when}` : `Turns ${b.turns} ${when}`;
}

function ordinal(day) {
    if (day % 100 >= 11 && day % 100 <= 13) return 'th';
    return { 1: 'st', 2: 'nd', 3: 'rd' }[day % 10] ?? 'th';
}

const recent = computed(() =>
    [...(members.value ?? [])].sort((a, b) => (b.created_at ?? '').localeCompare(a.created_at ?? '')).slice(0, 4),
);
</script>

<template>
    <main class="page">
        <header class="flex min-h-12 items-center justify-between pb-6">
            <div class="flex items-center gap-2.5">
                <Logo class="size-9" />
                <span class="text-section font-bold">Nachal</span>
            </div>
            <SyncBadge />
        </header>

        <!-- A service this person marks that's on now comes first: it's what they're here to do. -->
        <OnNowCard class="mb-8" />
        <TodoList class="mb-8" />

        <template v-if="members !== undefined">
            <p class="max-w-[22ch] text-[1.875rem] leading-[1.15] font-medium">
                <template v-if="members.length">{{ summary }}</template>
                <template v-else-if="downloading">Downloading the directory…</template>
                <template v-else>No one is in the directory yet.</template>
            </p>
            <RouterLink v-if="!members.length && !downloading && can('add_members')" to="/members/new" class="btn btn-primary mt-6">
                <Icon name="plus" class="size-5" />
                Add the first member
            </RouterLink>
            <RouterLink v-if="members.length && can('send_messages')" to="/messages/new" class="btn btn-outline mt-6">
                <Icon name="message" class="size-5" />
                Send a text message
            </RouterLink>

            <BackupNotice class="mt-8" />
            <NotSeenCard v-if="unfollowedNotSeen.length" :list="unfollowedNotSeen" :weeks="weeks" class="mt-8" />
            <MissedCard
                v-if="homeMissedPending.length"
                :pending="homeMissedPending"
                :day="missed.day"
                :today="todayStr"
                :class="unfollowedNotSeen.length ? 'mt-4' : 'mt-8'"
            />

            <section v-if="members.length" class="mt-10" aria-labelledby="birthdays-heading">
                <h2 id="birthdays-heading" class="flex items-center gap-2 text-section font-bold">
                    <Icon name="cake" class="size-6 text-umber" />
                    Birthdays in {{ thisMonth }}
                </h2>
                <p v-if="!birthdays.length" class="mt-2 text-ink-soft">No birthdays in {{ thisMonth }}.</p>
                <p v-else-if="!upcoming.length" class="mt-2 text-ink-soft">No more birthdays this month.</p>
                <ul v-if="upcoming.length" class="mt-2">
                    <li v-for="b in upcoming" :key="b.member.id">
                        <RouterLink :to="`/members/${b.member.id}`" class="flex items-center gap-4 py-2.5">
                            <MemberPhoto :member="b.member" :size="48" :celebrate="b.isToday" />
                            <div class="min-w-0">
                                <p class="truncate text-name font-semibold"><PersonName :member="b.member" /></p>
                                <p class="text-meta" :class="b.isToday ? 'font-bold text-umber' : 'text-ink-soft'">
                                    {{ birthdayText(b) }}
                                </p>
                            </div>
                        </RouterLink>
                    </li>
                </ul>
                <template v-if="earlier.length">
                    <h3 class="mt-5 border-b border-line pb-1 text-meta font-medium text-ink-soft">Earlier in {{ thisMonth }}</h3>
                    <ul class="mt-1">
                        <li v-for="b in earlier" :key="b.member.id">
                            <RouterLink :to="`/members/${b.member.id}`" class="flex items-center gap-3 py-2">
                                <MemberPhoto :member="b.member" :size="36" />
                                <p class="min-w-0 flex-1 truncate"><PersonName :member="b.member" /></p>
                                <p class="shrink-0 text-meta text-ink-soft">{{ b.turns === null ? 'Birthday was' : `Turned ${b.turns}` }} on the {{ b.day }}{{ ordinal(b.day) }}</p>
                            </RouterLink>
                        </li>
                    </ul>
                </template>
            </section>

            <section v-if="members.length" class="mt-10" aria-labelledby="recent-heading">
                <div class="flex items-center justify-between gap-3">
                    <h2 id="recent-heading" class="text-section font-bold">Recently added</h2>
                    <RouterLink to="/members" class="btn btn-outline min-h-11 shrink-0 px-4">See everyone</RouterLink>
                </div>
                <ul class="mt-2">
                    <li v-for="m in recent" :key="m.id">
                        <RouterLink :to="`/members/${m.id}`" class="flex items-center gap-4 py-2.5">
                            <MemberPhoto :member="m" :size="48" />
                            <div class="min-w-0">
                                <p class="truncate text-name font-semibold"><PersonName :member="m" /></p>
                                <p v-if="placeOf(m)" class="truncate text-meta text-ink-soft">{{ placeOf(m) }}</p>
                            </div>
                        </RouterLink>
                    </li>
                </ul>
            </section>
        </template>
    </main>
</template>

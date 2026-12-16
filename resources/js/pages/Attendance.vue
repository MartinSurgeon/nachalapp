<script setup>
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import GatheringRow from '../components/GatheringRow.vue';
import Icon from '../components/Icon.vue';
import NotSeenCard from '../components/NotSeenCard.vue';
import PageHeader from '../components/PageHeader.vue';
import Sheet from '../components/Sheet.vue';
import { gatheringId, startGathering } from '../attendance';
import { notSeenLately } from '../attendance-report';
import { can } from '../auth';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { activeMembers } from '../members';
import { useOptions } from '../options';
import { monthName, parseDate, todayYmd } from '../util';

/*
  Attendance: start or continue today's list, see past ones, and see who
  hasn't come for a while. Everything here works offline.
*/
const router = useRouter();
const options = useOptions();
const today = todayYmd();

const gatherings = useLiveQuery(() => db.gatherings.orderBy('held_on').reverse().toArray());
const ministries = useLiveQuery(() => db.ministries.orderBy('name').toArray());
const members = useLiveQuery(() => activeMembers());
const ministryNames = computed(() => new Map((ministries.value ?? []).map((m) => [m.id, m.name])));

const weeks = computed(() => options.value.missing_after_weeks ?? 3);

const todays = computed(() => (gatherings.value ?? []).filter((g) => g.held_on === today));

// Earlier lists, newest first, under month headings.
const months = computed(() => {
    const out = [];
    for (const g of gatherings.value ?? []) {
        if (g.held_on === today) continue;
        const p = parseDate(g.held_on);
        const key = `${p.y}-${p.m}`;
        if (out.at(-1)?.key !== key) out.push({ key, title: `${monthName(p.m - 1)} ${p.y}`, gatherings: [] });
        out.at(-1).gatherings.push(g);
    }
    return out;
});

const notSeen = computed(() => notSeenLately(members.value ?? [], gatherings.value ?? [], weeks.value, today));

// Starting a list

const starting = ref(false);
const date = ref(today);
const otherTitle = ref('');
const otherError = ref('');

function openStart() {
    date.value = today;
    otherTitle.value = '';
    otherError.value = '';
    starting.value = true;
}

const titles = computed(() => options.value.gathering_titles ?? ['Sunday service', 'Midweek service', 'Prayer meeting']);

/** The list already started for this title and date, on this phone. */
function existing(title) {
    const id = gatheringId(title, date.value);
    return (gatherings.value ?? []).find((g) => g.id === id) ?? null;
}

async function start(title, ministryId = null) {
    if (!date.value || date.value > today) return;
    const id = await startGathering({ title, held_on: date.value, ministry_id: ministryId });
    starting.value = false;
    router.push(`/attendance/${id}`);
}

function startOther() {
    otherError.value = '';
    const title = otherTitle.value.trim();
    if (!title) {
        otherError.value = 'Type the name of the meeting.';
        return;
    }
    start(title.slice(0, 80));
}
</script>

<template>
    <main class="page">
        <PageHeader title="Attendance" />

        <button v-if="can('take_attendance')" type="button" class="btn btn-primary w-full" @click="openStart">
            <Icon name="attendance" class="size-5" />
            Take attendance
        </button>

        <template v-if="gatherings !== undefined">
            <section v-if="todays.length" class="mt-8" aria-labelledby="today-heading">
                <h2 id="today-heading" class="border-b border-line pb-1 text-name font-bold text-brand">Today</h2>
                <ul class="divide-y divide-line">
                    <li v-for="g in todays" :key="g.id">
                        <GatheringRow :gathering="g" :ministry-name="ministryNames.get(g.ministry_id) ?? ''" />
                    </li>
                </ul>
            </section>

            <NotSeenCard v-if="notSeen.length" :list="notSeen" :weeks="weeks" class="mt-8" />

            <div v-if="!gatherings.length" class="mt-10">
                <p class="text-section">No attendance taken yet.</p>
                <p class="mt-2 text-ink-soft">
                    {{ can('take_attendance')
                        ? 'Tap Take attendance at the start of a service, then tick people as they arrive. It works without internet.'
                        : 'Attendance lists appear here once an usher or administrator takes them.' }}
                </p>
            </div>

            <section v-for="month in months" :key="month.key" class="mt-8" :aria-label="month.title">
                <h2 class="border-b border-line pb-1 text-name font-bold text-brand">{{ month.title }}</h2>
                <ul class="divide-y divide-line">
                    <li v-for="g in month.gatherings" :key="g.id">
                        <GatheringRow :gathering="g" :ministry-name="ministryNames.get(g.ministry_id) ?? ''" />
                    </li>
                </ul>
            </section>
        </template>

        <Sheet :open="starting" title="Take attendance for" @close="starting = false">
            <div class="-mx-6 mt-4 max-h-[68dvh] overflow-y-auto px-6 pb-1">
                <label for="gathering-date" class="field-label">Date</label>
                <input id="gathering-date" v-model="date" type="date" :max="today" class="field-input" />

                <div class="mt-5 grid gap-2">
                    <button v-for="title in titles" :key="title" type="button" class="option justify-between gap-3 py-2.5" @click="start(title)">
                        <span>{{ title }}</span>
                        <span v-if="existing(title)" class="text-meta font-medium text-brand">
                            Continue, {{ existing(title).present_ids.length }} present
                        </span>
                    </button>
                </div>

                <template v-if="ministries?.length">
                    <h3 class="mt-6 mb-2 text-meta font-semibold text-ink-soft">Ministry meetings</h3>
                    <div class="grid grid-cols-2 gap-2">
                        <button
                            v-for="m in ministries"
                            :key="m.id"
                            type="button"
                            class="option option-small"
                            @click="start(`${m.name} meeting`, m.id)"
                        >
                            {{ m.name }}
                        </button>
                    </div>
                </template>

                <h3 class="mt-6 mb-2 text-meta font-semibold text-ink-soft">Something else</h3>
                <form class="flex gap-2" novalidate @submit.prevent="startOther">
                    <label for="other-title" class="sr-only">Name of the meeting</label>
                    <input
                        id="other-title"
                        v-model="otherTitle"
                        class="field-input min-w-0 flex-1"
                        placeholder="Name of the meeting"
                        maxlength="80"
                        autocomplete="off"
                        :aria-invalid="Boolean(otherError)"
                    />
                    <button type="submit" class="btn btn-primary shrink-0 px-5">Start</button>
                </form>
                <p v-if="otherError" class="field-error">{{ otherError }}</p>
            </div>
        </Sheet>
    </main>
</template>

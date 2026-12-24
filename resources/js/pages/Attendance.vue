<script setup>
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import GatheringRow from '../components/GatheringRow.vue';
import Icon from '../components/Icon.vue';
import KeepOpenSheet from '../components/KeepOpenSheet.vue';
import MissedCard from '../components/MissedCard.vue';
import NotSeenCard from '../components/NotSeenCard.vue';
import OnNowCard from '../components/OnNowCard.vue';
import PageHeader from '../components/PageHeader.vue';
import Sheet from '../components/Sheet.vue';
import { listId, startGathering } from '../attendance';
import { latestClosedMissed, latestNoteSince, notSeenLately } from '../attendance-report';
import { can } from '../auth';
import { db } from '../db';
import { useLanding } from '../landing';
import { useLiveQuery } from '../live';
import { activeMembers } from '../members';
import { useNow } from '../now';
import { useOptions } from '../options';
import { canKeepOpen, markableMinistries, markableServices } from '../services';
import { atWhen, beforeWords, clockTime, dateOnNow, markingState, nextOpening, scheduleOf, whenLabel, ymdOf } from '../service-times';
import { toast } from '../toast';
import { monthName, parseDate, todayYmd } from '../util';

/*
  Attendance: start or continue a list, see past ones, and see who hasn't come for a while.
  Workers see only the services and churches an administrator assigned them to mark. A service
  with set times can be started from an hour before it starts until it ends; after that, people
  allowed to can open it again. Everything here works offline.
*/
const router = useRouter();
const options = useOptions();
const today = todayYmd();

const gatherings = useLiveQuery(() => db.gatherings.orderBy('held_on').reverse().toArray());
const ministries = useLiveQuery(() => db.ministries.orderBy('name').toArray());
const services = useLiveQuery(() => db.services.toArray());
const members = useLiveQuery(() => activeMembers());
const notes = useLiveQuery(() => db.notes.filter((n) => n.kind === 'note').toArray());
const ministryNames = computed(() => new Map((ministries.value ?? []).map((m) => [m.id, m.name])));
const servicesById = computed(() => new Map((services.value ?? []).map((s) => [s.id, s])));

const weeks = computed(() => options.value.missing_after_weeks ?? 3);
const isAdmin = computed(() => can('manage'));

// What this person may start lists for.
const myServices = computed(() => markableServices(services.value ?? []));
const myMinistries = computed(() => markableMinistries(ministries.value ?? []));
const canStart = computed(() => isAdmin.value || myServices.value.length > 0 || myMinistries.value.length > 0);
const noServicesYet = computed(() => services.value !== undefined && !services.value.length);

/** The line under a list's name: the church a part belongs to, or the ministry. */
function subtitleOf(g) {
    if (g.ministry_id) return ministryNames.value.get(g.ministry_id) ?? '';
    const service = servicesById.value.get(g.service_id);
    return service?.parent_id ? (servicesById.value.get(service.parent_id)?.name ?? '') : '';
}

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

const notSeen = computed(() => notSeenLately(members.value ?? [], gatherings.value ?? [], weeks.value, today, services.value ?? []));
const notSeenFollowedUp = computed(() =>
    notSeen.value.filter((item) => Boolean(latestNoteSince(notes.value ?? [], item.member.id, item.lastMissed))).length,
);

// When each service can be marked.
const now = useNow();
const opensBefore = computed(() => options.value.marking_opens_before ?? 60);
const missed = computed(() =>
    latestClosedMissed(members.value ?? [], gatherings.value ?? [], services.value ?? [], now.value, opensBefore.value, notes.value ?? []),
);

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

/** The list already started for this service (or title) and date, on this phone. */
function existing({ title = '', service_id = null }, heldOn = date.value) {
    const id = listId({ title, held_on: heldOn, service_id });
    return (gatherings.value ?? []).find((g) => g.id === id) ?? null;
}

async function start({ title, service_id = null, ministry_id = null, held_on = date.value, keepOpenUntil = null }) {
    if (!held_on || held_on > today) return;
    const id = await startGathering({ title, held_on, ministry_id, service_id, keepOpenUntil });
    starting.value = false;
    router.push(`/attendance/${id}`);
}

/**
 * A service on the chosen date: its list (if started), whether it can be marked now, and the line
 * that says so. Today means the one on now, so an all-night service is still Friday's on Saturday.
 */
function slotOf(service) {
    const all = services.value ?? [];
    const schedule = scheduleOf(service, all);
    const heldOn = schedule && date.value === today ? (dateOnNow(schedule, now.value, opensBefore.value) ?? date.value) : date.value;
    const list = existing({ service_id: service.id }, heldOn);
    const state = markingState(service, all, heldOn, now.value, list?.kept_open, opensBefore.value);
    const present = list ? `${list.present_ids.length} present` : '';
    let line = list ? `Continue, ${present}` : '';
    if (state.timed && state.open) {
        line = [state.kept ? `Kept open until ${clockTime(state.until)}` : `On now, until ${clockTime(state.until)}`, present].filter(Boolean).join(' · ');
    } else if (state.timed && state.opens) {
        line = `Opens ${atWhen(state.opens, now.value)}`;
    } else if (state.timed) {
        const next = heldOn === today ? nextOpening(schedule, now.value, opensBefore.value) : null;
        const closed = state.closed ? `Closed ${atWhen(state.closed, now.value)}` : next ? `Opens ${whenLabel(next, now.value)}` : 'Not held on this day';
        line = [closed, present].filter(Boolean).join(' · ');
    }
    // Closed to this person: they can't start it, but can open a list that exists to see who came.
    const locked = !state.open && !isAdmin.value;
    const keeper = locked && canKeepOpen(service, all);
    return { service, heldOn, list, state, line, locked, keeper, blocked: locked && !keeper && !list };
}

// The sheet's services, each with its slot (its part's slots, for a church with parts).
const serviceSlots = computed(() => myServices.value.map((g) => ({ ...g, slots: (g.parts.length ? g.parts : [g.service]).map(slotOf) })));
const anyTimed = computed(() => serviceSlots.value.some((g) => g.slots.some((s) => s.state.timed)));

const keeping = ref(null);
const onNowCount = ref(0);

/** A list already started opens (closed, it can still be read, and opened again there); otherwise start one. */
function choose(slot) {
    if (slot.blocked) return;
    if (slot.list) {
        starting.value = false;
        router.push(`/attendance/${slot.list.id}`);
    } else if (slot.locked) {
        starting.value = false;
        keeping.value = slot;
    } else {
        start({ title: slot.service.name, service_id: slot.service.id, held_on: slot.heldOn });
    }
}

async function keepOpenAndStart(until) {
    const slot = keeping.value;
    keeping.value = null;
    await start({ title: slot.service.name, service_id: slot.service.id, held_on: slot.heldOn, keepOpenUntil: until });
    toast(`${slot.service.name} is open until ${whenLabel(until, new Date())}`);
}

// A reminder that nobody was marked opens that service's list for that day, starting it if needed.
// Someone who has to open it again first is asked for how long. Back goes to where the reminder was.
useLanding({
    async mark({ service, day }) {
        const [all, id] = [await db.services.toArray(), Number(service)];
        const found = all.find((s) => s.id === id);
        if (!found || !/^\d{4}-\d{2}-\d{2}$/.test(day ?? '') || day > today) return;
        const list = await db.gatherings.get(listId({ title: found.name, held_on: day, service_id: id }));
        if (!list && !isAdmin.value) {
            if (canKeepOpen(found, all)) keeping.value = { service: found, heldOn: day, state: markingState(found, all, day, now.value, null, opensBefore.value) };
            return;
        }
        router.replace(`/attendance/${list?.id ?? (await startGathering({ title: found.name, held_on: day, service_id: id }))}`);
    },
});

function startOther() {
    otherError.value = '';
    const title = otherTitle.value.trim();
    if (!title) {
        otherError.value = 'Type the name of the event.';
        return;
    }
    start({ title: title.slice(0, 80) });
}
</script>

<template>
    <main class="page">
        <PageHeader title="Attendance" />

        <OnNowCard class="mb-4" @count="onNowCount = $event" />

        <!-- Second to the On now card when there is one, so there's one main thing to tap. -->
        <button v-if="canStart" type="button" class="btn w-full" :class="onNowCount ? 'btn-outline' : 'btn-primary'" @click="openStart">
            <Icon name="attendance" class="size-5" />
            Take attendance
        </button>
        <p v-else-if="services !== undefined" class="rounded-xl bg-marigold-soft px-4 py-3 text-umber">
            You haven't been given a service or church to mark yet. An administrator chooses who marks each one.
        </p>

        <RouterLink
            v-if="isAdmin"
            to="/services"
            class="mt-3 flex min-h-16 items-center gap-3 rounded-2xl bg-paper px-4 py-3 shadow-[inset_0_0_0_1.5px_var(--color-line)] active:bg-brand-soft/60"
        >
            <Icon name="group" class="size-6 shrink-0 text-brand" />
            <span class="min-w-0 flex-1">
                <span class="block font-semibold">Services and churches</span>
                <span class="block text-meta text-ink-soft">
                    {{ noServicesYet ? 'Set them up, then choose who is in each one and who marks it' : 'Who is in each one, and who marks it' }}
                </span>
            </span>
            <Icon name="chevron" class="size-5 shrink-0 text-ink-soft" />
        </RouterLink>

        <template v-if="gatherings !== undefined">
            <section v-if="todays.length" class="mt-8" aria-labelledby="today-heading">
                <h2 id="today-heading" class="border-b border-line pb-1 text-name font-bold text-brand">Today</h2>
                <ul class="divide-y divide-line">
                    <li v-for="g in todays" :key="g.id">
                        <GatheringRow :gathering="g" :subtitle="subtitleOf(g)" />
                    </li>
                </ul>
            </section>

            <MissedCard
                v-if="missed.pending.length || missed.followedUp.length"
                :pending="missed.pending"
                :followed-up="missed.followedUp"
                :day="missed.day"
                :today="ymdOf(now)"
                class="mt-8"
            />
            <NotSeenCard
                v-if="notSeen.length"
                :list="notSeen"
                :weeks="weeks"
                :followed-up="notSeenFollowedUp"
                :class="missed.pending.length || missed.followedUp.length ? 'mt-4' : 'mt-8'"
            />

            <div v-if="!gatherings.length" class="mt-10">
                <p class="text-section">No attendance taken yet.</p>
                <p class="mt-2 text-ink-soft">
                    {{ canStart
                        ? 'Tap Take attendance at the start of a service, then tick people as they arrive. It works without internet.'
                        : 'Attendance lists appear here once someone takes them.' }}
                </p>
            </div>

            <section v-for="month in months" :key="month.key" class="mt-8" :aria-label="month.title">
                <h2 class="border-b border-line pb-1 text-name font-bold text-brand">{{ month.title }}</h2>
                <ul class="divide-y divide-line">
                    <li v-for="g in month.gatherings" :key="g.id">
                        <GatheringRow :gathering="g" :subtitle="subtitleOf(g)" />
                    </li>
                </ul>
            </section>
        </template>

        <Sheet :open="starting" title="Take attendance for" @close="starting = false">
            <div class="-mx-6 mt-4 max-h-[68dvh] overflow-y-auto px-6 pb-1">
                <label for="gathering-date" class="field-label">Date</label>
                <input id="gathering-date" v-model="date" type="date" :max="today" class="field-input" />

                <template v-if="myServices.length">
                    <h3 class="mt-6 mb-2 text-meta font-semibold text-ink-soft">{{ isAdmin ? 'Services and churches' : 'Yours to mark' }}</h3>
                    <div class="grid gap-2">
                        <template v-for="group in serviceSlots" :key="group.service.id">
                            <div
                                v-if="group.parts.length"
                                class="rounded-2xl bg-paper p-3 shadow-[inset_0_0_0_1.5px_var(--color-line)]"
                                role="group"
                                :aria-label="group.service.name"
                            >
                                <p class="px-1 pb-2 font-semibold">{{ group.service.name }}</p>
                                <div class="grid gap-2">
                                    <button
                                        v-for="slot in group.slots"
                                        :key="slot.service.id"
                                        type="button"
                                        class="option flex-col items-start gap-0.5 py-2.5 text-left"
                                        :disabled="slot.blocked"
                                        @click="choose(slot)"
                                    >
                                        <span>{{ slot.service.name }}</span>
                                        <span v-if="slot.line" class="text-meta font-medium" :class="slot.state.open ? 'text-brand' : 'text-ink-soft'">{{ slot.line }}</span>
                                    </button>
                                </div>
                            </div>
                            <button
                                v-else
                                type="button"
                                class="option flex-col items-start gap-0.5 py-2.5 text-left"
                                :disabled="group.slots[0].blocked"
                                @click="choose(group.slots[0])"
                            >
                                <span>{{ group.service.name }}</span>
                                <span v-if="group.slots[0].line" class="text-meta font-medium" :class="group.slots[0].state.open ? 'text-brand' : 'text-ink-soft'">
                                    {{ group.slots[0].line }}
                                </span>
                            </button>
                        </template>
                    </div>
                    <p v-if="anyTimed" class="field-hint">
                        {{ isAdmin
                            ? `Each one with set times opens for marking ${beforeWords(opensBefore)} before it starts and closes when it ends. As an administrator, you can mark any of them at any time.`
                            : `Each one opens for marking ${beforeWords(opensBefore)} before it starts, and closes when it ends.` }}
                    </p>
                </template>
                <template v-else-if="isAdmin">
                    <p class="mt-6 text-ink-soft">No services or churches yet. Add them, and choose who marks each one.</p>
                    <RouterLink to="/services" class="btn btn-outline mt-3 w-full" @click="starting = false">
                        <Icon name="plus" class="size-5" />
                        Set up services and churches
                    </RouterLink>
                </template>

                <template v-if="myMinistries.length">
                    <h3 class="mt-6 mb-2 text-meta font-semibold text-ink-soft">Ministry meetings</h3>
                    <div class="grid grid-cols-2 gap-2">
                        <button
                            v-for="m in myMinistries"
                            :key="m.id"
                            type="button"
                            class="option option-small"
                            @click="start({ title: `${m.name} meeting`, ministry_id: m.id })"
                        >
                            {{ m.name }}
                        </button>
                    </div>
                </template>

                <template v-if="isAdmin">
                    <h3 class="mt-6 mb-2 text-meta font-semibold text-ink-soft">A one-off event</h3>
                    <form class="flex gap-2" novalidate @submit.prevent="startOther">
                        <label for="other-title" class="sr-only">Name of the event</label>
                        <input
                            id="other-title"
                            v-model="otherTitle"
                            class="field-input min-w-0 flex-1"
                            placeholder="Like Harvest or a funeral"
                            maxlength="80"
                            autocomplete="off"
                            :aria-invalid="Boolean(otherError)"
                        />
                        <button type="submit" class="btn btn-primary shrink-0 px-5">Start</button>
                    </form>
                    <p v-if="otherError" class="field-error">{{ otherError }}</p>
                    <p v-else class="field-hint">Everyone in the church is on its list. Only administrators mark it.</p>
                </template>
            </div>
        </Sheet>

        <KeepOpenSheet
            :open="Boolean(keeping)"
            :name="keeping?.service.name ?? ''"
            :state="keeping?.state ?? null"
            :now="now"
            @close="keeping = null"
            @choose="keepOpenAndStart"
        />
    </main>
</template>

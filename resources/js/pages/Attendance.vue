<script setup>
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import GatheringRow from '../components/GatheringRow.vue';
import Icon from '../components/Icon.vue';
import NotSeenCard from '../components/NotSeenCard.vue';
import PageHeader from '../components/PageHeader.vue';
import Sheet from '../components/Sheet.vue';
import { listId, startGathering } from '../attendance';
import { notSeenLately } from '../attendance-report';
import { can } from '../auth';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { activeMembers } from '../members';
import { useOptions } from '../options';
import { markableMinistries, markableServices } from '../services';
import { monthName, parseDate, todayYmd } from '../util';

/*
  Attendance: start or continue a list, see past ones, and see who hasn't come for a while.
  Workers see only the services and churches an administrator assigned them to mark. Everything here works
  offline.
*/
const router = useRouter();
const options = useOptions();
const today = todayYmd();

const gatherings = useLiveQuery(() => db.gatherings.orderBy('held_on').reverse().toArray());
const ministries = useLiveQuery(() => db.ministries.orderBy('name').toArray());
const services = useLiveQuery(() => db.services.toArray());
const members = useLiveQuery(() => activeMembers());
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
function existing({ title = '', service_id = null }) {
    const id = listId({ title, held_on: date.value, service_id });
    return (gatherings.value ?? []).find((g) => g.id === id) ?? null;
}

async function start({ title, service_id = null, ministry_id = null }) {
    if (!date.value || date.value > today) return;
    const id = await startGathering({ title, held_on: date.value, ministry_id, service_id });
    starting.value = false;
    router.push(`/attendance/${id}`);
}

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

        <button v-if="canStart" type="button" class="btn btn-primary w-full" @click="openStart">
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

            <NotSeenCard v-if="notSeen.length" :list="notSeen" :weeks="weeks" class="mt-8" />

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
                        <template v-for="group in myServices" :key="group.service.id">
                            <button
                                v-if="!group.parts.length"
                                type="button"
                                class="option justify-between gap-3 py-2.5"
                                @click="start({ title: group.service.name, service_id: group.service.id })"
                            >
                                <span>{{ group.service.name }}</span>
                                <span v-if="existing({ service_id: group.service.id })" class="text-meta font-medium text-brand">
                                    Continue, {{ existing({ service_id: group.service.id }).present_ids.length }} present
                                </span>
                            </button>
                            <div v-else class="rounded-2xl bg-paper p-3 shadow-[inset_0_0_0_1.5px_var(--color-line)]" role="group" :aria-label="group.service.name">
                                <p class="px-1 pb-2 font-semibold">{{ group.service.name }}</p>
                                <div class="grid gap-2">
                                    <button
                                        v-for="part in group.parts"
                                        :key="part.id"
                                        type="button"
                                        class="option justify-between gap-3 py-2.5"
                                        @click="start({ title: part.name, service_id: part.id })"
                                    >
                                        <span>{{ part.name }}</span>
                                        <span v-if="existing({ service_id: part.id })" class="text-meta font-medium text-brand">
                                            Continue, {{ existing({ service_id: part.id }).present_ids.length }} present
                                        </span>
                                    </button>
                                </div>
                            </div>
                        </template>
                    </div>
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
    </main>
</template>

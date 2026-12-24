<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import Icon from '../components/Icon.vue';
import ServicePeople from '../components/ServicePeople.vue';
import Sheet from '../components/Sheet.vue';
import TopBar from '../components/TopBar.vue';
import { errorMessage, isNetworkError } from '../api';
import { db } from '../db';
import { useLanding } from '../landing';
import { useLiveQuery } from '../live';
import { activeMembers } from '../members';
import { createService, deleteService, isIn, partsOf, updateService, usualServices } from '../services';
import { useServerAction } from '../server-action';
import { toast } from '../toast';
import { listWorkers } from '../workers';
import { people } from '../util';
import { useOptions } from '../options';
import { DAYS, beforeWords, clockTime, opensAt, scheduleLabel, scheduleOf } from '../service-times';

/*
  One service or church: when it is held, who is on its list and who marks it. Online only, like ministries.
  - When: its days and times. Marking opens an hour before it starts and closes when it ends; with
    no set time it can be marked at any time. A part without times of its own uses its church's.
  - Who is on its list: everyone, or the people who come to it. Those are learned from attendance
    (nobody has to be sorted first), plus anyone put in by hand (ServicePeople.vue).
  - A church with parts (Saved Church) has no list of its own: each part has one.
  - Who marks it: workers and ministry leaders assigned to mark it. Those assigned to a church mark all its parts.
*/
const props = defineProps({ id: { type: String, required: true } });
const router = useRouter();
const serviceId = computed(() => Number(props.id));

const services = useLiveQuery(() => db.services.toArray());
const service = computed(() => (services.value === undefined ? undefined : (services.value.find((s) => s.id === serviceId.value) ?? null)));
const parent = computed(() => (service.value?.parent_id ? (services.value ?? []).find((s) => s.id === service.value.parent_id) : null));
const parts = computed(() => (service.value ? partsOf(service.value, services.value ?? []) : []));
const members = useLiveQuery(() => activeMembers());
const ministries = useLiveQuery(() => db.ministries.orderBy('name').toArray());

// Who usually comes here, learned from the attendance lists on this phone.
const lists = useLiveQuery(() => db.gatherings.toArray());
const usual = computed(() => usualServices(lists.value ?? [], services.value ?? []));
const onList = computed(() => (members.value ?? []).filter((m) => isIn(m, service.value, usual.value)));
const hasOwnPeople = computed(
    () => (service.value?.ministry_ids ?? []).length > 0 || (members.value ?? []).some((m) => m.service_ids?.includes(serviceId.value)),
);
const canHaveParts = computed(() => service.value && !service.value.parent_id && !service.value.open && !hasOwnPeople.value);

const { busy, error, run } = useServerAction("You're offline. Connect to the internet to change services and churches.");

// When it is held

const options = useOptions();
const opensBefore = computed(() => options.value.marking_opens_before ?? 60);
const schedule = computed(() => (service.value ? scheduleOf(service.value, services.value ?? []) : null));
/** "9:30am", "5:00am the next morning", or "1:00pm the next day" when it ends after midnight. */
const closesAt = (s) => {
    if (s.ends > s.starts) return clockTime(s.ends);
    return `${clockTime(s.ends)} ${s.ends < '12:00' ? 'the next morning' : 'the next day'}`;
};

const timing = ref(false);
const times = ref({ days: [], starts: '', ends: '' });
const timesError = ref('');

function openTimes() {
    const s = schedule.value;
    // Most services are on Sundays, so a new one starts with Sunday ticked.
    times.value = s ? { days: [...s.days], starts: s.starts, ends: s.ends } : { days: [0], starts: '', ends: '' };
    timesError.value = '';
    error.value = '';
    timing.value = true;
}

function toggleDay(day) {
    const days = times.value.days;
    times.value.days = days.includes(day) ? days.filter((d) => d !== day) : [...days, day].sort((a, b) => a - b);
}

// What the chosen times mean, said back while choosing.
const timesHint = computed(() => {
    const { starts, ends } = times.value;
    if (!starts || !ends) return `Marking opens ${beforeWords(opensBefore.value)} before it starts and closes when it ends.`;
    if (starts === ends) return '';
    return `Marking opens at ${opensAt({ days: [], starts, ends }, opensBefore.value)} and closes at ${closesAt({ starts, ends })}.`;
});

// Stand out whenever Ends is earlier than Starts, to catch accidental PM-to-PM / AM-to-AM choices.
const overnightWarning = computed(() => {
    const { starts, ends } = times.value;
    if (!starts || !ends || ends >= starts) return '';
    const [sh, sm] = starts.split(':').map(Number);
    const [eh, em] = ends.split(':').map(Number);
    const mins = eh * 60 + em + 1440 - (sh * 60 + sm);
    const hrs = Math.floor(mins / 60);
    const rem = mins % 60;
    const span = rem ? `${hrs}h ${rem}m` : `${hrs} ${hrs === 1 ? 'hour' : 'hours'}`;
    const opens = opensAt({ days: [], starts, ends }, opensBefore.value);
    const day = ends < '12:00' ? 'the next morning' : 'the next day';
    return `That opens for marking at ${opens} and ends ${day} at ${clockTime(ends)} (${span} long). If it doesn't run overnight, check AM and PM.`;
});

async function saveTimes() {
    timesError.value = '';
    const { days, starts, ends } = times.value;
    if (!starts) timesError.value = 'Choose when it starts.';
    else if (!ends) timesError.value = 'Choose when it ends.';
    else if (starts === ends) timesError.value = 'It has to end at a different time from when it starts.';
    if (timesError.value) return;
    const done = await run(() => updateService(serviceId.value, { days, starts_at: starts, ends_at: ends }), "The times didn't save. Try again in a moment.");
    if (done) {
        timing.value = false;
        toast(`${service.value.name}: ${scheduleLabel({ days, starts, ends })}`);
    } else {
        timesError.value = error.value;
    }
}

async function clearTimes() {
    const done = await run(() => updateService(serviceId.value, { starts_at: null }), "That didn't save. Try again in a moment.");
    if (done) {
        timing.value = false;
        toast(parent.value?.starts_at ? `${service.value.name} uses ${parent.value.name}'s times again` : `${service.value.name} can be marked at any time`);
    } else {
        timesError.value = error.value;
    }
}

// Who is on its list

const setOpen = (open) => run(() => updateService(serviceId.value, { open }), "That didn't save. Try again in a moment.");

// Ushers: workers and ministry leaders, loaded from the server (online only).

const workers = ref(null);
const workersError = ref('');
onMounted(async () => {
    try {
        const data = await listWorkers();
        workers.value = data.workers.filter((w) => w.role !== 'admin');
    } catch (e) {
        workersError.value = isNetworkError(e) ? 'Connect to the internet to choose who marks it.' : errorMessage(e, "The workers didn't load. Try again in a moment.");
    }
});
const usherIds = computed(() => (service.value?.ushers ?? []).map((u) => u.id));
const parentUshers = computed(() => (parent.value?.ushers ?? []).map((u) => u.name));

async function toggleUsher(worker) {
    const now = usherIds.value;
    const usher_ids = now.includes(worker.id) ? now.filter((x) => x !== worker.id) : [...now, worker.id];
    const done = await run(() => updateService(serviceId.value, { usher_ids }), "That didn't save. Try again in a moment.");
    if (done) {
        const first = worker.name.split(' ')[0];
        toast(usher_ids.includes(worker.id) ? `${first} now marks ${service.value.name}` : `${first} no longer marks ${service.value.name}`);
    }
}

// From a reminder on Home: straight to the days and times, or down to the people to choose from,
// once everything above them (and the people themselves) has loaded.
const goToMarkers = ref(false);
const goToTimes = ref(false);
useLanding({ markers: () => (goToMarkers.value = true), times: () => (goToTimes.value = true) });
watch(
    () => goToTimes.value && Boolean(service.value),
    (ready) => {
        if (!ready) return;
        goToTimes.value = false;
        openTimes();
    },
);
watch(
    () => goToMarkers.value && Boolean(service.value && members.value && lists.value && ministries.value && (workers.value || workersError.value)),
    async (ready) => {
        if (!ready) return;
        goToMarkers.value = false;
        await nextTick();
        const heading = document.getElementById('ushers-heading');
        heading?.scrollIntoView({ block: 'start' });
        heading?.focus({ preventScroll: true });
    },
);

// Parts

const addingPart = ref(false);
const partName = ref('');
const partError = ref('');

async function addPart() {
    partError.value = '';
    const name = partName.value.trim();
    if (!name) {
        partError.value = 'Enter a name, like K church.';
        return;
    }
    const part = await run(() => createService({ name, parent_id: serviceId.value, open: false }), "It couldn't be added. Try again in a moment.");
    if (part) {
        addingPart.value = false;
        partName.value = '';
        toast(`${name} added to ${service.value.name}`);
    } else {
        partError.value = error.value;
    }
}

// Renaming and deleting

const editing = ref(false);
const editName = ref('');
const confirmingDelete = ref(false);
watch(editing, (open) => {
    if (open) {
        editName.value = service.value.name;
        confirmingDelete.value = false;
        error.value = '';
    }
});

async function saveName() {
    const name = editName.value.trim();
    if (!name) {
        error.value = 'Enter a name.';
        return;
    }
    const done = await run(() => updateService(serviceId.value, { name }), "The name didn't save. Try again in a moment.");
    if (done) {
        editing.value = false;
        toast('Name saved');
    }
}

async function remove() {
    const name = service.value.name;
    const done = await run(async () => {
        await deleteService(serviceId.value);
        return true;
    }, "It couldn't be deleted. Try again in a moment.");
    if (done) {
        editing.value = false;
        router.replace('/services');
        toast(`${name} deleted`);
    } else {
        confirmingDelete.value = false;
    }
}
</script>

<template>
    <main class="page">
        <TopBar fallback="/services" />

        <div v-if="service === null" class="mt-10">
            <p class="text-section">This service or church isn't on this phone.</p>
            <p class="mt-2 text-ink-soft">It may have been deleted.</p>
            <RouterLink to="/services" class="btn btn-outline mt-6">See all services and churches</RouterLink>
        </div>

        <template v-else-if="service">
            <RouterLink v-if="parent" :to="`/services/${parent.id}`" class="chip mt-2 gap-1 pr-3 text-meta font-semibold text-brand active:bg-brand-soft">
                Part of {{ parent.name }}
                <Icon name="chevron" class="size-4" />
            </RouterLink>
            <div class="mt-2 flex items-start gap-2">
                <h1 class="min-w-0 flex-1 text-title font-bold tracking-tight break-words">{{ service.name }}</h1>
                <button type="button" class="btn-icon -mr-3 shrink-0 text-ink-soft" :aria-label="`Rename or delete ${service.name}`" @click="editing = true">
                    <Icon name="edit" class="size-5" />
                </button>
            </div>
            <p class="mt-1 text-ink-soft">
                {{ parts.length
                    ? `${parts.length} ${parts.length === 1 ? 'part' : 'parts'}, each with its own list`
                    : service.open ? 'Everyone in the church is on its list' : `${people(onList.length)} on its list` }}
            </p>

            <p v-if="error && !editing && !addingPart && !timing" class="mt-4 rounded-xl bg-marigold-soft px-4 py-3 text-umber" role="alert">{{ error }}</p>

            <!-- When it's held -->
            <section class="mt-8" aria-labelledby="times-heading">
                <h2 id="times-heading" class="border-b border-line pb-1 text-name font-bold">When it's held</h2>
                <template v-if="schedule">
                    <p class="mt-3 font-semibold">{{ scheduleLabel(schedule) }}</p>
                    <p class="text-meta text-ink-soft">
                        <template v-if="schedule.from">Same as {{ schedule.from.name }}. </template>
                        Marking opens at {{ opensAt(schedule, opensBefore) }} and closes at {{ closesAt(schedule) }}. Administrators, and anyone
                        allowed to keep attendance open longer, can keep it open after that.
                    </p>
                    <p v-if="parts.length" class="mt-1 text-meta text-ink-soft">Its parts use these times, unless you give one its own.</p>
                </template>
                <p v-else class="mt-3 text-ink-soft">
                    No set time, so the people who mark it can mark it at any time. Give it days and times, and marking opens
                    {{ beforeWords(opensBefore) }} before it starts and closes when it ends.
                </p>
                <button type="button" class="btn btn-outline mt-3" :disabled="busy" @click="openTimes">
                    <Icon name="clock" class="size-5" />
                    {{ !schedule ? 'Set days and times' : schedule.from ? 'Give it its own times' : 'Change days and times' }}
                </button>
            </section>

            <!-- A church with parts -->
            <section v-if="parts.length || canHaveParts" class="mt-8" aria-labelledby="parts-heading">
                <h2 id="parts-heading" class="border-b border-line pb-1 text-name font-bold">Parts</h2>
                <ul v-if="parts.length" class="divide-y divide-line">
                    <li v-for="part in parts" :key="part.id">
                        <RouterLink :to="`/services/${part.id}`" class="flex items-center gap-3 py-3 active:bg-brand-soft/60">
                            <span class="min-w-0 flex-1">
                                <span class="block font-semibold">{{ part.name }}</span>
                                <span class="block text-meta text-ink-soft">
                                    {{ part.ushers?.length ? `Marked by ${part.ushers.map((u) => u.name.split(' ')[0]).join(', ')}` : 'Marked with the rest of the church' }}
                                </span>
                            </span>
                            <Icon name="chevron" class="size-5 shrink-0 text-ink-soft" />
                        </RouterLink>
                    </li>
                </ul>
                <p v-else class="mt-2 text-ink-soft">
                    Add parts if {{ service.name }} meets as smaller groups, like J, K and I church. Each part gets its own list.
                </p>
                <button type="button" class="btn btn-outline mt-3" :disabled="busy" @click="addingPart = true; partName = ''; partError = ''">
                    <Icon name="plus" class="size-5" />
                    Add a part
                </button>
            </section>

            <!-- Who is on its list -->
            <section v-if="!parts.length" class="mt-8" aria-labelledby="who-heading">
                <h2 id="who-heading" class="border-b border-line pb-1 text-name font-bold">Who is on its list</h2>
                <div class="mt-3 grid gap-2" role="radiogroup" aria-labelledby="who-heading">
                    <button type="button" role="radio" class="option flex-col items-start gap-0.5 py-3 text-left" :aria-checked="!service.open" :disabled="busy" @click="service.open && setOpen(false)">
                        <span class="font-semibold">The people who come to it</span>
                        <span class="text-meta font-normal text-ink-soft">Whoever is marked here, and anyone you put in it</span>
                    </button>
                    <button type="button" role="radio" class="option flex-col items-start gap-0.5 py-3 text-left" :aria-checked="service.open" :disabled="busy" @click="!service.open && setOpen(true)">
                        <span class="font-semibold">Everyone in the church</span>
                        <span class="text-meta font-normal text-ink-soft">For services anyone may come to, like a Midweek service</span>
                    </button>
                </div>

                <!-- Another service's page starts afresh, without this one's search. -->
                <ServicePeople
                    v-if="!service.open && members && lists && ministries"
                    :key="service.id"
                    :service="service"
                    :services="services"
                    :members="members"
                    :ministries="ministries"
                    :lists="lists"
                />
            </section>

            <!-- Who marks it -->
            <section class="mt-8" aria-labelledby="ushers-heading">
                <h2 id="ushers-heading" tabindex="-1" class="scroll-mt-24 outline-none border-b border-line pb-1 text-name font-bold">Who marks it</h2>
                <p class="mt-2 text-meta text-ink-soft">
                    {{ parts.length
                        ? `They mark every part of ${service.name}. Administrators mark every list already.`
                        : 'They see this list and mark it. Administrators mark every list already.' }}
                </p>
                <p v-if="parentUshers.length" class="mt-1 text-meta text-brand">Whoever marks {{ parent.name }} marks it too: {{ parentUshers.join(', ') }}.</p>
                <p v-if="workersError" class="mt-3 text-ink-soft">
                    {{ workersError }}
                    <template v-if="service.ushers?.length"> Marked now by: {{ service.ushers.map((u) => u.name).join(', ') }}.</template>
                </p>
                <div v-else-if="workers && !workers.length" class="mt-3">
                    <p class="text-ink-soft">No workers yet. Add them, then choose them here.</p>
                    <RouterLink to="/workers" class="btn btn-outline mt-3">
                        <Icon name="worker" class="size-5" />
                        Add workers
                    </RouterLink>
                </div>
                <div v-else-if="workers" class="mt-3 flex flex-wrap gap-2">
                    <button
                        v-for="w in workers"
                        :key="w.id"
                        type="button"
                        role="checkbox"
                        class="chip"
                        :aria-checked="usherIds.includes(w.id)"
                        :disabled="busy"
                        @click="toggleUsher(w)"
                    >
                        <Icon v-if="usherIds.includes(w.id)" name="check" class="-ml-1 mr-1 size-4" />
                        {{ w.name }}<span v-if="w.role === 'leader'" class="ml-1 opacity-75">(leader)</span>
                    </button>
                </div>
            </section>
        </template>

        <!-- Days and times -->
        <Sheet :open="timing" :title="`When ${service?.name ?? ''} is held`" @close="timing = false">
            <form class="-mx-6 mt-4 max-h-[68dvh] overflow-y-auto px-6 pb-1" novalidate @submit.prevent="saveTimes">
                <fieldset>
                    <legend class="field-label">Days</legend>
                    <div class="flex flex-wrap gap-2">
                        <button
                            v-for="(day, i) in DAYS"
                            :key="day"
                            type="button"
                            role="checkbox"
                            class="chip"
                            :aria-checked="times.days.includes(i)"
                            @click="toggleDay(i)"
                        >
                            <Icon v-if="times.days.includes(i)" name="check" class="-ml-1 mr-1 size-4" />
                            {{ day }}
                        </button>
                    </div>
                    <p class="field-hint">Leave them all off if it can be on any day.</p>
                </fieldset>
                <div class="mt-5 grid grid-cols-2 gap-3">
                    <div>
                        <label for="service-starts" class="field-label">Starts</label>
                        <input id="service-starts" v-model="times.starts" type="time" class="field-input" :aria-invalid="Boolean(timesError && !times.starts)" />
                    </div>
                    <div>
                        <label for="service-ends" class="field-label">Ends</label>
                        <input id="service-ends" v-model="times.ends" type="time" class="field-input" :aria-invalid="Boolean(timesError && times.starts && (!times.ends || times.ends === times.starts))" />
                    </div>
                </div>
                <p v-if="timesError" class="field-error" role="alert">{{ timesError }}</p>
                <div v-else-if="overnightWarning" class="mt-3 flex items-start gap-2 rounded-xl bg-marigold-soft px-3.5 py-2.5 text-meta font-medium text-umber" role="alert">
                    <Icon name="clock" class="mt-0.5 size-4 shrink-0" />
                    <span>{{ overnightWarning }}</span>
                </div>
                <p v-else-if="timesHint" class="field-hint">{{ timesHint }}</p>
                <div class="mt-6 grid gap-3">
                    <button type="submit" class="btn btn-primary" :disabled="busy">Save days and times</button>
                    <button v-if="service?.starts_at" type="button" class="btn btn-outline" :disabled="busy" @click="clearTimes">
                        {{ parent?.starts_at ? `Use ${parent.name}'s times` : 'Remove the times' }}
                    </button>
                    <button type="button" class="btn btn-quiet" @click="timing = false">Cancel</button>
                </div>
            </form>
        </Sheet>

        <!-- Adding a part -->
        <Sheet :open="addingPart" :title="`Add a part to ${service?.name ?? ''}`" @close="addingPart = false">
            <form class="mt-4" novalidate @submit.prevent="addPart">
                <label for="part-name" class="field-label">Name of the part</label>
                <input id="part-name" v-model="partName" data-autofocus class="field-input" maxlength="80" autocapitalize="words" autocomplete="off" placeholder="Like K church" />
                <p v-if="partError" class="field-error">{{ partError }}</p>
                <div class="mt-6 grid gap-3">
                    <button type="submit" class="btn btn-primary" :disabled="busy">Add part</button>
                    <button type="button" class="btn btn-outline" @click="addingPart = false">Cancel</button>
                </div>
            </form>
        </Sheet>

        <!-- Renaming and deleting -->
        <Sheet :open="editing" :title="confirmingDelete ? `Delete ${service?.name}?` : 'Edit'" @close="editing = false">
            <form v-if="!confirmingDelete" class="mt-4" novalidate @submit.prevent="saveName">
                <label for="service-rename" class="field-label">Name</label>
                <input id="service-rename" v-model="editName" class="field-input" maxlength="80" autocomplete="off" />
                <p v-if="error" class="field-error">{{ error }}</p>
                <div class="mt-6 grid gap-3">
                    <button type="submit" class="btn btn-primary" :disabled="busy">Save name</button>
                    <button type="button" class="btn btn-danger-quiet" @click="confirmingDelete = true">
                        <Icon name="trash" class="size-5" />
                        Delete {{ service?.name }}
                    </button>
                </div>
            </form>
            <template v-else>
                <p class="mt-2 text-ink-soft">
                    {{ parts.length
                        ? `Delete its ${parts.length} parts first, or rename it instead.`
                        : 'Its people stay in the directory, and its attendance lists stay too. The people who marked it stop seeing it.' }}
                </p>
                <p v-if="error" class="field-error">{{ error }}</p>
                <div class="mt-6 grid gap-3">
                    <button v-if="!parts.length" type="button" class="btn btn-danger" :disabled="busy" @click="remove">Delete {{ service?.name }}</button>
                    <button type="button" class="btn btn-outline" @click="confirmingDelete = false">Keep it</button>
                </div>
            </template>
        </Sheet>
    </main>
</template>

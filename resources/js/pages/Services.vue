<script setup>
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import Icon from '../components/Icon.vue';
import PageHeader from '../components/PageHeader.vue';
import Sheet from '../components/Sheet.vue';
import { errorMessage, isNetworkError } from '../api';
import { db } from '../db';
import { useLanding } from '../landing';
import { useLiveQuery } from '../live';
import { activeMembers } from '../members';
import { byServiceName, createService, isIn, partsOf, usualServices } from '../services';
import { scheduleLabel, scheduleOf } from '../service-times';
import { syncState } from '../sync';
import { people } from '../util';

/*
  Administrators set up the services and churches whose attendance is taken: First service,
  Midweek service, Saved Church with its parts. Each one's page says who is on its list and
  who marks it. Workers see only the ones they are assigned to mark. Nobody has to be sorted
  into one first: a list fills itself with the people marked at it.
*/
const router = useRouter();
const services = useLiveQuery(() => db.services.toArray());
const members = useLiveQuery(() => activeMembers());
const lists = useLiveQuery(() => db.gatherings.toArray());
const usual = computed(() => usualServices(lists.value ?? [], services.value ?? []));

const OFFLINE = "You're offline. Connect to the internet to change services and churches.";

function describe(service) {
    const parts = partsOf(service, services.value ?? []);
    if (parts.length) return `${parts.length} ${parts.length === 1 ? 'part' : 'parts'}: ${parts.map((p) => p.name).join(', ')}`;
    if (service.open) return 'Everyone in the church';
    const count = (members.value ?? []).filter((m) => isIn(m, service, usual.value)).length;
    return count ? people(count) : 'No one yet: it fills as people are marked';
}

/** "Sundays, 7:00am to 9:30am" (a part without its own times shows its church's), or "No set time". */
function timesLine(service) {
    return scheduleLabel(scheduleOf(service, services.value ?? [])) || 'No set time';
}

function ushersLine(service) {
    const names = (service.ushers ?? []).map((u) => u.name.split(' ')[0]);
    if (names.length) return `Marked by ${names.join(', ')}`;
    const parent = service.parent_id ? (services.value ?? []).find((s) => s.id === service.parent_id) : null;
    if (parent?.ushers?.length) return `Marked by whoever marks ${parent.name}`;
    return 'No one assigned to mark it yet';
}

const rows = computed(() =>
    (services.value ?? [])
        .filter((s) => !s.parent_id)
        .sort(byServiceName)
        .map((s) => ({ service: s, parts: partsOf(s, services.value ?? []) })),
);

// Adding
const adding = ref(false);
const form = ref({ name: '', parent_id: null, open: false });
const error = ref('');
const busy = ref(false);

// A part goes in a church that isn't a part itself and has no people of its own.
const parentChoices = computed(() =>
    (services.value ?? [])
        .filter((s) => !s.parent_id && !s.open && !(s.ministry_ids ?? []).length && !(members.value ?? []).some((m) => m.service_ids?.includes(s.id)))
        .sort(byServiceName),
);

function openAdd(parentId = null) {
    form.value = { name: '', parent_id: parentId, open: false };
    error.value = '';
    adding.value = true;
}

// From the reminder on Home when there are none yet.
useLanding({ add: () => openAdd() });

async function add() {
    const name = form.value.name.trim();
    if (!name) {
        error.value = 'Enter a name, like First service or K church.';
        return;
    }
    busy.value = true;
    try {
        const service = await createService({ ...form.value, name });
        adding.value = false;
        router.push(`/services/${service.id}`);
    } catch (e) {
        error.value = isNetworkError(e) ? OFFLINE : errorMessage(e, "It couldn't be added. Try again in a moment.");
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <main class="page">
        <PageHeader
            title="Services and churches"
            :subtitle="services?.length ? `${services.length} in all` : ''"
        />
        <p class="-mt-2 mb-5 text-ink-soft">
            Choose who marks each one. You don't have to sort people first: whoever is marked at a service is on its list from then on.
            Workers see only the lists they are assigned to mark.
        </p>

        <button type="button" class="btn btn-primary" @click="openAdd()">
            <Icon name="plus" class="size-5" />
            Add a service or church
        </button>

        <template v-if="services !== undefined">
            <div v-if="!rows.length" class="mt-8">
                <p class="text-section">None yet.</p>
                <p class="mt-2 text-ink-soft">
                    Add your services, like First service and Second service, and churches like Saved Church.
                    A church can have parts, like J, K and I church, each with its own list.
                </p>
            </div>

            <ul v-else class="mt-6 divide-y divide-line border-y border-line">
                <li v-for="row in rows" :key="row.service.id">
                    <RouterLink :to="`/services/${row.service.id}`" class="flex items-center gap-3 py-4 active:bg-brand-soft/60">
                        <span class="min-w-0 flex-1">
                            <span class="block text-name font-semibold">{{ row.service.name }}</span>
                            <span class="block text-meta text-ink-soft">{{ timesLine(row.service) }}</span>
                            <span class="block text-meta text-ink-soft">{{ describe(row.service) }}</span>
                            <span
                                v-if="!row.parts.length || row.service.ushers?.length"
                                class="block text-meta"
                                :class="ushersLine(row.service) === 'No one assigned to mark it yet' ? 'font-medium text-umber' : 'text-brand'"
                            >{{ ushersLine(row.service) }}</span>
                        </span>
                        <Icon name="chevron" class="size-5 shrink-0 text-ink-soft" />
                    </RouterLink>
                    <ul v-if="row.parts.length" class="mb-3 ml-4 border-l-2 border-line pl-4" :aria-label="`${row.service.name}'s parts`">
                        <li v-for="part in row.parts" :key="part.id">
                            <RouterLink :to="`/services/${part.id}`" class="flex items-center gap-3 py-2.5 active:bg-brand-soft/60">
                                <span class="min-w-0 flex-1">
                                    <span class="block font-semibold">{{ part.name }}</span>
                                    <span class="block text-meta text-ink-soft">{{ timesLine(part) }}</span>
                                    <span class="block text-meta text-ink-soft">{{ describe(part) }}</span>
                                    <span
                                        class="block text-meta"
                                        :class="ushersLine(part) === 'No one assigned to mark it yet' ? 'font-medium text-umber' : 'text-brand'"
                                    >{{ ushersLine(part) }}</span>
                                </span>
                                <Icon name="chevron" class="size-5 shrink-0 text-ink-soft" />
                            </RouterLink>
                        </li>
                    </ul>
                </li>
            </ul>
        </template>

        <Sheet :open="adding" :title="form.parent_id ? 'Add a part' : 'Add a service or church'" @close="adding = false">
            <form class="-mx-6 mt-4 max-h-[68dvh] overflow-y-auto px-6 pb-1" novalidate @submit.prevent="add">
                <label for="service-name" class="field-label">Name</label>
                <input
                    id="service-name"
                    v-model="form.name"
                    data-autofocus
                    class="field-input"
                    maxlength="80"
                    autocapitalize="words"
                    autocomplete="off"
                    placeholder="Like First service or K church"
                    :aria-invalid="error ? 'true' : undefined"
                    aria-describedby="service-error"
                />

                <fieldset v-if="parentChoices.length" class="mt-5">
                    <legend class="field-label">Is it part of a church?</legend>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" role="radio" class="chip" :aria-checked="form.parent_id === null" @click="form.parent_id = null">
                            No, it stands alone
                        </button>
                        <button
                            v-for="p in parentChoices"
                            :key="p.id"
                            type="button"
                            role="radio"
                            class="chip"
                            :aria-checked="form.parent_id === p.id"
                            @click="form.parent_id = p.id"
                        >
                            Part of {{ p.name }}
                        </button>
                    </div>
                    <p class="field-hint">Like K church, part of Saved Church. Each part has its own list.</p>
                </fieldset>

                <fieldset class="mt-5">
                    <legend class="field-label">Who is on its list?</legend>
                    <div class="grid gap-2">
                        <button type="button" role="radio" class="option flex-col items-start gap-0.5 py-3 text-left" :aria-checked="!form.open" @click="form.open = false">
                            <span class="font-semibold">The people who come to it</span>
                            <span class="text-meta font-normal text-ink-soft">Whoever is marked here, and anyone you put in it</span>
                        </button>
                        <button type="button" role="radio" class="option flex-col items-start gap-0.5 py-3 text-left" :aria-checked="form.open" @click="form.open = true">
                            <span class="font-semibold">Everyone in the church</span>
                            <span class="text-meta font-normal text-ink-soft">For services anyone may come to, like a Midweek service</span>
                        </button>
                    </div>
                </fieldset>

                <p v-if="error" id="service-error" class="field-error">{{ error }}</p>
                <p v-else-if="!syncState.online" class="field-hint">{{ OFFLINE }}</p>
                <div class="mt-6 grid gap-3">
                    <button type="submit" class="btn btn-primary" :disabled="busy">Add {{ form.name.trim() || 'it' }}</button>
                    <button type="button" class="btn btn-outline" @click="adding = false">Cancel</button>
                </div>
            </form>
        </Sheet>
    </main>
</template>

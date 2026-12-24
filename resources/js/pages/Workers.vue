<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import Icon from '../components/Icon.vue';
import Sheet from '../components/Sheet.vue';
import TopBar from '../components/TopBar.vue';
import { auth } from '../auth';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { errorMessage, isNetworkError } from '../api';
import { addWorker, listWorkers, newCode, removeWorker, updateWorker } from '../workers';
import { toast } from '../toast';
import { ushersAt } from '../services';
import { formatDate, joinList, localYmd } from '../util';

/*
  Administrators decide who can sign in. Adding a worker gives a one-time code
  to pass on; the worker signs in with their number and the code, then picks a password.
  Every worker can look people up; switches give each one more to do.
  A ministry leader signs in the same way but sees only the members of the ministries
  they lead, with their own switches.
*/

const workers = ref(null);
const permissionOptions = ref([]);
const leaderOptions = ref([]);
const loadError = ref('');
const ministries = useLiveQuery(() => db.ministries.orderBy('name').toArray());
// Which lists each one marks is set on the services and churches, not with a switch.
const services = useLiveQuery(() => db.services.toArray());

// The switches that apply to a role.
const optionsFor = (role) => (role === 'leader' ? leaderOptions.value : role === 'worker' ? permissionOptions.value : []);

async function load() {
    loadError.value = '';
    try {
        const data = await listWorkers();
        permissionOptions.value = data.permissions ?? [];
        leaderOptions.value = data.leader_permissions ?? [];
        workers.value = data.workers;
    } catch (e) {
        loadError.value = isNetworkError(e)
            ? 'Connect to the internet to see and add workers.'
            : errorMessage(e, "The list of workers didn't load. Try again in a moment.");
    }
}
onMounted(load);

const admins = computed(() => (workers.value ?? []).filter((w) => w.role === 'admin'));
const leaders = computed(() => (workers.value ?? []).filter((w) => w.role === 'leader'));
const others = computed(() => (workers.value ?? []).filter((w) => w.role !== 'admin' && w.role !== 'leader'));
const groups = computed(() => [
    { title: 'Administrators', list: admins.value, note: 'Can do everything, including adding workers and deleting people.' },
    { title: 'Workers', list: others.value, note: 'See the whole church, plus whatever you switch on for each one.' },
    { title: 'Ministry leaders', list: leaders.value, note: 'See only the members of the ministries they lead.', hideEmpty: true },
]);
const ROLE_NAMES = { admin: 'administrator', worker: 'worker', leader: 'ministry leader' };

function initials(name) {
    return name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0].toUpperCase())
        .join('');
}

function firstName(worker) {
    return worker.name.split(' ')[0];
}

// For the list: what each worker can do besides looking people up.
const DOES = {
    worker: {
        edit_members: 'adds and edits members',
        send_messages: 'sends texts',
        manage_ministries: 'manages ministries, titles and areas',
        archive_members: 'archives members',
        keep_open: 'keeps attendance open longer',
    },
    leader: {
        take_attendance: 'takes attendance at their meetings',
        edit_members: "changes their members' details",
        add_members: 'adds new people',
        send_messages: 'texts their members',
        keep_open: 'keeps attendance open longer',
    },
};

function abilities(worker) {
    const words = DOES[worker.role] ?? {};
    const list = (worker.permissions ?? []).map((key) => words[key]).filter(Boolean);
    // "Marks First service. Also sends texts", "Also sends texts", or "Looks people up only".
    const at = ushersAt(worker.id, services.value ?? []);
    const marks = at.length ? `Marks ${joinList(at)}` : '';
    const also = list.length ? `Also ${joinList(list)}` : '';
    return [marks, also].filter(Boolean).join('. ') || 'Looks people up only';
}

const defaultPermissions = (role = 'worker') => optionsFor(role).filter((p) => p.default).map((p) => p.key);

function toggleIn(list, id) {
    return list.includes(id) ? list.filter((x) => x !== id) : [...list, id];
}

// Adding

const adding = ref(false);
const form = reactive({ name: '', phone: '', role: 'worker', permissions: [], ministry_ids: [] });
const formErrors = ref({});
const busy = ref(false);

function openAdd() {
    Object.assign(form, { name: '', phone: '', role: 'worker', permissions: defaultPermissions('worker'), ministry_ids: [] });
    formErrors.value = {};
    adding.value = true;
}

// Each role has its own switches: start from that role's usual ones.
function chooseFormRole(role) {
    form.role = role;
    form.permissions = defaultPermissions(role);
    formErrors.value = {};
}

function toggleFormPermission(key) {
    form.permissions = form.permissions.includes(key) ? form.permissions.filter((k) => k !== key) : [...form.permissions, key];
}

function serverErrors(e, fallback) {
    if (isNetworkError(e)) return { form: "You're offline. Connect to the internet and try again." };
    if (e.response?.status === 422) {
        return Object.fromEntries(Object.entries(e.response.data.errors ?? {}).map(([k, list]) => [k, list[0]]));
    }
    return { form: errorMessage(e, fallback) };
}

async function submitAdd() {
    formErrors.value = {};
    if (!form.name.trim()) formErrors.value.name = 'Enter their name.';
    if (!form.phone.trim()) formErrors.value.phone = 'Enter their phone number.';
    if (form.role === 'leader' && !form.ministry_ids.length) formErrors.value.ministry_ids = 'Choose the ministry they lead.';
    if (Object.keys(formErrors.value).length) return;

    busy.value = true;
    try {
        const { worker, code } = await addWorker({
            ...form,
            name: form.name.trim(),
            phone: form.phone.trim(),
            ministry_ids: form.role === 'leader' ? form.ministry_ids : [],
        });
        workers.value = [...workers.value, worker].sort((a, b) => a.name.localeCompare(b.name));
        adding.value = false;
        showCode(worker, code, true);
    } catch (e) {
        formErrors.value = serverErrors(e, "Adding them failed because of a server problem. Try again in a moment.");
    } finally {
        busy.value = false;
    }
}

// The one-time code, shown once

const issued = ref(null); // { worker, code, isNew }

function showCode(worker, code, isNew) {
    issued.value = { worker, code, isNew };
}

const spacedCode = computed(() => (issued.value ? `${issued.value.code.slice(0, 3)} ${issued.value.code.slice(3)}` : ''));

const smsLink = computed(() => {
    if (!issued.value) return '';
    const { worker, code } = issued.value;
    const text = `Nachal: open ${window.location.origin} and sign in with your phone number and the code ${code}. Then choose your own password. The code works once.`;
    return `sms:${worker.phone}?body=${encodeURIComponent(text)}`;
});

async function copyCode() {
    try {
        await navigator.clipboard.writeText(issued.value.code);
        toast('Code copied.');
    } catch {
        toast("This phone didn't allow copying. Read the code out or send it by text.");
    }
}

// One worker's options

const selected = ref(null);
const confirmingRemove = ref(false);
const actionError = ref('');

const choosingLead = ref(false); // making someone a leader: pick their ministries first
const leadChoice = ref([]);

function open(worker) {
    selected.value = worker;
    confirmingRemove.value = false;
    choosingLead.value = false;
    actionError.value = '';
}

function replace(worker) {
    workers.value = workers.value.map((w) => (w.id === worker.id ? worker : w));
}

function startLeader() {
    leadChoice.value = [];
    choosingLead.value = true;
    actionError.value = '';
}

async function changeRole(role) {
    if (role === 'leader' && !leadChoice.value.length) {
        actionError.value = 'Choose the ministry they lead.';
        return;
    }
    busy.value = true;
    actionError.value = '';
    try {
        const worker = await updateWorker(selected.value.id, { role, ...(role === 'leader' ? { ministry_ids: leadChoice.value } : {}) });
        replace(worker);
        selected.value = null;
        choosingLead.value = false;
        toast(role === 'leader'
            ? `${firstName(worker)} now leads ${joinList(worker.ministry_names ?? [])}.`
            : `${firstName(worker)} is now ${role === 'admin' ? 'an administrator' : 'a worker'}.`);
    } catch (e) {
        actionError.value = Object.values(serverErrors(e, "That didn't save. Try again in a moment."))[0];
    } finally {
        busy.value = false;
    }
}

// Each switch saves as soon as it's flipped. One at a time, so the saves can't cross.
async function togglePermission(option) {
    const worker = selected.value;
    const had = worker.permissions.includes(option.key);
    const permissions = had ? worker.permissions.filter((k) => k !== option.key) : [...worker.permissions, option.key];
    selected.value = { ...worker, permissions };
    busy.value = true;
    actionError.value = '';
    try {
        const saved = await updateWorker(worker.id, { permissions });
        replace(saved);
        if (selected.value?.id === saved.id) selected.value = saved;
        const what = option.label.charAt(0).toLowerCase() + option.label.slice(1);
        toast(had ? `${firstName(saved)} can no longer ${what}.` : `${firstName(saved)} can now ${what}.`);
    } catch (e) {
        if (selected.value?.id === worker.id) selected.value = worker;
        actionError.value = Object.values(serverErrors(e, "That didn't save. Try again in a moment."))[0];
    } finally {
        busy.value = false;
    }
}

// Which ministries a leader leads. Saves straight away; they always lead at least one.
async function toggleLed(ministry) {
    const worker = selected.value;
    const ids = toggleIn(worker.ministry_ids ?? [], ministry.id);
    if (!ids.length) {
        actionError.value = `A leader leads at least one ministry. To stop ${firstName(worker)} leading, make them a worker.`;
        return;
    }
    busy.value = true;
    actionError.value = '';
    try {
        const saved = await updateWorker(worker.id, { ministry_ids: ids });
        replace(saved);
        if (selected.value?.id === saved.id) selected.value = saved;
        toast(`${firstName(saved)} now leads ${joinList(saved.ministry_names ?? [])}.`);
    } catch (e) {
        actionError.value = Object.values(serverErrors(e, "That didn't save. Try again in a moment."))[0];
    } finally {
        busy.value = false;
    }
}

async function resetCode() {
    busy.value = true;
    actionError.value = '';
    try {
        const { worker, code } = await newCode(selected.value.id);
        replace(worker);
        selected.value = null;
        showCode(worker, code, false);
    } catch (e) {
        actionError.value = Object.values(serverErrors(e, "A new code couldn't be made. Try again in a moment."))[0];
    } finally {
        busy.value = false;
    }
}

async function remove() {
    busy.value = true;
    actionError.value = '';
    try {
        await removeWorker(selected.value.id);
        const name = firstName(selected.value);
        workers.value = workers.value.filter((w) => w.id !== selected.value.id);
        selected.value = null;
        toast(`${name} can no longer sign in.`);
    } catch (e) {
        actionError.value = Object.values(serverErrors(e, "That didn't work. Try again in a moment."))[0];
    } finally {
        busy.value = false;
    }
}

const isMe = (worker) => worker?.id === auth.user?.id;

// "Added by Pastor John on 1 December 2026". The name is missing for the first administrator,
// and when whoever added them has since been removed.
function addedLine(worker) {
    const on = formatDate(localYmd(worker.added_at));
    return worker.added_by_name ? `Added by ${worker.added_by_name} on ${on}` : `Added on ${on}`;
}
</script>

<template>
    <main class="page">
        <TopBar fallback="/settings" />
        <h1 class="mt-2 text-title font-bold tracking-tight">Workers</h1>
        <p class="mt-2 text-ink-soft">Only these phone numbers can sign in to Nachal.</p>

        <button type="button" class="btn btn-primary mt-6" :disabled="!workers" @click="openAdd">
            <Icon name="worker" class="size-5" />
            Add a worker
        </button>

        <div v-if="loadError" class="mt-8 rounded-xl bg-marigold-soft px-4 py-3 text-umber">
            <p>{{ loadError }}</p>
            <button type="button" class="btn btn-quiet mt-1 -ml-3 text-umber" @click="load">Try again</button>
        </div>

        <p v-else-if="!workers" class="mt-8 text-ink-soft">Loading…</p>

        <template v-else>
            <section v-for="group in groups.filter((g) => !g.hideEmpty || g.list.length)" :key="group.title" class="mt-9">
                <h2 class="text-section font-bold">{{ group.title }} <span class="font-normal text-ink-soft">{{ group.list.length }}</span></h2>
                <p class="mt-0.5 text-meta text-ink-soft">{{ group.note }}</p>
                <p v-if="!group.list.length" class="mt-3 text-ink-soft">No one yet.</p>
                <ul class="mt-2 divide-y divide-line">
                    <li v-for="worker in group.list" :key="worker.id">
                        <button type="button" class="flex w-full items-center gap-4 py-3 text-left active:bg-brand-soft/60" @click="open(worker)">
                            <span class="grid size-11 shrink-0 place-items-center rounded-full bg-brand-soft text-[0.9375rem] font-bold text-brand">
                                {{ initials(worker.name) }}
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-name font-semibold">
                                    {{ worker.name }}<span v-if="isMe(worker)" class="font-normal text-ink-soft"> (you)</span>
                                </span>
                                <span class="block text-meta text-ink-soft">{{ worker.phone_display ?? worker.phone }}</span>
                                <span v-if="worker.role === 'leader'" class="block text-meta font-semibold text-brand">
                                    Leads {{ worker.ministry_names?.length ? joinList(worker.ministry_names) : 'no ministry yet' }}
                                </span>
                                <span v-if="worker.role !== 'admin'" class="block text-meta text-ink-soft">{{ abilities(worker) }}</span>
                                <span v-if="!worker.has_signed_in" class="mt-0.5 block text-meta font-medium text-umber">
                                    Hasn't chosen a password yet
                                </span>
                            </span>
                            <Icon name="chevron" class="size-5 shrink-0 text-ink-soft" />
                        </button>
                    </li>
                </ul>
            </section>
        </template>

        <!-- Add a worker -->
        <Sheet :open="adding" title="Add a worker" @close="adding = false">
            <form class="mt-5 space-y-5" novalidate @submit.prevent="submitAdd">
                <div>
                    <label for="worker-name" class="field-label">Name</label>
                    <input
                        id="worker-name"
                        v-model="form.name"
                        type="text"
                        autocomplete="off"
                        autocapitalize="words"
                        class="field-input"
                        :aria-invalid="Boolean(formErrors.name)"
                    />
                    <p v-if="formErrors.name" class="field-error">{{ formErrors.name }}</p>
                </div>
                <div>
                    <label for="worker-phone" class="field-label">Phone number</label>
                    <input
                        id="worker-phone"
                        v-model="form.phone"
                        type="tel"
                        inputmode="tel"
                        autocomplete="off"
                        class="field-input"
                        :aria-invalid="Boolean(formErrors.phone)"
                        aria-describedby="worker-phone-hint"
                    />
                    <p v-if="formErrors.phone" class="field-error">{{ formErrors.phone }}</p>
                    <p v-else id="worker-phone-hint" class="field-hint">The number they'll sign in with.</p>
                </div>
                <fieldset>
                    <legend class="field-label">Role</legend>
                    <div class="grid gap-2">
                        <label class="choice justify-start px-4 py-3 text-left">
                            <input :checked="form.role === 'worker'" type="radio" name="worker-role" value="worker" class="sr-only" @change="chooseFormRole('worker')" />
                            <span>
                                <span class="block font-semibold">Worker</span>
                                <span class="block text-meta font-normal opacity-80">Sees the whole church, plus what you switch on below</span>
                            </span>
                        </label>
                        <label class="choice justify-start px-4 py-3 text-left">
                            <input :checked="form.role === 'leader'" type="radio" name="worker-role" value="leader" class="sr-only" @change="chooseFormRole('leader')" />
                            <span>
                                <span class="block font-semibold">Ministry leader</span>
                                <span class="block text-meta font-normal opacity-80">Sees only the members of the ministry they lead</span>
                            </span>
                        </label>
                        <label class="choice justify-start px-4 py-3 text-left">
                            <input :checked="form.role === 'admin'" type="radio" name="worker-role" value="admin" class="sr-only" @change="chooseFormRole('admin')" />
                            <span>
                                <span class="block font-semibold">Administrator</span>
                                <span class="block text-meta font-normal opacity-80">Can do everything, including adding workers</span>
                            </span>
                        </label>
                    </div>
                </fieldset>
                <fieldset v-if="form.role === 'leader'">
                    <legend class="field-label">Which ministry do they lead?</legend>
                    <p v-if="!ministries?.length" class="text-ink-soft">Add a ministry first, from the Ministries page.</p>
                    <div v-else class="flex flex-wrap gap-2">
                        <button
                            v-for="m in ministries"
                            :key="m.id"
                            type="button"
                            class="chip"
                            :aria-pressed="form.ministry_ids.includes(m.id)"
                            @click="form.ministry_ids = toggleIn(form.ministry_ids, m.id); formErrors.ministry_ids = ''"
                        >
                            {{ m.name }}
                        </button>
                    </div>
                    <p v-if="formErrors.ministry_ids" class="field-error">{{ formErrors.ministry_ids }}</p>
                    <p v-else class="field-hint">They'll see only the people in the ministries you choose.</p>
                </fieldset>
                <fieldset v-if="optionsFor(form.role).length">
                    <legend class="field-label">What they can do</legend>
                    <p v-if="form.role === 'leader'" class="mb-2 text-meta text-ink-soft">For their own members only. Every leader can look up their members and write follow-up notes.</p>
                    <div class="divide-y divide-line border-y border-line">
                        <button
                            v-for="option in optionsFor(form.role)"
                            :key="option.key"
                            type="button"
                            role="switch"
                            :aria-checked="form.permissions.includes(option.key)"
                            class="flex w-full items-center gap-4 py-3 text-left"
                            @click="toggleFormPermission(option.key)"
                        >
                            <span class="min-w-0 flex-1">
                                <span class="block font-semibold">{{ option.label }}</span>
                                <span class="block text-meta text-ink-soft">{{ option.hint }}</span>
                            </span>
                            <span class="switch" aria-hidden="true" />
                        </button>
                    </div>
                </fieldset>

                <p v-if="formErrors.form" role="alert" class="font-medium text-danger">{{ formErrors.form }}</p>

                <div class="grid gap-3 pt-1">
                    <button type="submit" class="btn btn-primary" :disabled="busy">{{ busy ? 'Adding…' : 'Add and get their code' }}</button>
                    <button type="button" class="btn btn-outline" @click="adding = false">Cancel</button>
                </div>
            </form>
        </Sheet>

        <!-- The code, shown once -->
        <Sheet :open="Boolean(issued)" :title="issued ? (issued.isNew ? `${firstName(issued.worker)} is added` : `New code for ${firstName(issued.worker)}`) : ''" @close="issued = null">
            <template v-if="issued">
                <p class="mt-2 text-ink-soft">
                    Give {{ firstName(issued.worker) }} this code. They sign in with
                    <span class="font-semibold text-ink">{{ issued.worker.phone_display }}</span>
                    and the code, then choose their own password.
                </p>
                <p class="mt-5 rounded-2xl bg-brand-soft py-5 text-center text-[2.5rem] leading-none font-bold tracking-[0.12em] text-brand tabular-nums" aria-label="Sign-in code">
                    {{ spacedCode }}
                </p>
                <p class="mt-3 text-meta text-ink-soft">It works once. You won't see it again after you close this, but you can make a new one.</p>
                <div class="mt-6 grid gap-3">
                    <a :href="smsLink" class="btn btn-primary">
                        <Icon name="phone" class="size-5" />
                        Send it by text message
                    </a>
                    <button type="button" class="btn btn-outline" @click="copyCode">Copy code</button>
                    <button type="button" class="btn btn-quiet" @click="issued = null">Done</button>
                </div>
            </template>
        </Sheet>

        <!-- One worker -->
        <Sheet :open="Boolean(selected)" :title="selected?.name ?? ''" @close="selected = null">
            <template v-if="selected">
                <p class="mt-1 text-ink-soft">
                    {{ selected.phone_display ?? selected.phone }}, {{ ROLE_NAMES[selected.role] ?? selected.role }}
                </p>
                <p v-if="selected.added_at" class="mt-0.5 text-meta text-ink-soft">{{ addedLine(selected) }}</p>

                <template v-if="isMe(selected)">
                    <p class="mt-5">This is you.</p>
                    <div class="mt-4 grid gap-3">
                        <RouterLink to="/settings/account/edit" class="btn btn-primary">Edit your profile</RouterLink>
                        <RouterLink to="/password" class="btn btn-outline">Change password</RouterLink>
                    </div>
                </template>

                <template v-else-if="choosingLead">
                    <h3 class="mt-5 font-bold">Which ministry will {{ firstName(selected) }} lead?</h3>
                    <p class="text-meta text-ink-soft">They'll see only the people in these ministries, and nobody else.</p>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <button
                            v-for="m in ministries ?? []"
                            :key="m.id"
                            type="button"
                            class="chip"
                            :aria-pressed="leadChoice.includes(m.id)"
                            @click="leadChoice = toggleIn(leadChoice, m.id); actionError = ''"
                        >
                            {{ m.name }}
                        </button>
                    </div>
                    <div class="mt-6 grid gap-3">
                        <button type="button" class="btn btn-primary" :disabled="busy" @click="changeRole('leader')">Make {{ firstName(selected) }} a leader</button>
                        <button type="button" class="btn btn-outline" @click="choosingLead = false">Cancel</button>
                    </div>
                </template>

                <template v-else-if="!confirmingRemove">
                    <section v-if="selected.role === 'leader'" class="mt-5" aria-labelledby="worker-leads-heading">
                        <h3 id="worker-leads-heading" class="font-bold">Ministries {{ firstName(selected) }} leads</h3>
                        <p class="text-meta text-ink-soft">They see only the people in these. Tap to change.</p>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <button
                                v-for="m in ministries ?? []"
                                :key="m.id"
                                type="button"
                                class="chip"
                                :disabled="busy"
                                :aria-pressed="(selected.ministry_ids ?? []).includes(m.id)"
                                @click="toggleLed(m)"
                            >
                                {{ m.name }}
                            </button>
                        </div>
                    </section>
                    <section v-if="optionsFor(selected.role).length" class="mt-5" aria-labelledby="worker-can-heading">
                        <h3 id="worker-can-heading" class="font-bold">What {{ firstName(selected) }} can do</h3>
                        <p class="text-meta text-ink-soft">
                            {{ selected.role === 'leader'
                                ? 'For their own members only. Every leader can look up their members and write follow-up notes.'
                                : 'Everyone who signs in can look people up and write follow-up notes.' }}
                            Changes reach their phone at its next sync.
                        </p>
                        <div class="mt-2 divide-y divide-line border-y border-line">
                            <button
                                v-for="option in optionsFor(selected.role)"
                                :key="option.key"
                                type="button"
                                role="switch"
                                :aria-checked="selected.permissions.includes(option.key)"
                                :disabled="busy"
                                class="flex w-full items-center gap-4 py-3 text-left disabled:cursor-wait"
                                @click="togglePermission(option)"
                            >
                                <span class="min-w-0 flex-1">
                                    <span class="block font-semibold">{{ option.label }}</span>
                                    <span class="block text-meta text-ink-soft">{{ option.hint }}</span>
                                </span>
                                <span class="switch" aria-hidden="true" />
                            </button>
                        </div>
                    </section>
                    <p v-else-if="selected.role === 'admin'" class="mt-5 text-ink-soft">Administrators can do everything.</p>

                    <section v-if="selected.role !== 'admin'" class="mt-5" aria-labelledby="worker-marks-heading">
                        <h3 id="worker-marks-heading" class="font-bold">Marks attendance at</h3>
                        <p class="text-ink-soft">
                            {{ ushersAt(selected.id, services ?? []).length
                                ? joinList(ushersAt(selected.id, services ?? []))
                                : `Nothing yet. ${firstName(selected)} sees only the services and churches you assign them to mark.` }}
                        </p>
                        <RouterLink to="/services" class="btn btn-outline mt-3" @click="selected = null">
                            <Icon name="attendance" class="size-5" />
                            Choose in Services and churches
                        </RouterLink>
                    </section>

                    <div class="mt-6 grid gap-3">
                        <button v-if="selected.role !== 'worker'" type="button" class="btn btn-outline" :disabled="busy" @click="changeRole('worker')">
                            Make a worker
                        </button>
                        <button v-if="selected.role !== 'leader' && ministries?.length" type="button" class="btn btn-outline" :disabled="busy" @click="startLeader">
                            Make a ministry leader
                        </button>
                        <button v-if="selected.role !== 'admin'" type="button" class="btn btn-outline" :disabled="busy" @click="changeRole('admin')">
                            Make an administrator
                        </button>
                        <button type="button" class="btn btn-outline" :disabled="busy" @click="resetCode">
                            <Icon name="key" class="size-5" />
                            Give a new sign-in code
                        </button>
                        <button type="button" class="btn btn-danger-quiet" :disabled="busy" @click="confirmingRemove = true">
                            Remove their access
                        </button>
                    </div>
                    <p class="mt-3 text-meta text-ink-soft">A new code is how someone gets back in after forgetting their password. Their old password stops working.</p>
                </template>

                <template v-else>
                    <p class="mt-5">
                        {{ firstName(selected) }} will be signed out on every phone and can't sign in again unless you add their number back.
                        The directory isn't changed.
                    </p>
                    <div class="mt-6 grid gap-3">
                        <button type="button" class="btn btn-danger" :disabled="busy" @click="remove">Remove {{ firstName(selected) }}</button>
                        <button type="button" class="btn btn-outline" @click="confirmingRemove = false">Keep {{ firstName(selected) }}</button>
                    </div>
                </template>

                <p v-if="actionError" role="alert" class="mt-4 font-medium text-danger">{{ actionError }}</p>
            </template>
        </Sheet>
    </main>
</template>

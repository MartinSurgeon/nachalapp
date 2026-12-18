<script setup>
import { computed, nextTick, onBeforeUnmount, reactive, ref, shallowRef, watch } from 'vue';
import { useRouter } from 'vue-router';
import AreaPicker from '../components/AreaPicker.vue';
import Icon from '../components/Icon.vue';
import MemberPhoto from '../components/MemberPhoto.vue';
import PersonName from '../components/PersonName.vue';
import RelativePicker from '../components/RelativePicker.vue';
import TopBar from '../components/TopBar.vue';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { saveMember } from '../members';
import { useOptions } from '../options';
import { pendingPhotoUrl } from '../photos';
import PhotoFramer from '../components/PhotoFramer.vue';
import { syncState } from '../sync';
import { auth, can } from '../auth';
import { titleColour } from '../title-store';
import { areaKey, areas, normalizeDigitalAddress } from '../area-store';
import { toast } from '../toast';
import { relativeLabel, sortLinks } from '../relatives';
import { displayPhone, normalizePhone } from '../phone';
import { birthValue, daysInMonth, goBack, joinList, monthName, parseBirth, todayYmd } from '../util';
import { hasParts, serviceLabel, usualServices } from '../services';

const props = defineProps({ id: { type: String, default: null } });
const router = useRouter();
const isNew = !props.id;
const options = useOptions();
const ministries = useLiveQuery(() => db.ministries.orderBy('name').toArray());
const titles = useLiveQuery(() => db.titles.orderBy('id').toArray());
const canEditTitles = computed(() => can('manage_ministries'));
const today = todayYmd();

const form = reactive({
    title_id: null,
    first_name: '',
    last_name: '',
    gender: '',
    // Date of birth in parts, so the year can be left out: "25", "12", "" is 25 December.
    birth_day: '',
    birth_month: '',
    birth_year: '',
    area_id: null,
    // A place not in the list of areas yet: the server adds it when the person is saved.
    new_area: '',
    directions: '',
    digital_address: '',
    phone: '',
    email: '',
    ministry_ids: [],
    service_ids: [],
    relatives: [],
});
let initialRelatives = '[]';
let initialServices = '[]';

// A ministry leader's phone only has their own ministries, and they only see people in one of them.
const scoped = computed(() => Boolean(auth.user?.scoped));
if (isNew && scoped.value && (auth.user?.ministry_ids ?? []).length === 1) {
    form.ministry_ids = [...auth.user.ministry_ids];
}
const leavingMyMinistries = computed(() => scoped.value && !isNew && !form.ministry_ids.length);

// Load once (not live), so a sync in the background can't overwrite what's being typed.
const existing = shallowRef(null);
const status = ref(isNew ? 'ready' : 'loading');
if (!isNew) {
    db.members.get(props.id).then((member) => {
        if (!member) {
            status.value = 'missing';
            return;
        }
        existing.value = member;
        Object.assign(form, {
            title_id: member.title_id ?? null,
            first_name: member.first_name ?? '',
            last_name: member.last_name ?? '',
            gender: member.gender ?? '',
            birth_day: parseBirth(member.date_of_birth)?.d ?? '',
            birth_month: parseBirth(member.date_of_birth)?.m ?? '',
            birth_year: parseBirth(member.date_of_birth)?.y ?? '',
            area_id: member.area_id ?? null,
            new_area: '',
            directions: member.directions ?? '',
            digital_address: member.digital_address ?? '',
            phone: member.phone ? displayPhone(member.phone, options.value.phone_country_code) : '',
            email: member.email ?? '',
            ministry_ids: [...(member.ministry_ids ?? [])],
            service_ids: [...(member.service_ids ?? [])],
            relatives: sortLinks(member.relatives ?? []).map((link) => ({ ...link })),
        });
        initialRelatives = JSON.stringify(form.relatives);
        initialServices = JSON.stringify([...form.service_ids].sort((a, b) => a - b));
        // A place typed in but not uploaded yet, or a record from before areas: the name as typed.
        if (!('area_id' in member) && member.location?.trim()) {
            const typed = member.location.trim();
            const match = [...areas.values()].find((a) => areaKey(a.name) === areaKey(typed));
            if (match) form.area_id = match.id;
            else form.new_area = typed;
        }
        status.value = 'ready';
    });
}

// Photo: a new one chosen here, or the existing one removed.
const newPhoto = shallowRef(null);
const newPhotoUrl = ref(null);
const removePhoto = ref(false);
const photoError = ref('');

const photoUrl = computed(() => {
    if (newPhotoUrl.value) return newPhotoUrl.value;
    if (removePhoto.value || !existing.value) return null;
    return pendingPhotoUrl(existing.value.id) ?? existing.value.photo_url ?? null;
});

function setNewPhoto(blob) {
    if (newPhotoUrl.value) URL.revokeObjectURL(newPhotoUrl.value);
    newPhoto.value = blob;
    newPhotoUrl.value = blob ? URL.createObjectURL(blob) : null;
}

// A chosen photo opens in the framer first, so the face can be put in the middle.
const framing = shallowRef(null);

function choosePhoto(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    photoError.value = '';
    framing.value = file;
}

function framed(blob) {
    framing.value = null;
    setNewPhoto(blob);
    removePhoto.value = false;
}

function framingFailed() {
    framing.value = null;
    photoError.value = "That photo couldn't be opened. Choose a JPEG or PNG image.";
}

function clearPhoto() {
    setNewPhoto(null);
    removePhoto.value = true;
}

onBeforeUnmount(() => setNewPhoto(null));

// The services and churches someone can be put in: each with a list of its own, not open to everyone.
const services = useLiveQuery(() => db.services.toArray());
const serviceChoices = computed(() =>
    (services.value ?? [])
        .filter((s) => !s.open && !hasParts(s, services.value))
        .map((s) => ({ ...s, label: serviceLabel(s, services.value) }))
        .sort((a, b) => a.label.localeCompare(b.label)),
);
// Through a ministry, someone is in a service already: shown ticked, and not changed here.
const throughMinistry = (s) => (s.ministry_ids ?? []).some((id) => form.ministry_ids.includes(id));

// Where an existing person usually comes, learned from the lists they were marked on: told here,
// so whoever edits them can see it before choosing.
const theirLists = useLiveQuery(
    () => (props.id ? db.gatherings.where('present_ids').equals(props.id).toArray() : []),
    () => props.id,
);
const learnedServices = computed(() => {
    const usual = usualServices(theirLists.value ?? [], services.value ?? []).get(props.id);
    if (!usual) return '';
    return joinList(serviceChoices.value.filter((s) => usual.has(s.id) && !form.service_ids.includes(s.id) && !throughMinistry(s)).map((s) => s.label));
});

function toggleService(id) {
    const i = form.service_ids.indexOf(id);
    if (i >= 0) form.service_ids.splice(i, 1);
    else form.service_ids.push(id);
}

function toggleMinistry(id) {
    const i = form.ministry_ids.indexOf(id);
    if (i >= 0) form.ministry_ids.splice(i, 1);
    else form.ministry_ids.push(id);
    delete errors.ministry_ids;
}

// Family links: who else in the church this person is related to.
const allMembers = useLiveQuery(() => db.members.toArray());
const membersById = computed(() => new Map((allMembers.value ?? []).map((m) => [m.id, m])));
const linkedRelatives = computed(() =>
    form.relatives
        .map((link) => ({ ...link, person: membersById.value.get(link.member_id) }))
        .filter((link) => link.person),
);
const picker = ref({ open: false, person: null });

function openPicker(person = null) {
    picker.value = { open: true, person };
}

function pickRelative(link) {
    const i = form.relatives.findIndex((l) => l.member_id === link.member_id);
    if (i >= 0) form.relatives[i] = link;
    else form.relatives.push(link);
    form.relatives = sortLinks(form.relatives);
    picker.value = { open: false, person: null };
}

function removeRelative(memberId) {
    form.relatives = form.relatives.filter((l) => l.member_id !== memberId);
}

const errors = reactive({});

// Clear a field's error as soon as it's edited.
for (const key of ['first_name', 'last_name', 'gender', 'phone', 'email', 'digital_address']) {
    watch(
        () => form[key],
        () => delete errors[key],
    );
}
watch(
    () => [form.birth_day, form.birth_month, form.birth_year],
    () => delete errors.date_of_birth,
);

// An administrator chooses whether the year of birth is asked. Someone whose year is already
// saved keeps it on the form, so it isn't hidden or lost.
const askYear = computed(() => options.value.birth_year !== false || Boolean(form.birth_year));
const thisYear = Number(today.slice(0, 4));
const days = Array.from({ length: 31 }, (_, i) => i + 1);
const months = Array.from({ length: 12 }, (_, i) => ({ value: i + 1, label: monthName(i) }));

function birthError() {
    const day = Number(form.birth_day) || 0;
    const month = Number(form.birth_month) || 0;
    const yearText = String(form.birth_year ?? '').trim();
    if (!day && !month && !yearText) return '';
    if (!day || !month) return 'Choose both the day and the month.';
    if (yearText) {
        const year = Number(yearText);
        if (!/^\d{4}$/.test(yearText) || year <= 1900) return 'Type the year with four numbers, like 1988.';
        if (year > thisYear || birthValue(year, month, day) > today) return 'The date of birth cannot be in the future.';
        if (day > daysInMonth(month, year)) return `${monthName(month - 1)} ${year} had only ${daysInMonth(month, year)} days.`;
    } else if (day > daysInMonth(month, 0)) {
        return `${monthName(month - 1)} has only ${daysInMonth(month, 0)} days.`;
    }
    return '';
}

function validate() {
    for (const key of Object.keys(errors)) delete errors[key];
    if (!form.first_name.trim()) errors.first_name = 'Enter a first name.';
    if (!form.last_name.trim()) errors.last_name = 'Enter a last name.';
    if (!form.gender) errors.gender = 'Choose a gender.';
    const birth = birthError();
    if (birth) errors.date_of_birth = birth;
    if (form.phone.trim() && !normalizePhone(form.phone, options.value.phone_country_code)) {
        errors.phone = "That doesn't look like a phone number. Type it like 0241234567.";
    }
    if (form.email.trim() && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.email.trim())) {
        errors.email = "That doesn't look like an email address.";
    }
    if (form.digital_address.trim() && !normalizeDigitalAddress(form.digital_address)) {
        errors.digital_address = "That doesn't look like a Ghana Post digital address. Type it like GA-123-4567.";
    }
    if (scoped.value && isNew && !form.ministry_ids.length) {
        errors.ministry_ids = 'Choose at least one of your ministries, so you can still see them.';
    }
    return Object.keys(errors).length === 0;
}

const saving = ref(false);

async function submit() {
    if (!validate()) {
        await nextTick();
        document.querySelector('[aria-invalid="true"]')?.focus();
        return;
    }
    saving.value = true;
    try {
        const id = await saveMember(
            {
                ...form,
                id: props.id ?? undefined,
                // Stored the way the server stores it (+233241234567), so call links work offline too.
                phone: normalizePhone(form.phone, options.value.phone_country_code),
                email: form.email.trim().toLowerCase(),
                digital_address: normalizeDigitalAddress(form.digital_address) ?? '',
                date_of_birth: birthValue(String(form.birth_year ?? '').trim(), form.birth_month, form.birth_day),
                new_area: form.area_id === null ? form.new_area.trim() : '',
            },
            {
                photo: newPhoto.value,
                removePhoto: removePhoto.value && !newPhoto.value,
                relativesChanged: JSON.stringify(form.relatives) !== initialRelatives,
                servicesChanged: JSON.stringify([...form.service_ids].sort((a, b) => a - b)) !== initialServices,
            },
        );
        // navigator.onLine stays true when only the server is unreachable, so trust the last sync too.
        toast(
            navigator.onLine && syncState.online
                ? isNew ? 'Member added' : 'Changes saved'
                : "Saved on this phone. It uploads when you're back online.",
        );
        if (isNew) router.replace(`/members/${id}`);
        else goBack(router, `/members/${id}`);
    } catch (e) {
        console.error(e);
        toast("Couldn't save on this phone. Free up some storage space, then try again.", { tone: 'error', timeout: 6000 });
    } finally {
        saving.value = false;
    }
}

// Written the one way the server keeps it, once they've finished typing: "ga1234567" becomes GA-123-4567.
function tidyDigitalAddress() {
    const tidy = normalizeDigitalAddress(form.digital_address);
    if (tidy) form.digital_address = tidy;
}

const invalid = (key) => (errors[key] ? 'true' : undefined);
const describedBy = (key) => (errors[key] ? `${key}-error` : undefined);
</script>

<template>
    <main class="page pb-[calc(9rem+env(safe-area-inset-bottom))]">
        <TopBar back-label="Cancel" :fallback="isNew ? '/members' : `/members/${id}`" />
        <h1 class="mt-2 text-title font-bold tracking-tight">{{ isNew ? 'New member' : 'Edit member' }}</h1>

        <div v-if="status === 'missing'" class="mt-8">
            <p class="text-section">This person isn't in the directory.</p>
            <p class="mt-2 text-ink-soft">They may have been deleted on another device.</p>
            <RouterLink to="/members" class="btn btn-outline mt-6">See all members</RouterLink>
        </div>

        <form v-else-if="status === 'ready'" id="member-form" class="mt-8 space-y-7" novalidate @submit.prevent="submit">
            <div>
                <div class="flex items-center gap-5">
                    <div class="pebble-2 grid size-28 shrink-0 place-items-center overflow-hidden bg-brand-soft text-brand">
                        <img v-if="photoUrl" :src="photoUrl" alt="Member photo" class="size-full object-cover" />
                        <Icon v-else name="camera" class="size-9" />
                    </div>
                    <div class="flex flex-col items-start gap-1">
                        <label class="btn btn-outline">
                            <input type="file" accept="image/*" class="sr-only" @change="choosePhoto" />
                            {{ photoUrl ? 'Change photo' : 'Add photo' }}
                        </label>
                        <button v-if="photoUrl" type="button" class="btn btn-danger-quiet min-h-11" @click="clearPhoto">Remove photo</button>
                    </div>
                </div>
                <p v-if="photoError" class="field-error">{{ photoError }}</p>
            </div>

            <fieldset v-if="titles?.length || canEditTitles">
                <legend class="field-label">Title</legend>
                <div class="flex flex-wrap gap-2" role="radiogroup" aria-label="Title">
                    <button type="button" role="radio" class="chip" :aria-checked="form.title_id === null" @click="form.title_id = null">
                        None
                    </button>
                    <button
                        v-for="t in titles"
                        :key="t.id"
                        type="button"
                        role="radio"
                        class="chip"
                        :aria-checked="form.title_id === t.id"
                        @click="form.title_id = t.id"
                    >
                        <span v-if="form.title_id !== t.id" class="-ml-1.5 mr-2 size-2.5 rounded-full bg-current" :class="titleColour(t).text" aria-hidden="true"></span>
                        {{ t.name }}
                    </button>
                </div>
                <RouterLink v-if="canEditTitles" to="/titles" class="btn btn-outline mt-3">
                    <Icon name="tag" class="size-5" />
                    Add or change titles
                </RouterLink>
            </fieldset>

            <div class="grid gap-7 sm:grid-cols-2 sm:gap-4">
                <div>
                    <label for="first_name" class="field-label">First name</label>
                    <input
                        id="first_name"
                        v-model="form.first_name"
                        class="field-input"
                        autocomplete="off"
                        autocapitalize="words"
                        maxlength="80"
                        :aria-invalid="invalid('first_name')"
                        :aria-describedby="describedBy('first_name')"
                    />
                    <p v-if="errors.first_name" id="first_name-error" class="field-error">{{ errors.first_name }}</p>
                </div>
                <div>
                    <label for="last_name" class="field-label">Last name</label>
                    <input
                        id="last_name"
                        v-model="form.last_name"
                        class="field-input"
                        autocomplete="off"
                        autocapitalize="words"
                        maxlength="80"
                        :aria-invalid="invalid('last_name')"
                        :aria-describedby="describedBy('last_name')"
                    />
                    <p v-if="errors.last_name" id="last_name-error" class="field-error">{{ errors.last_name }}</p>
                </div>
            </div>

            <fieldset :aria-describedby="describedBy('gender')">
                <legend class="field-label">Gender</legend>
                <div class="grid grid-cols-2 gap-3">
                    <label v-for="(label, key) in options.genders" :key="key" class="choice" :aria-invalid="invalid('gender')">
                        <input
                            v-model="form.gender"
                            type="radio"
                            name="gender"
                            :value="key"
                            class="sr-only"
                            :aria-invalid="invalid('gender')"
                        />
                        {{ label }}
                    </label>
                </div>
                <p v-if="errors.gender" id="gender-error" class="field-error">{{ errors.gender }}</p>
            </fieldset>

            <fieldset :aria-describedby="describedBy('date_of_birth') ?? (askYear ? 'birth-hint' : undefined)">
                <legend class="field-label">{{ askYear ? 'Date of birth' : 'Birthday' }}</legend>
                <div class="grid gap-3" :class="askYear ? 'grid-cols-[5.5rem_minmax(0,1fr)_6.5rem]' : 'grid-cols-[5.5rem_minmax(0,1fr)]'">
                    <div>
                        <label for="birth_day" class="mb-1 block text-meta text-ink-soft">Day</label>
                        <select id="birth_day" v-model="form.birth_day" class="field-input field-select" :aria-invalid="invalid('date_of_birth')">
                            <option value="">–</option>
                            <option v-for="d in days" :key="d" :value="d">{{ d }}</option>
                        </select>
                    </div>
                    <div>
                        <label for="birth_month" class="mb-1 block text-meta text-ink-soft">Month</label>
                        <select id="birth_month" v-model="form.birth_month" class="field-input field-select" :aria-invalid="invalid('date_of_birth')">
                            <option value="">–</option>
                            <option v-for="m in months" :key="m.value" :value="m.value">{{ m.label }}</option>
                        </select>
                    </div>
                    <div v-if="askYear">
                        <label for="birth_year" class="mb-1 block text-meta text-ink-soft">Year</label>
                        <input
                            id="birth_year"
                            v-model="form.birth_year"
                            class="field-input"
                            inputmode="numeric"
                            maxlength="4"
                            autocomplete="off"
                            placeholder="1988"
                            :aria-invalid="invalid('date_of_birth')"
                        />
                    </div>
                </div>
                <p v-if="errors.date_of_birth" id="date_of_birth-error" class="field-error">{{ errors.date_of_birth }}</p>
                <p v-else-if="askYear" id="birth-hint" class="field-hint">Leave the year empty if they don't know it.</p>
            </fieldset>

            <fieldset class="space-y-5">
                <legend class="sr-only">Contact</legend>
                <div>
                    <label for="phone" class="field-label">Phone number</label>
                    <input
                        id="phone"
                        v-model="form.phone"
                        type="tel"
                        inputmode="tel"
                        class="field-input"
                        autocomplete="off"
                        maxlength="30"
                        :aria-invalid="invalid('phone')"
                        :aria-describedby="describedBy('phone') ?? 'phone-hint'"
                    />
                    <p v-if="errors.phone" id="phone-error" class="field-error">{{ errors.phone }}</p>
                    <p v-else id="phone-hint" class="field-hint">Used for the Call, WhatsApp and Text buttons.</p>
                </div>
                <div>
                    <label for="email" class="field-label">Email</label>
                    <input
                        id="email"
                        v-model="form.email"
                        type="email"
                        inputmode="email"
                        class="field-input"
                        autocomplete="off"
                        autocapitalize="off"
                        spellcheck="false"
                        maxlength="120"
                        :aria-invalid="invalid('email')"
                        :aria-describedby="describedBy('email')"
                    />
                    <p v-if="errors.email" id="email-error" class="field-error">{{ errors.email }}</p>
                </div>
            </fieldset>

            <fieldset class="space-y-5">
                <legend class="mb-4 text-name font-bold">Where they live</legend>
                <div>
                    <label for="area" class="field-label">Area</label>
                    <AreaPicker id="area" v-model="form.area_id" v-model:new-name="form.new_area" described-by="area-hint" />
                    <p v-if="form.new_area" id="area-hint" class="field-hint">
                        “{{ form.new_area }}” is added to the list of areas when you save.
                    </p>
                    <p v-else id="area-hint" class="field-hint">
                        Not in the list? Type it and add it there.
                    </p>
                </div>
                <div>
                    <label for="directions" class="field-label">Directions to the house</label>
                    <textarea
                        id="directions"
                        v-model="form.directions"
                        class="field-input min-h-[5.5rem] resize-y"
                        rows="2"
                        maxlength="300"
                        autocapitalize="sentences"
                        placeholder="Behind the Methodist school, blue gate"
                        aria-describedby="directions-hint"
                    ></textarea>
                    <p id="directions-hint" class="field-hint">Landmarks that help a visitor find them.</p>
                </div>
                <div>
                    <label for="digital_address" class="field-label">Ghana Post digital address</label>
                    <input
                        id="digital_address"
                        v-model="form.digital_address"
                        class="field-input uppercase placeholder:normal-case"
                        autocomplete="off"
                        autocapitalize="characters"
                        spellcheck="false"
                        maxlength="20"
                        placeholder="GA-123-4567"
                        :aria-invalid="invalid('digital_address')"
                        :aria-describedby="describedBy('digital_address') ?? 'digital_address-hint'"
                        @blur="tidyDigitalAddress"
                    />
                    <p v-if="errors.digital_address" id="digital_address-error" class="field-error">{{ errors.digital_address }}</p>
                    <p v-else id="digital_address-hint" class="field-hint">From the GhanaPostGPS app, if they have one.</p>
                </div>
            </fieldset>

            <fieldset>
                <legend class="field-label">Family in the church</legend>
                <ul v-if="linkedRelatives.length" class="mb-3 divide-y divide-line rounded-2xl bg-paper px-4 shadow-[inset_0_0_0_1.5px_var(--color-line)]">
                    <li v-for="link in linkedRelatives" :key="link.member_id" class="flex items-center gap-3 py-2.5">
                        <MemberPhoto :member="link.person" :size="40" />
                        <button type="button" class="min-w-0 flex-1 text-left" @click="openPicker(link.person)">
                            <span class="block truncate font-semibold"><PersonName :member="link.person" /></span>
                            <span class="block text-meta text-brand">
                                {{ relativeLabel(link.kind, link.person.gender, options.relatives) }}
                                <span class="sr-only">. Tap to change.</span>
                            </span>
                        </button>
                        <button type="button" class="btn-icon -mr-2 shrink-0 text-ink-soft" @click="removeRelative(link.member_id)">
                            <Icon name="close" class="size-5" />
                            <span class="sr-only">Remove {{ link.person.first_name }}</span>
                        </button>
                    </li>
                </ul>
                <button type="button" class="btn btn-outline" @click="openPicker()">
                    <Icon name="family" class="size-5" />
                    Add a relative
                </button>
                <p class="field-hint">Husband, wife, parents, children, brothers and sisters who are also members.</p>
            </fieldset>

            <fieldset>
                <legend class="field-label">{{ scoped ? 'Your ministries' : 'Ministries' }}</legend>
                <p v-if="!ministries?.length" class="text-ink-soft">No ministries yet. Add them from the Ministries tab.</p>
                <div v-else class="flex flex-wrap gap-2">
                    <button
                        v-for="(g, i) in ministries"
                        :key="g.id"
                        type="button"
                        role="checkbox"
                        class="chip"
                        :aria-checked="form.ministry_ids.includes(g.id)"
                        :aria-invalid="i === 0 && Boolean(errors.ministry_ids)"
                        :aria-describedby="errors.ministry_ids ? 'ministry_ids-error' : undefined"
                        @click="toggleMinistry(g.id)"
                    >
                        <Icon v-if="form.ministry_ids.includes(g.id)" name="check" class="-ml-1 mr-1 size-4" />
                        {{ g.name }}
                    </button>
                </div>
                <p v-if="errors.ministry_ids" id="ministry_ids-error" class="field-error">{{ errors.ministry_ids }}</p>
                <p v-else-if="leavingMyMinistries" class="field-hint font-medium text-umber">
                    Once saved, they're no longer in a ministry you lead, so they'll drop off your phone.
                </p>
                <p v-else-if="scoped" class="field-hint">Their other ministries, if any, stay as they are.</p>
            </fieldset>

            <fieldset v-if="serviceChoices.length" aria-describedby="services-hint">
                <legend class="field-label">Service or church they come to</legend>
                <div class="flex flex-wrap gap-2">
                    <button
                        v-for="s in serviceChoices"
                        :key="s.id"
                        type="button"
                        role="checkbox"
                        class="chip"
                        :aria-checked="form.service_ids.includes(s.id) || throughMinistry(s)"
                        :disabled="throughMinistry(s) && !form.service_ids.includes(s.id)"
                        @click="toggleService(s.id)"
                    >
                        <Icon v-if="form.service_ids.includes(s.id) || throughMinistry(s)" name="check" class="-ml-1 mr-1 size-4" />
                        {{ s.label }}
                    </button>
                </div>
                <p v-if="learnedServices" class="field-hint font-medium text-brand">
                    From attendance, they come to {{ learnedServices }}.
                </p>
                <p id="services-hint" class="field-hint">
                    Not sure? Leave it: the app learns it when they're marked at a service. You can change this any time, and choose more than one.
                </p>
            </fieldset>
        </form>

        <PhotoFramer v-if="framing" :file="framing" @done="framed" @cancel="framing = null" @error="framingFailed" />

        <RelativePicker
            :open="picker.open"
            :person="picker.person"
            :members="allMembers ?? []"
            :kinds="options.relatives"
            :self-id="id"
            :self-name="form.first_name.trim()"
            :exclude="form.relatives.map((l) => l.member_id)"
            @pick="pickRelative"
            @close="picker = { open: false, person: null }"
        />

        <div
            v-if="status === 'ready'"
            class="fixed inset-x-0 bottom-0 z-20 border-t border-line bg-paper/95 px-5 pt-3 pb-[calc(0.75rem+env(safe-area-inset-bottom))] backdrop-blur"
        >
            <button type="submit" form="member-form" class="btn btn-primary mx-auto flex w-full max-w-[37.5rem]" :disabled="saving">
                {{ saving ? 'Saving…' : isNew ? 'Add member' : 'Save changes' }}
            </button>
        </div>
    </main>
</template>

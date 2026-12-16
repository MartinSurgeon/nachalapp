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
import { goBack, todayYmd } from '../util';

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
    date_of_birth: '',
    area_id: null,
    directions: '',
    digital_address: '',
    phone: '',
    email: '',
    ministry_ids: [],
    relatives: [],
});
let initialRelatives = '[]';
// A record from before areas, when this phone hasn't downloaded them yet: the place as it was typed.
const legacyLocation = ref('');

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
            date_of_birth: member.date_of_birth ?? '',
            area_id: member.area_id ?? null,
            directions: member.directions ?? '',
            digital_address: member.digital_address ?? '',
            phone: member.phone ? displayPhone(member.phone, options.value.phone_country_code) : '',
            email: member.email ?? '',
            ministry_ids: [...(member.ministry_ids ?? [])],
            relatives: sortLinks(member.relatives ?? []).map((link) => ({ ...link })),
        });
        initialRelatives = JSON.stringify(form.relatives);
        if (!('area_id' in member) && member.location?.trim()) {
            const typed = member.location.trim();
            const match = [...areas.values()].find((a) => areaKey(a.name) === areaKey(typed));
            if (match) form.area_id = match.id;
            else legacyLocation.value = typed;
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
for (const key of ['first_name', 'last_name', 'gender', 'date_of_birth', 'phone', 'email', 'digital_address']) {
    watch(
        () => form[key],
        () => delete errors[key],
    );
}

function validate() {
    for (const key of Object.keys(errors)) delete errors[key];
    if (!form.first_name.trim()) errors.first_name = 'Enter a first name.';
    if (!form.last_name.trim()) errors.last_name = 'Enter a last name.';
    if (!form.gender) errors.gender = 'Choose a gender.';
    if (form.date_of_birth && form.date_of_birth > today) errors.date_of_birth = 'The date of birth cannot be in the future.';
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
                legacy_location: form.area_id === null ? legacyLocation.value : '',
            },
            {
                photo: newPhoto.value,
                removePhoto: removePhoto.value && !newPhoto.value,
                relativesChanged: JSON.stringify(form.relatives) !== initialRelatives,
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
                <RouterLink v-if="canEditTitles" to="/titles" class="mt-1 inline-flex min-h-11 items-center text-meta font-semibold text-brand underline underline-offset-4">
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

            <div>
                <label for="date_of_birth" class="field-label">Date of birth</label>
                <input
                    id="date_of_birth"
                    v-model="form.date_of_birth"
                    type="date"
                    class="field-input"
                    min="1900-01-01"
                    :max="today"
                    :aria-invalid="invalid('date_of_birth')"
                    :aria-describedby="describedBy('date_of_birth')"
                />
                <p v-if="errors.date_of_birth" id="date_of_birth-error" class="field-error">{{ errors.date_of_birth }}</p>
            </div>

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
                    <AreaPicker id="area" v-model="form.area_id" described-by="area-hint" />
                    <p v-if="legacyLocation && form.area_id === null" id="area-hint" class="field-hint">
                        It said “{{ legacyLocation }}” before. Choose the area it belongs to, or leave it and it's kept.
                    </p>
                    <p v-else id="area-hint" class="field-hint">
                        Used to group people and to text everyone in one area.
                        <RouterLink v-if="canEditTitles" to="/areas" class="font-semibold text-brand underline underline-offset-4">Add or change areas</RouterLink>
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

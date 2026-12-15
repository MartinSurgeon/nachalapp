<script setup>
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import Icon from '../components/Icon.vue';
import MemberPhoto from '../components/MemberPhoto.vue';
import PersonName from '../components/PersonName.vue';
import PhotoViewer from '../components/PhotoViewer.vue';
import Sheet from '../components/Sheet.vue';
import TopBar from '../components/TopBar.vue';
import { can } from '../auth';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { deleteMember } from '../members';
import { useOptions } from '../options';
import { syncState } from '../sync';
import { toast } from '../toast';
import { relativeLabel, sortLinks } from '../relatives';
import { contactLinks, displayPhone } from '../phone';
import { personSummary } from '../attendance-report';
import { pendingPhotoUrl } from '../photos';
import { titleColour, titleOf } from '../title-store';
import { addDays, ageOn, dayAndDate, daysAgo, formatDate, fullName, todayYmd } from '../util';

const props = defineProps({ id: { type: String, required: true } });
const router = useRouter();
const route = useRoute();
const options = useOptions();

// null once we know the person isn't on this device; undefined while loading.
const member = useLiveQuery(
    () => db.members.get(props.id).then((m) => m ?? null),
    () => props.id,
);
const ministries = useLiveQuery(() => db.ministries.orderBy('name').toArray());

const memberMinistries = computed(() =>
    (ministries.value ?? []).filter((g) => member.value?.ministry_ids?.includes(g.id)),
);

// Family in the church, closest first: spouse, parents, children, siblings, then others.
const family = useLiveQuery(
    async () => {
        const m = await db.members.get(props.id);
        const links = sortLinks(m?.relatives ?? []);
        const people = await db.members.bulkGet(links.map((l) => l.member_id));
        return links.map((link, i) => ({ ...link, person: people[i] })).filter((link) => link.person);
    },
    () => props.id,
);

// How they've been coming: last date seen, and services in the last 4 weeks.
const attendance = useLiveQuery(
    async () => {
        const today = todayYmd();
        const recent = await db.gatherings.where('held_on').above(addDays(today, -28)).toArray();
        const theirs = await db.gatherings.where('present_ids').equals(props.id).toArray();
        const all = [...new Map([...recent, ...theirs].map((g) => [g.id, g])).values()];
        return personSummary(props.id, all, today);
    },
    () => props.id,
);

const birthday = computed(() => {
    const dob = member.value?.date_of_birth;
    return dob ? `${formatDate(dob)}, age ${ageOn(dob)}` : null;
});

// One tap to call, WhatsApp or text them. The links open the phone's own apps.
const contact = computed(() => {
    const m = member.value;
    if (!m?.phone && !m?.email) return null;
    const links = contactLinks(m.phone);
    const actions = [];
    if (links) {
        actions.push({ label: 'Call', icon: 'call', href: links.call });
        actions.push({ label: 'WhatsApp', icon: 'whatsapp', href: links.whatsapp, external: true });
        actions.push({ label: 'Text', icon: 'message', href: links.text });
    }
    if (m.email) actions.push({ label: 'Email', icon: 'mail', href: `mailto:${m.email}` });
    return actions;
});
const phoneText = computed(() => displayPhone(member.value?.phone, options.value.phone_country_code));

const canEdit = computed(() => can('edit_members'));

const title = computed(() => titleOf(member.value));

// Tapping the photo opens it big. It's a step in the history, so the phone's back button closes it.
const hasPhoto = computed(() => Boolean(member.value && (pendingPhotoUrl(member.value.id) ?? member.value.photo_url)));
const canOpenPhoto = computed(() => hasPhoto.value || canEdit.value);
const viewingPhoto = computed(() => route.query.photo === '1' && Boolean(member.value));

function openPhoto() {
    router.push({ query: { ...route.query, photo: '1' } });
}

function closePhoto() {
    if (window.history.state?.back) router.back();
    else router.replace({ query: { ...route.query, photo: undefined } });
}
const canManage = computed(() => can('manage'));
const confirming = ref(false);

async function remove() {
    const name = fullName(member.value);
    confirming.value = false;
    router.replace('/members');
    await deleteMember(props.id);
    toast(`${name} deleted`);
}
</script>

<template>
    <main class="page">
        <TopBar fallback="/members">
            <RouterLink v-if="canEdit && member" :to="`/members/${id}/edit`" class="btn btn-quiet">
                <Icon name="edit" class="size-5" />
                Edit
            </RouterLink>
        </TopBar>

        <div v-if="member === null" class="mt-10">
            <p class="text-section">This person isn't in the directory.</p>
            <p class="mt-2 text-ink-soft">They may have been deleted on another device.</p>
            <RouterLink to="/members" class="btn btn-outline mt-6">See all members</RouterLink>
        </div>

        <article v-else-if="member">
            <button
                v-if="canOpenPhoto"
                type="button"
                class="mt-4 block rounded-[2rem] focus-visible:outline-3 focus-visible:outline-offset-4 focus-visible:outline-brand"
                @click="openPhoto"
            >
                <MemberPhoto :member="member" :size="168" />
                <span class="sr-only">{{ hasPhoto ? `Open ${member.first_name}'s photo` : `Add a photo of ${member.first_name}` }}</span>
            </button>
            <MemberPhoto v-else :member="member" :size="168" class="mt-4" />
            <h1 class="mt-6 text-display font-bold tracking-tight"><PersonName :member="member" /></h1>
            <p v-if="title" class="mt-2">
                <span class="title-badge" :class="titleColour(title).badge">{{ title.name }}</span>
            </p>
            <p v-if="member._pending" class="mt-3 flex items-center gap-2 text-meta font-medium text-umber">
                <Icon name="clock" class="size-4 shrink-0" />
                {{ syncState.online ? 'Uploading…' : "Saved on this phone. It uploads when you're back online." }}
            </p>

            <ul v-if="contact?.length" class="mt-6 grid gap-1.5" :style="{ gridTemplateColumns: `repeat(${contact.length}, minmax(0, 1fr))` }" aria-label="Contact">
                <li v-for="action in contact" :key="action.label">
                    <a
                        :href="action.href"
                        :target="action.external ? '_blank' : undefined"
                        :rel="action.external ? 'noopener' : undefined"
                        class="flex min-h-[4.5rem] flex-col items-center justify-center gap-1.5 rounded-2xl bg-paper px-1 text-[0.8125rem] font-semibold text-brand shadow-[inset_0_0_0_1.5px_var(--color-line)] active:bg-brand-soft"
                    >
                        <Icon :name="action.icon" class="size-6" />
                        {{ action.label }}
                        <span class="sr-only">{{ member.first_name }}</span>
                    </a>
                </li>
            </ul>

            <dl class="mt-8 divide-y divide-line border-y border-line">
                <div class="fact">
                    <dt>Phone</dt>
                    <dd :class="!member.phone && 'text-ink-soft'">{{ phoneText || 'Not added' }}</dd>
                </div>
                <div v-if="member.email" class="fact">
                    <dt>Email</dt>
                    <dd class="min-w-0 break-words">{{ member.email }}</dd>
                </div>
                <div class="fact">
                    <dt>Birthday</dt>
                    <dd :class="!birthday && 'text-ink-soft'">{{ birthday ?? 'Not added' }}</dd>
                </div>
                <div class="fact">
                    <dt>Gender</dt>
                    <dd>{{ options.genders[member.gender] ?? member.gender }}</dd>
                </div>
                <div class="fact">
                    <dt>Location</dt>
                    <dd :class="!member.location && 'text-ink-soft'">{{ member.location || 'Not added' }}</dd>
                </div>
                <div class="fact">
                    <dt>Attendance</dt>
                    <dd v-if="attendance?.lastSeen">
                        <RouterLink :to="`/attendance/${attendance.lastSeen.id}`" class="underline decoration-line underline-offset-4">
                            Last came {{ dayAndDate(attendance.lastSeen.held_on) }}
                        </RouterLink>
                        <span class="block text-meta text-ink-soft">
                            {{ daysAgo(attendance.lastSeen.held_on) }}<template v-if="attendance.of">, at {{ attendance.came }} of the last {{ attendance.of }} services</template>
                        </span>
                    </dd>
                    <dd v-else class="text-ink-soft">No attendance recorded yet</dd>
                </div>
                <div class="fact">
                    <dt>Ministries</dt>
                    <dd>
                        <span v-if="!memberMinistries.length" class="text-ink-soft">Not in a ministry yet</span>
                        <span v-else class="flex flex-wrap gap-2">
                            <RouterLink
                                v-for="g in memberMinistries"
                                :key="g.id"
                                :to="{ path: '/members', query: { ministry: g.id } }"
                                class="chip"
                            >
                                {{ g.name }}
                            </RouterLink>
                        </span>
                    </dd>
                </div>
            </dl>

            <section class="mt-10" aria-labelledby="family-heading">
                <h2 id="family-heading" class="text-section font-bold">Family in the church</h2>
                <ul v-if="family?.length" class="mt-2 divide-y divide-line">
                    <li v-for="link in family" :key="link.member_id">
                        <RouterLink :to="`/members/${link.member_id}`" class="flex items-center gap-4 py-3 active:bg-brand-soft/60">
                            <MemberPhoto :member="link.person" :size="48" />
                            <span class="min-w-0 flex-1">
                                <span class="block text-meta font-semibold text-brand">{{ relativeLabel(link.kind, link.person.gender, options.relatives) }}</span>
                                <span class="block truncate text-name font-semibold"><PersonName :member="link.person" /></span>
                            </span>
                            <Icon name="chevron" class="size-5 shrink-0 text-ink-soft" />
                        </RouterLink>
                    </li>
                </ul>
                <p v-else-if="family" class="mt-2 text-ink-soft">
                    No relatives linked yet.
                    <RouterLink v-if="canEdit" :to="`/members/${id}/edit`" class="font-semibold text-brand underline underline-offset-4">Add family</RouterLink>
                </p>
            </section>

            <button v-if="canManage" type="button" class="btn btn-danger-quiet mt-8 -ml-3" @click="confirming = true">
                <Icon name="trash" class="size-5" />
                Delete member
            </button>
        </article>

        <PhotoViewer v-if="viewingPhoto" :member="member" @close="closePhoto" />

        <Sheet :open="confirming" :title="`Delete ${member ? fullName(member) : 'member'}?`" @close="confirming = false">
            <p class="mt-2 text-ink-soft">This removes them from the directory on every phone, along with their family links.</p>
            <div class="mt-6 grid gap-3">
                <button type="button" class="btn btn-danger" @click="remove">Delete member</button>
                <button type="button" class="btn btn-outline" @click="confirming = false">Keep {{ member?.first_name }}</button>
            </div>
        </Sheet>
    </main>
</template>

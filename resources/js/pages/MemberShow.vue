<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import ArchiveSheet from '../components/ArchiveSheet.vue';
import FollowUps from '../components/FollowUps.vue';
import Icon from '../components/Icon.vue';
import NoteSheet from '../components/NoteSheet.vue';
import MemberPhoto from '../components/MemberPhoto.vue';
import PersonName from '../components/PersonName.vue';
import PhotoViewer from '../components/PhotoViewer.vue';
import Sheet from '../components/Sheet.vue';
import TopBar from '../components/TopBar.vue';
import { auth, can } from '../auth';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { deleteMember, restoreMember } from '../members';
import { deleteNote } from '../notes';
import { useOptions } from '../options';
import { syncState } from '../sync';
import { toast } from '../toast';
import { relativeLabel, sortLinks } from '../relatives';
import { contactLinks, displayPhone } from '../phone';
import { personSummary } from '../attendance-report';
import { hasParts, servicesOf, usualServices } from '../services';
import { pendingPhotoUrl } from '../photos';
import { titleColour, titleOf } from '../title-store';
import { placeOf } from '../area-store';
import { addDays, ageOn, dayAndDate, daysAgo, formatBirth, formatDate, fullName, joinList, localYmd, todayYmd } from '../util';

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

// How they've been coming: last date seen, and days of their own services in the last 4 weeks.
const attendance = useLiveQuery(
    async () => {
        const today = todayYmd();
        const recent = await db.gatherings.where('held_on').above(addDays(today, -28)).toArray();
        const theirs = await db.gatherings.where('present_ids').equals(props.id).toArray();
        const all = [...new Map([...recent, ...theirs].map((g) => [g.id, g])).values()];
        const [self, services] = await Promise.all([db.members.get(props.id), db.services.toArray()]);
        // Where they usually come: from the lists they were marked on.
        return { ...personSummary(props.id, all, today, self ?? null, services), usual: usualServices(theirs, services) };
    },
    () => props.id,
);

// The services and churches they're on the list of: chosen for them, or learned from where
// they were marked (open ones, which list everyone, left out).
const allServices = useLiveQuery(() => db.services.toArray());
// Only services someone can be on the list of: not open to everyone, and not a church with parts.
const hasOwnableServices = computed(() => (allServices.value ?? []).some((s) => !s.open && !hasParts(s, allServices.value)));
const memberServices = computed(() =>
    member.value && allServices.value ? servicesOf(member.value, allServices.value, attendance.value?.usual) : [],
);
const servicesNote = computed(() => {
    const list = memberServices.value;
    if (!list.length) return "It's learned when they're marked at a service.";
    const learned = list.filter((s) => !s.chosen).map((s) => s.label);
    if (!learned.length) return '';
    if (learned.length === list.length) return 'Learned from where they were marked.';
    return `${joinList(learned)}: learned from where they were marked.`;
});

const place = computed(() => placeOf(member.value));

// Copied for the GhanaPostGPS app, which finds the house from it.
async function copyDigitalAddress() {
    try {
        await navigator.clipboard.writeText(member.value.digital_address);
        toast('Digital address copied. Paste it into the GhanaPostGPS app to find the house.', { timeout: 5000 });
    } catch {
        toast("Couldn't copy it. Press and hold the address to copy it yourself.", { tone: 'error' });
    }
}

// Who added them and who last changed their details, so you know whom to ask about a mistake.
const history = computed(() => {
    const m = member.value;
    if (!m?.created_at) return [];
    const on = (iso) => formatDate(localYmd(iso));
    // Added on this phone and not uploaded yet: the server hasn't recorded it, but we know who did.
    const addedBy = m.added_by_name ?? (m._pending && !('edited_at' in m) ? auth.user?.name : null);
    const lines = [addedBy ? `Added by ${addedBy} on ${on(m.created_at)}` : `Added on ${on(m.created_at)}`];
    const changedLater = m.edited_at && new Date(m.edited_at) - new Date(m.created_at) > 60_000;
    if (changedLater && m.changed_by_name) lines.push(`Last changed by ${m.changed_by_name} on ${on(m.edited_at)}`);
    return lines;
});

const birthday = computed(() => {
    const dob = member.value?.date_of_birth;
    if (!dob) return null;
    // Without the year, there's no age to show.
    const age = ageOn(dob);
    return age === null ? formatBirth(dob) : `${formatBirth(dob)}, age ${age}`;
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
const canArchive = computed(() => can('archive_members'));
const confirming = ref(false);

// Archiving: off the lists, but kept. The reason and who did it show at the top.
const archiving = ref(false);
const archiveReasons = computed(() => options.value.archive_reasons ?? {});
const archivedLine = computed(() => {
    const m = member.value;
    if (!m?.archived_at) return '';
    const when = dayAndDate(m.archived_at.slice(0, 10));
    return `Archived on ${when}${m.archived_by_name ? ` by ${m.archived_by_name}` : ''}`;
});

async function bringBack() {
    await restoreMember(member.value);
    toast(`${fullName(member.value)} is back on the lists`);
}

// Follow-up notes. ?note=new opens a new one (from the press-and-hold menu or Not seen lately).
const editingNote = ref(null);
const writingNote = ref(false);
const removingNote = ref(null);

watch(
    () => [route.query.note, member.value?.id],
    ([note, id]) => {
        if (note === 'new' && id) {
            editingNote.value = null;
            writingNote.value = true;
            router.replace({ query: { ...route.query, note: undefined } });
        }
    },
    { immediate: true },
);

function writeNote() {
    editingNote.value = null;
    writingNote.value = true;
}

function editNote(note) {
    editingNote.value = note;
    writingNote.value = true;
}

async function confirmRemoveNote() {
    const note = removingNote.value;
    removingNote.value = null;
    await deleteNote(note);
    toast('Note removed');
}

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
            <div v-if="member.archived_at" class="mt-4 rounded-2xl bg-marigold-soft px-4 py-3.5 text-umber" role="note">
                <p class="flex items-center gap-2 font-bold">
                    <Icon name="archive" class="size-5 shrink-0" />
                    {{ archiveReasons[member.archive_reason] ?? 'Archived' }}
                </p>
                <p class="mt-1 text-meta">{{ archivedLine }}. They're off the lists, attendance and texts.</p>
                <p v-if="member.archive_note" class="mt-2 break-words whitespace-pre-line">{{ member.archive_note }}</p>
                <button v-if="canArchive" type="button" class="btn btn-outline mt-3 w-full" @click="bringBack">
                    <Icon name="restore" class="size-5" />
                    Bring {{ member.first_name }} back
                </button>
            </div>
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
                    <dt>Area</dt>
                    <dd :class="!place && 'text-ink-soft'">{{ place || 'Not added' }}</dd>
                </div>
                <div v-if="member.directions" class="fact">
                    <dt>Directions</dt>
                    <dd class="min-w-0 break-words whitespace-pre-line">{{ member.directions }}</dd>
                </div>
                <div v-if="member.digital_address" class="fact">
                    <dt>Digital address</dt>
                    <dd class="flex min-w-0 flex-wrap items-center justify-between gap-x-3">
                        <span class="font-semibold tracking-wide select-all">{{ member.digital_address }}</span>
                        <button type="button" class="btn btn-quiet -my-2.5 -mr-3 min-h-11 px-3" @click="copyDigitalAddress">
                            <Icon name="copy" class="size-5" />
                            Copy
                            <span class="sr-only">the digital address</span>
                        </button>
                    </dd>
                </div>
                <div class="fact">
                    <dt>Attendance</dt>
                    <dd v-if="attendance?.lastSeen">
                        <!-- The whole value opens that day's list, like a row in Settings. -->
                        <RouterLink
                            :to="`/attendance/${attendance.lastSeen.id}`"
                            class="-mx-2 -my-1.5 flex min-h-11 items-center gap-2 rounded-xl px-2 py-1.5 active:bg-brand-soft/60"
                        >
                            <span class="min-w-0 flex-1">
                                <span class="block">Last came {{ dayAndDate(attendance.lastSeen.held_on) }}</span>
                                <span class="block text-meta text-ink-soft">
                                    {{ daysAgo(attendance.lastSeen.held_on) }}<template v-if="attendance.of">, came on {{ attendance.came }} of the last {{ attendance.of }} service days</template>
                                </span>
                            </span>
                            <Icon name="chevron" class="size-5 shrink-0 text-ink-soft" />
                        </RouterLink>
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
                <div v-if="hasOwnableServices" class="fact">
                    <dt>Services and churches</dt>
                    <dd>
                        <span v-if="!memberServices.length" class="text-ink-soft">Not known yet</span>
                        <span v-else class="flex flex-wrap gap-2">
                            <span
                                v-for="s in memberServices"
                                :key="s.id"
                                class="inline-flex max-w-full items-center rounded-xl bg-brand-soft/60 px-3 py-1.5 text-meta leading-snug font-medium text-ink break-words"
                            >{{ s.label }}</span>
                        </span>
                        <span v-if="servicesNote" class="mt-1.5 block text-meta text-ink-soft">{{ servicesNote }}</span>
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
                <template v-else-if="family">
                    <p class="mt-2 text-ink-soft">No relatives linked yet.</p>
                    <RouterLink v-if="canEdit" :to="`/members/${id}/edit`" class="btn btn-outline mt-3">
                        <Icon name="family" class="size-5" />
                        Add family
                    </RouterLink>
                </template>
            </section>

            <FollowUps :member="member" @write="writeNote" @edit="editNote" @remove="removingNote = $event" />

            <p v-if="history.length" class="mt-10 text-meta text-ink-soft">
                <span v-for="line in history" :key="line" class="block">{{ line }}.</span>
            </p>

            <div class="mt-8 flex flex-col items-start gap-1">
                <button v-if="canArchive && !member.archived_at" type="button" class="btn btn-quiet -ml-3 text-umber" @click="archiving = true">
                    <Icon name="archive" class="size-5" />
                    Archive {{ member.first_name }}
                </button>
                <button v-if="canManage" type="button" class="btn btn-danger-quiet -ml-3" @click="confirming = true">
                    <Icon name="trash" class="size-5" />
                    Delete member
                </button>
            </div>
        </article>

        <ArchiveSheet :open="archiving" :member="member" @close="archiving = false" />
        <NoteSheet :open="writingNote" :member="member" :note="editingNote" @close="writingNote = false" />
        <Sheet :open="Boolean(removingNote)" title="Remove this note?" @close="removingNote = null">
            <p class="mt-2 text-ink-soft">{{ removingNote?.author_name || 'Someone' }} wrote it. It goes from every phone.</p>
            <div class="mt-6 grid gap-3">
                <button type="button" class="btn btn-danger" @click="confirmRemoveNote">Remove note</button>
                <button type="button" class="btn btn-outline" @click="removingNote = null">Keep it</button>
            </div>
        </Sheet>

        <PhotoViewer v-if="viewingPhoto" :member="member" @close="closePhoto" />

        <Sheet :open="confirming" :title="`Delete ${member ? fullName(member) : 'member'}?`" @close="confirming = false">
            <p class="mt-2 text-ink-soft">
                This removes them from the directory on every phone, along with their family links and notes.
                <template v-if="canArchive && !member?.archived_at">If they've stopped coming or moved away, archive them instead: nothing is lost.</template>
            </p>
            <div class="mt-6 grid gap-3">
                <button type="button" class="btn btn-danger" @click="remove">Delete member</button>
                <button type="button" class="btn btn-outline" @click="confirming = false">Keep {{ member?.first_name }}</button>
            </div>
        </Sheet>
    </main>
</template>

<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import Icon from '../components/Icon.vue';
import MemberPhoto from '../components/MemberPhoto.vue';
import PersonName from '../components/PersonName.vue';
import Sheet from '../components/Sheet.vue';
import TopBar from '../components/TopBar.vue';
import { errorMessage, isNetworkError } from '../api';
import { notSeenLately } from '../attendance-report';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { activeMembers } from '../members';
import { formatBalance, insertName, loadBalance, loadMessages, sendMessage, statusLine } from '../messages';
import { useOptions } from '../options';
import { NAME, forPerson, plan } from '../sms';
import { syncState } from '../sync';
import { toast } from '../toast';
import { byName, fullName, todayYmd, uuid } from '../util';
import { placeOf } from '../area-store';

/*
  Write a text and choose who gets it. The people come from this phone's copy of
  the directory; sending needs a connection. The draft is kept on the phone until
  it's sent.
*/
const route = useRoute();
const router = useRouter();
const options = useOptions();

const members = useLiveQuery(() => activeMembers());
const ministries = useLiveQuery(() => db.ministries.toArray());
const gatherings = useLiveQuery(() => db.gatherings.toArray());
const services = useLiveQuery(() => db.services.toArray());

// From the server: whether texts can be sent, the sender ID and the credit left.
const sms = ref(null);
const balance = ref(null);
const infoError = ref('');

onMounted(async () => {
    try {
        sms.value = (await loadMessages()).sms;
        balance.value = (await loadBalance()).balance;
    } catch (e) {
        infoError.value = isNetworkError(e) ? '' : errorMessage(e);
    }
});

// Who gets it

const notSeen = computed(() =>
    notSeenLately(members.value ?? [], gatherings.value ?? [], options.value.missing_after_weeks ?? 3, todayYmd(), services.value ?? []).map((i) => i.member),
);

const audience = reactive({ kind: 'everyone', ministryId: null, location: '', picked: [] });

// Links elsewhere in the app open this page with the people already chosen: ?to=ministry:3, area:Madina, not-seen, people:id,id
const to = String(route.query.to ?? '');
if (to.startsWith('ministry:')) Object.assign(audience, { kind: 'ministry', ministryId: Number(to.slice(9)) });
else if (to.startsWith('area:')) Object.assign(audience, { kind: 'area', location: to.slice(5) });
else if (to === 'not-seen') audience.kind = 'not-seen';
else if (to.startsWith('people:')) Object.assign(audience, { kind: 'pick', picked: to.slice(7).split(',').filter(Boolean) });

const sortedMinistries = computed(() => [...(ministries.value ?? [])].sort((a, b) => a.name.localeCompare(b.name)));
const ministryName = computed(() => sortedMinistries.value.find((m) => m.id === audience.ministryId)?.name ?? '');

const areas = computed(() => {
    const counts = new Map();
    for (const m of members.value ?? []) {
        const place = placeOf(m);
        if (place) counts.set(place, (counts.get(place) ?? 0) + 1);
    }
    return [...counts].map(([name, count]) => ({ name, count })).sort((a, b) => b.count - a.count || a.name.localeCompare(b.name));
});

const chosen = computed(() => {
    const all = members.value ?? [];
    switch (audience.kind) {
        case 'ministry':
            return all.filter((m) => m.ministry_ids?.includes(audience.ministryId));
        case 'area':
            return all.filter((m) => placeOf(m) === audience.location);
        case 'not-seen':
            return notSeen.value;
        case 'pick': {
            const ids = new Set(audience.picked);
            return all.filter((m) => ids.has(m.id));
        }
        default:
            return all;
    }
});

// Kept with the sent message, so the list of sent texts says who each one went to.
const audienceLabel = computed(() => {
    switch (audience.kind) {
        case 'ministry':
            return ministryName.value || 'A ministry';
        case 'area':
            return audience.location;
        case 'not-seen':
            return 'Not seen lately';
        case 'pick': {
            const names = [...chosen.value].sort(byName).map(fullName);
            return names.length <= 3 ? names.join(', ') : `${names.length} people chosen`;
        }
        default:
            return 'Everyone';
    }
});

const count = (n) => (n === 1 ? '1 person' : `${n} people`);

const audienceOptions = computed(() => {
    const all = members.value ?? [];
    return [
        { kind: 'everyone', label: 'Everyone', detail: count(all.length) },
        { kind: 'ministry', label: 'A ministry', detail: audience.kind === 'ministry' && ministryName.value ? ministryName.value : 'Choose' },
        { kind: 'area', label: 'An area', detail: audience.kind === 'area' && audience.location ? audience.location : 'Choose' },
        { kind: 'not-seen', label: 'Not seen lately', detail: count(notSeen.value.length) },
        { kind: 'pick', label: 'Choose people', detail: audience.kind === 'pick' && audience.picked.length ? `${audience.picked.length} chosen` : 'Choose' },
    ];
});

const sheet = ref(''); // ministry, area, pick

function choose(kind) {
    if (kind === 'ministry' || kind === 'area' || kind === 'pick') {
        picking.value = audience.kind === 'pick' ? [...audience.picked] : [];
        pickQuery.value = '';
        sheet.value = kind;
        return;
    }
    audience.kind = kind;
}

function chooseMinistry(id) {
    Object.assign(audience, { kind: 'ministry', ministryId: id });
    sheet.value = '';
}

function chooseArea(name) {
    Object.assign(audience, { kind: 'area', location: name });
    sheet.value = '';
}

// Choosing people one by one
const picking = ref([]);
const pickQuery = ref('');
const normalize = (text) => (text ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
const pickList = computed(() => {
    const q = normalize(pickQuery.value.trim());
    return [...(members.value ?? [])]
        .filter((m) => !q || normalize(`${m.first_name} ${m.last_name} ${placeOf(m)}`).includes(q))
        .sort(byName);
});

function togglePick(member) {
    picking.value = picking.value.includes(member.id) ? picking.value.filter((id) => id !== member.id) : [...picking.value, member.id];
}

function donePicking() {
    if (picking.value.length) Object.assign(audience, { kind: 'pick', picked: [...picking.value] });
    sheet.value = '';
}

// The message

const DRAFT_KEY = 'nachal.textDraft';
const body = ref(localStorage.getItem(DRAFT_KEY) ?? '');
watch(body, (text) => (text ? localStorage.setItem(DRAFT_KEY, text) : localStorage.removeItem(DRAFT_KEY)));

// "Text them all" on Not seen lately starts with the welcome-back message,
// unless a draft is already waiting. It follows the server's wording once the
// options arrive, until it's changed here.
if (route.query.template === 'missed' && !body.value) {
    body.value = options.value.missed_text;
    const stop = watch(
        () => options.value.missed_text,
        (text, before) => {
            if (body.value === before) body.value = text;
            stop();
        },
    );
}

const box = ref(null);
function addName() {
    body.value = insertName(box.value, body.value, NAME);
}

const result = computed(() => plan(body.value, chosen.value));
const maxParts = computed(() => sms.value?.max_parts ?? 6);
const tooLong = computed(() => result.value.mostParts > maxParts.value);

const counter = computed(() => {
    const { longest, mostParts, text } = result.value;
    if (!text) return '';
    return `${longest.length} of ${longest.perPart * Math.max(1, longest.parts)} characters, ${mostParts === 1 ? '1 text' : `${mostParts} texts`} per person`;
});

const shared = computed(() => chosen.value.length - result.value.noPhone - result.value.people.length);

const preview = computed(() => {
    const first = [...result.value.people].sort((a, b) => byName(a.member, b.member))[0];
    if (!first || !result.value.text) return null;
    return { name: fullName(first.member), text: forPerson(result.value.text, first.name) };
});

// Sending

// Made once per message. Sending again after a dropped connection reuses it, so
// nobody is texted twice; changing the message or the people makes a new one.
const messageId = ref(uuid());
const attempted = ref(false);
watch([() => result.value.text, () => audienceLabel.value, () => result.value.people.length], () => {
    if (attempted.value) {
        messageId.value = uuid();
        attempted.value = false;
    }
});

const confirming = ref(false);
const sending = ref(false);
const sendError = ref('');

const blocked = computed(() => {
    if (!syncState.online) return "You're offline. The message is kept on this phone; send it once you're connected.";
    if (sms.value && !sms.value.configured) return "Text messages aren't set up yet. An administrator needs to add the SMSOnlineGH API key on the server.";
    return '';
});

const ready = computed(
    () => Boolean(sms.value?.configured) && syncState.online && Boolean(result.value.text) && result.value.people.length > 0 && !tooLong.value,
);

const sendLabel = computed(() => (result.value.people.length ? `Send to ${count(result.value.people.length)}` : 'Send'));
const credit = computed(() => (result.value.texts === 1 ? '1 text' : `${result.value.texts} texts`));

async function send() {
    sending.value = true;
    sendError.value = '';
    attempted.value = true;
    try {
        const message = await sendMessage(messageId.value, {
            body: result.value.text,
            member_ids: result.value.people.map((p) => p.member.id),
            audience: audienceLabel.value,
        });
        body.value = '';
        confirming.value = false;
        toast(message.status === 'failed' ? 'The text was not sent.' : `${statusLine(message)}.`);
        router.replace(`/messages/${message.id}`);
    } catch (e) {
        sendError.value = isNetworkError(e)
            ? "The connection dropped while sending, so it may have gone out. Tap Send again: nobody gets it twice."
            : errorMessage(e, "The text wasn't sent because of a server problem. Try again in a moment.");
    } finally {
        sending.value = false;
    }
}
</script>

<template>
    <main class="page pb-10">
        <TopBar fallback="/messages" />
        <h1 class="mt-2 text-title font-bold tracking-tight">Write a message</h1>

        <template v-if="members !== undefined">
            <section class="mt-6" aria-labelledby="to-heading">
                <h2 id="to-heading" class="text-section font-bold">Who gets it</h2>
                <div class="mt-3 grid gap-2" role="radiogroup" aria-labelledby="to-heading">
                    <button
                        v-for="option in audienceOptions"
                        :key="option.kind"
                        type="button"
                        role="radio"
                        :aria-checked="audience.kind === option.kind"
                        class="option justify-between gap-3 aria-checked:bg-brand aria-checked:text-on-brand aria-checked:shadow-none"
                        @click="choose(option.kind)"
                    >
                        <span>{{ option.label }}</span>
                        <span class="min-w-0 truncate text-meta font-medium opacity-80">{{ option.detail }}</span>
                    </button>
                </div>
                <p class="mt-3" aria-live="polite">
                    <span class="font-semibold">{{ result.people.length ? `${count(result.people.length)} will get it.` : 'No one with a phone number is chosen yet.' }}</span>
                    <span v-if="result.noPhone" class="text-ink-soft"> {{ result.noPhone === 1 ? '1 more has' : `${result.noPhone} more have` }} no phone number.</span>
                    <span v-if="shared > 0" class="text-ink-soft"> {{ shared === 1 ? '1 shares a phone' : `${shared} share phones` }} with someone else here, so that phone gets one text.</span>
                </p>
            </section>

            <section class="mt-8">
                <label for="message-body" class="text-section font-bold">Message</label>
                <textarea
                    id="message-body"
                    ref="box"
                    v-model="body"
                    rows="5"
                    maxlength="1000"
                    class="field-input mt-3 min-h-36 py-3"
                    placeholder="Choir practice moves to 5pm on Saturday."
                    :aria-invalid="tooLong"
                    aria-describedby="message-count"
                />
                <div class="mt-2 flex items-start justify-between gap-3">
                    <button type="button" class="chip shrink-0 gap-1.5 px-3.5 text-[0.9375rem]" @click="addName">
                        <Icon name="plus" class="size-4" />
                        First name
                    </button>
                    <p id="message-count" class="pt-2 text-right text-meta" :class="tooLong ? 'font-medium text-danger' : 'text-ink-soft'" aria-live="polite">
                        {{ counter }}
                    </p>
                </div>
                <p v-if="body.includes(NAME)" class="field-hint">{name} becomes each person's own first name.</p>
                <p v-if="tooLong" class="field-error">Too long to send. Keep it to {{ maxParts }} texts per person.</p>
                <p v-if="result.unicode && result.text" class="field-hint">
                    Letters like ɛ and ɔ, or emoji, in the message or in a name make each text hold 70 characters instead of 160.
                </p>
            </section>

            <section v-if="preview" class="mt-8" aria-labelledby="preview-heading">
                <h2 id="preview-heading" class="text-section font-bold">What {{ preview.name }} gets</h2>
                <p v-if="sms" class="mt-0.5 text-meta text-ink-soft">From {{ sms.sender }}</p>
                <p class="bubble mt-3">{{ preview.text }}</p>
            </section>

            <section class="mt-8">
                <p v-if="blocked" class="mb-4 rounded-xl bg-marigold-soft px-4 py-3 text-umber">{{ blocked }}</p>
                <p v-else-if="sms?.test" class="mb-4 rounded-xl bg-marigold-soft px-4 py-3 text-umber">Test mode: nobody receives texts yet.</p>
                <p v-if="infoError" class="mb-4 text-danger">{{ infoError }}</p>
                <button type="button" class="btn btn-primary w-full" :disabled="!ready" @click="confirming = true">
                    <Icon name="message" class="size-5" />
                    {{ sendLabel }}
                </button>
                <p v-if="result.people.length && result.text" class="mt-2 text-center text-meta text-ink-soft">
                    Uses about {{ credit }} of credit<template v-if="balance">, out of {{ formatBalance(balance) }}</template>.
                </p>
            </section>
        </template>

        <!-- Pick a ministry -->
        <Sheet :open="sheet === 'ministry'" title="Which ministry?" @close="sheet = ''">
            <p v-if="!sortedMinistries.length" class="mt-3 text-ink-soft">No ministries yet.</p>
            <div class="mt-4 grid max-h-[60vh] gap-2 overflow-y-auto">
                <button
                    v-for="m in sortedMinistries"
                    :key="m.id"
                    type="button"
                    class="option justify-between gap-3"
                    @click="chooseMinistry(m.id)"
                >
                    <span>{{ m.name }}</span>
                    <span class="text-meta font-medium text-ink-soft">{{ count((members ?? []).filter((p) => p.ministry_ids?.includes(m.id)).length) }}</span>
                </button>
            </div>
        </Sheet>

        <!-- Pick an area -->
        <Sheet :open="sheet === 'area'" title="Which area?" @close="sheet = ''">
            <p v-if="!areas.length" class="mt-3 text-ink-soft">No one has an area yet. Choose one on each person's page, under Edit.</p>
            <div class="mt-4 grid max-h-[60vh] gap-2 overflow-y-auto">
                <button v-for="a in areas" :key="a.name" type="button" class="option justify-between gap-3" @click="chooseArea(a.name)">
                    <span class="min-w-0 truncate">{{ a.name }}</span>
                    <span class="shrink-0 text-meta font-medium text-ink-soft">{{ count(a.count) }}</span>
                </button>
            </div>
        </Sheet>

        <!-- Pick people -->
        <Sheet :open="sheet === 'pick'" title="Choose people" @close="sheet = ''">
            <label class="relative mt-4 block">
                <span class="sr-only">Find a person</span>
                <Icon name="search" class="pointer-events-none absolute top-1/2 left-4 size-5 -translate-y-1/2 text-ink-soft" />
                <input v-model="pickQuery" type="search" class="field-input pl-11" placeholder="Find a person" autocomplete="off" />
            </label>
            <ul class="mt-2 max-h-[50vh] overflow-y-auto">
                <li v-for="m in pickList" :key="m.id">
                    <button
                        type="button"
                        role="checkbox"
                        :aria-checked="picking.includes(m.id)"
                        :disabled="!m.phone"
                        class="flex w-full items-center gap-3 rounded-2xl px-2 py-2 text-left aria-checked:bg-brand-soft disabled:opacity-60"
                        @click="togglePick(m)"
                    >
                        <MemberPhoto :member="m" :size="40" />
                        <span class="min-w-0 flex-1">
                            <span class="block truncate font-semibold"><PersonName :member="m" /></span>
                            <span class="block truncate text-meta text-ink-soft">{{ m.phone ? placeOf(m) : 'No phone number' }}</span>
                        </span>
                        <span
                            class="grid size-8 shrink-0 place-items-center rounded-full"
                            :class="picking.includes(m.id) ? 'bg-brand text-on-brand' : 'text-transparent shadow-[inset_0_0_0_2px_var(--color-line)]'"
                            aria-hidden="true"
                        >
                            <Icon name="check" class="size-4" />
                        </span>
                    </button>
                </li>
            </ul>
            <button type="button" class="btn btn-primary mt-4 w-full" @click="donePicking">
                {{ picking.length ? `Done, ${picking.length} chosen` : 'Done' }}
            </button>
        </Sheet>

        <!-- Check before sending -->
        <Sheet :open="confirming" :title="`Send to ${count(result.people.length)}?`" @close="confirming = false">
            <p class="mt-2 text-ink-soft">
                They'll get it from {{ sms?.sender }} within a few minutes. This uses about {{ credit }} of credit, and a sent text can't be taken back.
            </p>
            <p v-if="sendError" role="alert" class="mt-4 font-medium text-danger">{{ sendError }}</p>
            <div class="mt-6 grid gap-3">
                <button type="button" class="btn btn-primary" :disabled="sending || !ready" @click="send">
                    {{ sending ? 'Sending…' : sendError ? 'Send again' : 'Send now' }}
                </button>
                <button type="button" class="btn btn-outline" :disabled="sending" @click="confirming = false">Keep editing</button>
            </div>
        </Sheet>
    </main>
</template>

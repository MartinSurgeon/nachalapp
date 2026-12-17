<script setup>
import { computed, onMounted, ref } from 'vue';
import Icon from '../components/Icon.vue';
import MessageText from '../components/MessageText.vue';
import Sheet from '../components/Sheet.vue';
import TopBar from '../components/TopBar.vue';
import { errorMessage, isNetworkError } from '../api';
import { can } from '../auth';
import { formatBalance, insertName, loadBalance, loadMessages, saveBirthday, statusLine } from '../messages';
import { NAME, forPerson, measure, tidy } from '../sms';
import { toast } from '../toast';

/*
  Text messages: what's been sent, the birthday texts, and a way to write a new one.
  Everything here needs a connection; texts go from the church's SMSOnlineGH account.
*/
const data = ref(null);
const loadError = ref('');
const balance = ref(null);
const balanceError = ref('');

async function load() {
    loadError.value = '';
    try {
        data.value = await loadMessages();
    } catch (e) {
        loadError.value = isNetworkError(e)
            ? 'Connect to the internet to send texts and see what was sent.'
            : errorMessage(e, "The messages didn't load. Try again in a moment.");
        return;
    }
    try {
        const result = await loadBalance();
        balance.value = result.balance;
        balanceError.value = result.error ?? '';
    } catch {
        // The balance is only a guide; the page works without it.
    }
}
onMounted(load);

const isAdmin = computed(() => can('manage'));
const sms = computed(() => data.value?.sms ?? null);
const birthday = computed(() => data.value?.birthday ?? null);

function clock(hhmm = '07:00') {
    const [h, m] = hhmm.split(':').map(Number);
    return `${h % 12 || 12}:${String(m).padStart(2, '0')} ${h < 12 ? 'am' : 'pm'}`;
}

function shortDate(iso) {
    const date = new Date(iso);
    const today = new Date();
    if (date.toDateString() === today.toDateString()) {
        return `today, ${date.toLocaleTimeString('en-GB', { hour: 'numeric', minute: '2-digit' })}`;
    }
    return date.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', ...(date.getFullYear() === today.getFullYear() ? {} : { year: 'numeric' }) });
}

const oneLine = (body) => body.split(NAME).join('[first name]').replace(/\s+/g, ' ');

// Birthday texts (administrators change them)

const savingBirthday = ref(false);
const birthdayError = ref('');

async function toggleBirthday() {
    savingBirthday.value = true;
    birthdayError.value = '';
    const enabled = !birthday.value.enabled;
    try {
        data.value.birthday = await saveBirthday({ enabled, text: birthday.value.text });
        toast(enabled ? `Birthday texts are on. The next ones go at ${clock(birthday.value.time)}.` : 'Birthday texts are off.');
    } catch (e) {
        birthdayError.value = errorMessage(e, "That didn't save. Try again in a moment.");
    } finally {
        savingBirthday.value = false;
    }
}

const editing = ref(false);
const draft = ref('');
const draftError = ref('');
const draftBox = ref(null);

function editBirthday() {
    draft.value = birthday.value.text;
    draftError.value = '';
    editing.value = true;
}

const draftCount = computed(() => {
    const m = measure(forPerson(tidy(draft.value), 'Abena'));
    if (!m.length) return '';
    return `${m.length} of ${m.perPart * Math.max(1, m.parts)} characters, ${m.parts === 1 ? '1 text' : `${m.parts} texts`} per person`;
});

function addNameToDraft() {
    draft.value = insertName(draftBox.value, draft.value, NAME);
}

async function saveDraft() {
    draftError.value = '';
    if (!tidy(draft.value)) {
        draftError.value = 'Write the birthday message.';
        return;
    }
    savingBirthday.value = true;
    try {
        data.value.birthday = await saveBirthday({ enabled: birthday.value.enabled, text: draft.value });
        editing.value = false;
        toast('Birthday message saved.');
    } catch (e) {
        draftError.value = errorMessage(e, "That didn't save. Try again in a moment.");
    } finally {
        savingBirthday.value = false;
    }
}
</script>

<template>
    <main class="page">
        <TopBar fallback="/settings" />
        <h1 class="mt-2 text-title font-bold tracking-tight">Text messages</h1>

        <div v-if="loadError" class="mt-6 rounded-xl bg-marigold-soft px-4 py-3 text-umber">
            <p>{{ loadError }}</p>
            <button type="button" class="btn btn-quiet mt-1 -ml-3 text-umber" @click="load">Try again</button>
        </div>

        <p v-else-if="!data" class="mt-6 text-ink-soft">Loading…</p>

        <template v-else>
            <p class="mt-2 text-ink-soft">
                Texts reach people's phones from <span class="font-semibold text-ink">{{ sms.sender }}</span>.
                <template v-if="balance">Credit left: <span class="font-semibold text-ink">{{ formatBalance(balance) }}</span>.</template>
            </p>
            <p v-if="balanceError && isAdmin" class="mt-1 text-meta text-ink-soft">The credit couldn't be checked: {{ balanceError }}</p>

            <p v-if="!sms.configured" role="alert" class="mt-5 rounded-xl bg-danger-soft px-4 py-3 text-danger">
                Text messages aren't set up yet. An administrator needs to add the SMSOnlineGH API key on the server.
            </p>
            <p v-else-if="sms.test" class="mt-5 rounded-xl bg-marigold-soft px-4 py-3 text-umber">
                Test mode: texts are written to the server's log and nobody receives them.
                <template v-if="isAdmin">To send for real, set NACHAL_SMS_DRIVER=smsonlinegh on the server.</template>
            </p>

            <RouterLink v-if="sms.configured" to="/messages/new" class="btn btn-primary mt-6 w-full">
                <Icon name="message" class="size-5" />
                Write a message
            </RouterLink>

            <section class="mt-10" aria-labelledby="birthday-heading">
                <div class="flex items-start gap-4">
                    <div class="min-w-0 flex-1">
                        <h2 id="birthday-heading" class="flex items-center gap-2 text-section font-bold">
                            <Icon name="cake" class="size-6 text-umber" />
                            Birthday texts
                        </h2>
                        <p class="mt-1 text-ink-soft">
                            <template v-if="birthday.enabled">On. Sent at {{ clock(birthday.time) }} each morning to everyone with a birthday that day.</template>
                            <template v-else-if="isAdmin">Off. Switch on to text people on their birthday each morning.</template>
                            <template v-else>Off. An administrator can switch them on.</template>
                        </p>
                    </div>
                    <button
                        v-if="isAdmin"
                        type="button"
                        role="switch"
                        class="switch mt-1"
                        :aria-checked="birthday.enabled"
                        aria-labelledby="birthday-heading"
                        :disabled="savingBirthday || !sms.configured"
                        @click="toggleBirthday"
                    />
                </div>
                <MessageText :text="birthday.text" class="mt-3" />
                <button v-if="isAdmin" type="button" class="btn btn-quiet mt-1 -ml-3" @click="editBirthday">
                    <Icon name="edit" class="size-5" />
                    Change the message
                </button>
                <p v-if="birthdayError" role="alert" class="mt-2 font-medium text-danger">{{ birthdayError }}</p>
            </section>

            <section class="mt-10" aria-labelledby="sent-heading">
                <h2 id="sent-heading" class="text-section font-bold">Sent</h2>
                <p v-if="!data.messages.length" class="mt-2 text-ink-soft">Nothing sent yet. Messages you send show here, with who got them.</p>
                <ul class="mt-2 divide-y divide-line">
                    <li v-for="m in data.messages" :key="m.id">
                        <RouterLink :to="`/messages/${m.id}`" class="flex items-center gap-3 py-3 active:bg-brand-soft/60">
                            <span
                                class="grid size-10 shrink-0 place-items-center rounded-full"
                                :class="m.kind === 'birthday' ? 'bg-marigold-soft text-umber' : 'bg-brand-soft text-brand'"
                                aria-hidden="true"
                            >
                                <Icon :name="m.kind === 'birthday' ? 'cake' : 'message'" class="size-5" />
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate font-semibold">{{ m.audience ?? 'Text message' }}</span>
                                <span class="block truncate text-meta text-ink-soft">{{ oneLine(m.body) }}</span>
                                <span class="block text-meta" :class="m.status === 'sent' ? 'text-ink-soft' : 'font-medium text-danger'">
                                    {{ statusLine(m) }}, {{ shortDate(m.created_at) }}
                                </span>
                            </span>
                            <Icon name="chevron" class="size-5 shrink-0 text-ink-soft" />
                        </RouterLink>
                    </li>
                </ul>
            </section>
        </template>

        <Sheet :open="editing" title="Birthday message" @close="editing = false">
            <form class="mt-4" novalidate @submit.prevent="saveDraft">
                <label for="birthday-text" class="sr-only">Birthday message</label>
                <textarea
                    id="birthday-text"
                    ref="draftBox"
                    v-model="draft"
                    rows="5"
                    maxlength="1000"
                    class="field-input min-h-36 py-3"
                    :aria-invalid="Boolean(draftError)"
                />
                <div class="mt-2 flex items-start justify-between gap-3">
                    <button type="button" class="chip shrink-0 gap-1.5 px-3.5 text-[0.9375rem]" @click="addNameToDraft">
                        <Icon name="plus" class="size-4" />
                        First name
                    </button>
                    <p class="pt-2 text-right text-meta text-ink-soft" aria-live="polite">{{ draftCount }}</p>
                </div>
                <p class="field-hint">{name} becomes each person's own first name.</p>
                <p v-if="draftError" role="alert" class="field-error">{{ draftError }}</p>
                <div class="mt-6 grid gap-3">
                    <button type="submit" class="btn btn-primary" :disabled="savingBirthday">{{ savingBirthday ? 'Saving…' : 'Save message' }}</button>
                    <button type="button" class="btn btn-outline" @click="editing = false">Cancel</button>
                </div>
            </form>
        </Sheet>
    </main>
</template>

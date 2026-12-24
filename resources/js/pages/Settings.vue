<script setup>
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import Icon from '../components/Icon.vue';
import PageHeader from '../components/PageHeader.vue';
import SettingsRow from '../components/SettingsRow.vue';
import Sheet from '../components/Sheet.vue';
import { errorMessage, http, isNetworkError } from '../api';
import { auth, can, logout } from '../auth';
import { backupReport } from '../backup';
import { getMeta, setMeta } from '../db';
import { install, isIos, promptInstall } from '../install';
import { useLanding } from '../landing';
import { useLiveQuery } from '../live';
import { useOptions } from '../options';
import { syncState } from '../sync';
import { setTheme, theme } from '../theme';

/*
  Settings, laid out the way phone apps do it: who you are at the top (tap for your account),
  then one row for each thing, with a short line saying how it's set. Rows open their own page,
  or a small sheet for a single choice. Only what this person may open is listed.
    Church      the church's settings they may change
    This phone  syncing, light or dark, installing the app
  and Sign out at the end.
*/
const router = useRouter();

// "Church Admin" is CA; a one-word name has one letter.
const initials = computed(() => {
    const words = (auth.user?.name ?? '').trim().split(/\s+/).filter(Boolean);
    return words.length > 1 ? `${words[0][0]}${words.at(-1)[0]}`.toUpperCase() : (words[0]?.[0] ?? '').toUpperCase();
});

const roleName = computed(() => {
    if (can('manage')) return 'Administrator';
    return auth.user?.scoped ? 'Ministry leader' : 'Worker';
});

const churchRows = computed(() =>
    [
        can('manage') && { to: '/workers', icon: 'worker', label: 'Workers', hint: 'Who can sign in, and what each one can do' },
        can('manage') && { to: '/services', icon: 'attendance', label: 'Services and churches', hint: 'Who is in each one, and who marks it' },
        can('send_messages') && {
            to: '/messages',
            icon: 'message',
            label: 'Text messages',
            hint: can('manage') ? 'Send texts and set up birthday texts' : auth.user?.scoped ? 'Send texts to your members' : 'Send texts to members',
        },
        can('manage_ministries') && { to: '/ministries', icon: 'ministries', label: 'Ministries', hint: 'Add and rename ministries' },
        can('manage_ministries') && { to: '/titles', icon: 'tag', label: 'Titles', hint: 'Reverend, Pastor and the others' },
        can('manage_ministries') && { to: '/areas', icon: 'pin', label: 'Areas', hint: 'Where members live, like Adenta' },
    ].filter(Boolean),
);

// When the last nightly backup was made. Only administrators are told.
const backupStatus = useLiveQuery(() => getMeta('backup'));
const backup = computed(() => (can('manage') ? backupReport(backupStatus.value) : null));
const backupOpen = ref(false);
// The notice on Home opens the details.
useLanding({ backup: () => (backupOpen.value = can('manage')) });

// Whether the member form asks for the year of birth: the administrators' choice, for everyone.
const options = useOptions();
const askYear = computed(() => options.value.birth_year !== false);
const birthOpen = ref(false);
const savingBirth = ref(false);
const birthError = ref('');

async function setBirthYear(ask) {
    birthError.value = '';
    if (ask === askYear.value) {
        birthOpen.value = false;
        return;
    }
    savingBirth.value = true;
    try {
        const { data } = await http.put('/settings/birth-year', { ask });
        // This phone follows straight away; the others at their next sync.
        await setMeta('options', { ...((await getMeta('options')) ?? {}), birth_year: data.birth_year });
        birthOpen.value = false;
    } catch (e) {
        birthError.value = isNetworkError(e) ? 'Connect to the internet to change this.' : errorMessage(e, "That didn't save. Try again in a moment.");
    } finally {
        savingBirth.value = false;
    }
}

// One line saying how this phone is doing, as on the This phone page.
const phoneHint = computed(() => {
    const n = syncState.pending;
    const changes = `${n} change${n === 1 ? '' : 's'}`;
    if (syncState.rejected.length) return "Some changes weren't accepted. Tap to see them.";
    if (!syncState.online) return n ? `Offline. ${changes} waiting to upload` : 'Offline. Everything is saved on this phone';
    if (n) return `${changes} waiting to upload`;
    if (syncState.error) return 'Sync paused. Tap to see why';
    return 'Everything on this phone is uploaded';
});
const phoneWarn = computed(() => Boolean(syncState.rejected.length || syncState.error || !syncState.online || syncState.pending));

const appearances = [
    { value: 'auto', label: 'Automatic', hint: 'Follows your phone: light by day, dark if your phone is set to dark' },
    { value: 'light', label: 'Light', hint: '' },
    { value: 'dark', label: 'Dark', hint: '' },
];
const appearanceOpen = ref(false);
const appearanceName = computed(() => appearances.find((a) => a.value === theme.value)?.label ?? 'Automatic');

function chooseTheme(value) {
    setTheme(value);
    appearanceOpen.value = false;
}

const canInstall = computed(() => !install.installed && (install.prompt || isIos));
const installOpen = ref(false);

function installApp() {
    if (install.prompt) promptInstall();
    else installOpen.value = true;
}

const confirming = ref(false);
const signingOut = ref(false);

async function signOut() {
    signingOut.value = true;
    await logout();
    signingOut.value = false;
    confirming.value = false;
    router.replace('/login');
}
</script>

<template>
    <main class="page">
        <PageHeader title="Settings" />

        <!-- Who you are: tap for your account -->
        <RouterLink
            v-if="auth.user"
            to="/settings/account"
            class="-mx-3 flex items-center gap-4 rounded-2xl px-3 py-3 active:bg-brand-soft/60"
            aria-label="Your account"
        >
            <span class="grid size-16 shrink-0 place-items-center rounded-full bg-brand-soft text-section font-bold text-brand" aria-hidden="true">
                {{ initials }}
            </span>
            <span class="min-w-0 flex-1">
                <span class="block text-section font-bold break-words">{{ auth.user.name }}</span>
                <span class="block text-ink-soft">{{ auth.user.phone_display ?? auth.user.phone }}</span>
                <span class="mt-1 inline-block title-badge bg-brand-soft text-brand">{{ roleName }}</span>
            </span>
            <Icon name="chevron" class="size-5 shrink-0 text-ink-soft" />
        </RouterLink>

        <div class="mt-4 border-t border-line pt-2">
            <SettingsRow to="/settings/account" icon="key" label="Account" :hint="can('manage') ? 'Your name, phone number and password' : 'Your password, and what you can do'" />
        </div>

        <!-- Church: only what this person can open -->
        <section v-if="churchRows.length || can('manage')" class="mt-4 border-t border-line pt-4" aria-labelledby="church-heading">
            <h2 id="church-heading" class="text-meta font-semibold text-ink-soft">Church</h2>
            <div class="mt-1">
                <SettingsRow v-for="row in churchRows" :key="row.to" v-bind="row" />
                <SettingsRow
                    v-if="can('manage')"
                    icon="cake"
                    label="Date of birth"
                    :hint="askYear ? 'The member form asks for the day, month and year' : 'The member form asks for the day and month only'"
                    @click="birthOpen = true"
                />
                <SettingsRow
                    v-if="backup"
                    icon="database"
                    label="Backups"
                    :hint="backup.ok ? backup.title : `${backup.title}. Tap to see what to do`"
                    :tone="backup.ok ? '' : 'warn'"
                    @click="backupOpen = true"
                />
            </div>
        </section>

        <!-- This phone -->
        <section class="mt-4 border-t border-line pt-4" aria-labelledby="phone-heading">
            <h2 id="phone-heading" class="text-meta font-semibold text-ink-soft">This phone</h2>
            <div class="mt-1">
                <SettingsRow to="/settings/phone" icon="device" label="Sync and offline copy" :hint="phoneHint" :tone="phoneWarn ? 'warn' : ''" />
                <SettingsRow icon="appearance" label="Appearance" :hint="appearanceName" @click="appearanceOpen = true" />
                <SettingsRow
                    v-if="canInstall"
                    icon="download"
                    label="Install the app"
                    hint="Open Nachal from your home screen, even without internet"
                    @click="installApp"
                />
            </div>
        </section>

        <div class="mt-4 border-t border-line pt-2">
            <SettingsRow icon="logout" label="Sign out" tone="danger" @click="confirming = true" />
        </div>

        <!-- Date of birth on the member form (administrators) -->
        <Sheet :open="birthOpen" title="Date of birth" @close="birthOpen = false">
            <p class="mt-2 text-ink-soft">What the member form asks for, for everyone who adds members.</p>
            <div class="mt-4 grid gap-2" role="radiogroup" aria-label="Date of birth">
                <button
                    v-for="choice in [
                        { ask: true, label: 'Day, month and year', hint: 'Anyone who doesn\'t know their year can leave it empty.' },
                        { ask: false, label: 'Day and month only', hint: 'Years already saved are kept, and ages show where the year is known.' },
                    ]"
                    :key="String(choice.ask)"
                    type="button"
                    role="radio"
                    class="option justify-between gap-3 text-left"
                    :aria-checked="askYear === choice.ask"
                    :disabled="savingBirth"
                    @click="setBirthYear(choice.ask)"
                >
                    <span class="min-w-0">
                        <span class="block font-semibold">{{ choice.label }}</span>
                        <span class="block text-meta font-normal text-ink-soft">{{ choice.hint }}</span>
                    </span>
                    <Icon v-if="askYear === choice.ask" name="check" class="size-5 shrink-0 text-brand" />
                </button>
            </div>
            <p v-if="birthError" role="alert" class="field-error">{{ birthError }}</p>
        </Sheet>

        <!-- The nightly backup (administrators) -->
        <Sheet :open="backupOpen" title="Backups" @close="backupOpen = false">
            <template v-if="backup">
                <p class="mt-3 font-semibold" :class="!backup.ok && 'text-umber'">{{ backup.title }}</p>
                <p class="mt-1 text-ink-soft">{{ backup.detail }}</p>
                <p v-if="backup.error" class="mt-3 rounded-lg bg-marigold-soft px-3 py-2 text-meta text-umber [overflow-wrap:anywhere]">{{ backup.error }}</p>
            </template>
            <button type="button" class="btn btn-outline mt-6 w-full" @click="backupOpen = false">Close</button>
        </Sheet>

        <!-- Light or dark -->
        <Sheet :open="appearanceOpen" title="Appearance" @close="appearanceOpen = false">
            <div class="mt-4 grid gap-2" role="radiogroup" aria-label="Appearance">
                <button
                    v-for="option in appearances"
                    :key="option.value"
                    type="button"
                    role="radio"
                    class="option justify-between gap-3 text-left"
                    :aria-checked="theme === option.value"
                    @click="chooseTheme(option.value)"
                >
                    <span class="min-w-0">
                        <span class="block font-semibold">{{ option.label }}</span>
                        <span v-if="option.hint" class="block text-meta font-normal text-ink-soft">{{ option.hint }}</span>
                    </span>
                    <Icon v-if="theme === option.value" name="check" class="size-5 shrink-0 text-brand" />
                </button>
            </div>
        </Sheet>

        <!-- Installing on an iPhone, which has no install button -->
        <Sheet :open="installOpen" title="Install the app" @close="installOpen = false">
            <p class="mt-2 text-ink-soft">In Safari, tap the Share button, then Add to Home Screen.</p>
            <button type="button" class="btn btn-outline mt-6 w-full" @click="installOpen = false">Done</button>
        </Sheet>

        <Sheet :open="confirming" :title="syncState.pending ? 'Sign out without uploading?' : 'Sign out?'" @close="confirming = false">
            <p class="mt-2 text-ink-soft">
                <template v-if="syncState.pending">
                    {{ syncState.pending }} change{{ syncState.pending === 1 ? ' is' : 's are' }} saved only on this phone and will be lost.
                    Connect to the internet first to upload {{ syncState.pending === 1 ? 'it' : 'them' }}.
                </template>
                <template v-else>Signing out removes the directory from this phone. It downloads again when you sign in.</template>
            </p>
            <div class="mt-6 grid gap-3">
                <button type="button" class="btn" :class="syncState.pending ? 'btn-danger' : 'btn-primary'" :disabled="signingOut" @click="signOut">
                    {{ syncState.pending ? 'Sign out and lose changes' : 'Sign out' }}
                </button>
                <button type="button" class="btn btn-outline" @click="confirming = false">Stay signed in</button>
            </div>
        </Sheet>
    </main>
</template>

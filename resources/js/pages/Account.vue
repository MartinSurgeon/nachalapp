<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import { useRouter } from 'vue-router';
import Icon from '../components/Icon.vue';
import PageHeader from '../components/PageHeader.vue';
import Sheet from '../components/Sheet.vue';
import { auth, can, logout } from '../auth';
import { backupReport } from '../backup';
import { getMeta } from '../db';
import { install, isIos, promptInstall } from '../install';
import { useLiveQuery } from '../live';
import { dismissRejected, requestSync, syncState } from '../sync';
import { setTheme, theme } from '../theme';
import { timeAgo } from '../util';

/*
  Three groups, so each thing is where you'd look for it:
    You         who you are, what you can do, your password
    Church      the church's settings you're allowed to change (only what you can open)
    This phone  the copy of the directory on this phone, light or dark, installing the app
  and Sign out at the very end.
*/
const router = useRouter();

// Re-render "synced 3 minutes ago" as time passes.
const now = ref(Date.now());
const timer = setInterval(() => (now.value = Date.now()), 30_000);
onBeforeUnmount(() => clearInterval(timer));

// "Church Admin" is CA; a one-word name has one letter.
const initials = computed(() => {
    const words = (auth.user?.name ?? '').trim().split(/\s+/).filter(Boolean);
    return words.length > 1 ? `${words[0][0]}${words.at(-1)[0]}`.toUpperCase() : (words[0]?.[0] ?? '').toUpperCase();
});

// When the last nightly backup was made. Only administrators are told.
const backupStatus = useLiveQuery(() => getMeta('backup'));
const backup = computed(() => (can('manage') ? backupReport(backupStatus.value) : null));

const joinList = (items) => (items.length < 2 ? items.join('') : `${items.slice(0, -1).join(', ')} and ${items.at(-1)}`);

const roleName = computed(() => {
    if (can('manage')) return 'Administrator';
    return auth.user?.scoped ? 'Ministry leader' : 'Worker';
});

// What they can do, in a sentence, from the switches an administrator set.
const canDo = computed(() => {
    if (can('manage')) return 'You can do everything, including adding workers and leaders.';
    if (auth.user?.scoped) {
        const also = [
            can('take_attendance') && 'take attendance',
            can('add_members') && 'add new people',
            can('edit_members') && 'change their details',
            can('send_messages') && 'text them',
        ].filter(Boolean);
        return `You can look up your members and write follow-up notes${also.length ? `. You can also ${joinList(also)}` : ''}.`;
    }
    const also = [
        can('take_attendance') && 'take attendance',
        can('edit_members') && 'add and edit members',
        can('send_messages') && 'send texts',
        can('manage_ministries') && 'manage ministries, titles and areas',
        can('archive_members') && 'archive members',
    ].filter(Boolean);
    return `You can look people up and write follow-up notes${also.length ? `. You can also ${joinList(also)}` : ''}.`;
});

const leads = computed(() => (auth.user?.scoped ? joinList(auth.user.ministry_names ?? []) : ''));

// Only the settings this person can open.
const churchLinks = computed(() =>
    [
        can('manage') && { to: '/workers', icon: 'worker', label: 'Workers', hint: 'Who can sign in, and what each one can do' },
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

const status = computed(() => {
    const n = syncState.pending;
    if (n) return `${n} change${n === 1 ? '' : 's'} waiting to upload`;
    return 'Everything on this phone is uploaded';
});

async function syncNow() {
    await requestSync();
}

const appearances = [
    { value: 'auto', label: 'Automatic' },
    { value: 'light', label: 'Light' },
    { value: 'dark', label: 'Dark' },
];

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
        <PageHeader title="Account" />

        <!-- You -->
        <section v-if="auth.user" aria-labelledby="you-heading">
            <h2 id="you-heading" class="sr-only">You</h2>
            <div class="flex flex-wrap items-center gap-4">
                <span class="grid size-16 shrink-0 place-items-center rounded-full bg-brand-soft text-section font-bold text-brand" aria-hidden="true">
                    {{ initials }}
                </span>
                <div class="min-w-0 flex-1 basis-40">
                    <p class="text-section font-bold break-words">{{ auth.user.name }}</p>
                    <p class="text-ink-soft">{{ auth.user.phone_display ?? auth.user.phone }}</p>
                    <p class="mt-1">
                        <span class="title-badge bg-brand-soft text-brand">{{ roleName }}</span>
                    </p>
                </div>
            </div>
            <p v-if="auth.user.scoped" class="mt-4 font-semibold text-brand">
                {{ leads ? `You lead ${leads}.` : "You don't lead a ministry yet. Ask an administrator." }}
            </p>
            <p class="text-ink-soft" :class="auth.user.scoped ? 'mt-1' : 'mt-4'">{{ canDo }}</p>

            <ul class="mt-5 divide-y divide-line border-y border-line">
                <li>
                    <RouterLink to="/password" class="flex min-h-14 items-center gap-3 active:bg-brand-soft/60">
                        <Icon name="key" class="size-5 shrink-0 text-brand" />
                        <span class="flex-1 font-semibold">Change password</span>
                        <Icon name="chevron" class="size-5 shrink-0 text-ink-soft" />
                    </RouterLink>
                </li>
            </ul>
        </section>

        <!-- Church: only what this person can open -->
        <section v-if="churchLinks.length" class="mt-10" aria-labelledby="church-heading">
            <h2 id="church-heading" class="text-section font-bold">Church</h2>
            <ul class="mt-3 divide-y divide-line border-y border-line">
                <li v-for="link in churchLinks" :key="link.to">
                    <RouterLink :to="link.to" class="flex min-h-16 items-center gap-3 py-2 active:bg-brand-soft/60">
                        <Icon :name="link.icon" class="size-5 shrink-0 text-brand" />
                        <span class="min-w-0 flex-1">
                            <span class="block font-semibold">{{ link.label }}</span>
                            <span class="block text-meta text-ink-soft">{{ link.hint }}</span>
                        </span>
                        <Icon name="chevron" class="size-5 shrink-0 text-ink-soft" />
                    </RouterLink>
                </li>
            </ul>

            <div v-if="backup?.ok" id="backups" class="flex items-start gap-3 border-b border-line py-3.5">
                <Icon name="database" class="mt-0.5 size-5 shrink-0 text-brand" />
                <p class="min-w-0 flex-1">
                    <span class="block font-semibold">{{ backup.title }}</span>
                    <span class="block text-meta text-ink-soft">{{ backup.detail }}</span>
                </p>
            </div>
            <div v-else-if="backup" id="backups" class="mt-4 flex items-start gap-3 rounded-2xl border border-marigold/35 bg-marigold-soft px-4 py-3.5 text-umber">
                <Icon name="alert" class="mt-0.5 size-5 shrink-0" />
                <div class="min-w-0 flex-1">
                    <p class="font-semibold">{{ backup.title }}</p>
                    <p class="mt-0.5 text-meta">{{ backup.detail }}</p>
                    <p v-if="backup.error" class="mt-2 rounded-lg bg-paper/70 px-2.5 py-1.5 text-meta [overflow-wrap:anywhere]">{{ backup.error }}</p>
                </div>
            </div>
        </section>

        <!-- This phone -->
        <section class="mt-10" aria-labelledby="phone-heading">
            <h2 id="phone-heading" class="text-section font-bold">This phone</h2>
            <p class="mt-2 text-ink-soft">
                Nachal keeps a copy of the directory on this phone, so you can look people up and add members without internet.
            </p>

            <dl class="mt-4 divide-y divide-line border-y border-line">
                <div class="fact">
                    <dt>Connection</dt>
                    <dd class="flex items-center gap-2">
                        <Icon :name="syncState.online ? 'check' : 'cloud-off'" class="size-5 shrink-0" :class="syncState.online ? 'text-brand' : 'text-umber'" />
                        {{ syncState.online ? 'Online' : "Offline. Changes upload when you reconnect." }}
                    </dd>
                </div>
                <div class="fact">
                    <dt>Changes</dt>
                    <dd>{{ status }}</dd>
                </div>
                <div class="fact">
                    <dt>Last synced</dt>
                    <dd>{{ syncState.lastSync ? timeAgo(syncState.lastSync, now) : 'Not yet' }}</dd>
                </div>
            </dl>

            <p v-if="syncState.error" role="alert" class="mt-4 rounded-xl bg-danger-soft px-4 py-3 text-danger">{{ syncState.error }}</p>

            <div v-if="syncState.rejected.length" class="mt-4 rounded-xl bg-marigold-soft px-4 py-3 text-umber">
                <p class="font-bold">The server didn't accept these changes:</p>
                <ul class="mt-2 space-y-1">
                    <li v-for="(item, i) in syncState.rejected" :key="i">
                        {{ item.name }} ({{ item.action === 'delete' ? 'delete' : 'edit' }}): {{ item.message }}
                    </li>
                </ul>
                <button type="button" class="btn btn-quiet mt-2 -ml-3 text-umber" @click="dismissRejected">Dismiss</button>
            </div>

            <button type="button" class="btn btn-outline mt-5" :disabled="!syncState.online || syncState.syncing" @click="syncNow">
                <Icon name="refresh" class="size-5" :class="syncState.syncing && 'animate-spin'" />
                {{ syncState.syncing ? 'Syncing…' : 'Sync now' }}
            </button>

            <fieldset class="mt-8">
                <legend id="appearance-heading" class="font-bold">Appearance</legend>
                <div class="mt-3 grid grid-cols-[repeat(auto-fit,minmax(min(100%,5.5rem),1fr))] gap-2">
                    <label v-for="option in appearances" :key="option.value" class="choice px-2 text-center">
                        <input
                            type="radio"
                            name="appearance"
                            class="sr-only"
                            :value="option.value"
                            :checked="theme === option.value"
                            @change="setTheme(option.value)"
                        />
                        {{ option.label }}
                    </label>
                </div>
                <p class="field-hint">Automatic follows your phone: light by day, dark if your phone is set to dark.</p>
            </fieldset>

            <div v-if="!install.installed && (install.prompt || isIos)" class="mt-8">
                <h3 class="font-bold">Install the app</h3>
                <p class="mt-1 text-ink-soft">
                    {{ install.prompt
                        ? 'Add Nachal to your home screen so it opens like an app, even without internet.'
                        : 'In Safari, tap the Share button, then Add to Home Screen.' }}
                </p>
                <button v-if="install.prompt" type="button" class="btn btn-primary mt-4" @click="promptInstall">
                    <Icon name="download" class="size-5" />
                    Install Nachal
                </button>
            </div>
        </section>

        <section class="mt-12">
            <button type="button" class="btn btn-outline w-full" @click="confirming = true">Sign out</button>
        </section>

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

<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import { useRouter } from 'vue-router';
import Icon from '../components/Icon.vue';
import PageHeader from '../components/PageHeader.vue';
import Sheet from '../components/Sheet.vue';
import { auth, can, logout } from '../auth';
import { install, isIos, promptInstall } from '../install';
import { dismissRejected, requestSync, syncState } from '../sync';
import { setTheme, theme } from '../theme';
import { timeAgo } from '../util';

const router = useRouter();

// Re-render "synced 3 minutes ago" as time passes.
const now = ref(Date.now());
const timer = setInterval(() => (now.value = Date.now()), 30_000);
onBeforeUnmount(() => clearInterval(timer));

const joinList = (items) => (items.length < 2 ? items.join('') : `${items.slice(0, -1).join(', ')} and ${items.at(-1)}`);

const role = computed(() => {
    if (can('manage')) return 'Administrator: can do everything, including adding workers';
    if (auth.user?.scoped) {
        const also = [
            can('take_attendance') && 'take attendance',
            can('add_members') && 'add new people',
            can('edit_members') && "change their details",
            can('send_messages') && 'text them',
        ].filter(Boolean);
        return `Ministry leader: can look up your members and write follow-up notes${also.length ? `, and ${joinList(also)}` : ''}`;
    }
    const also = [
        can('take_attendance') && 'take attendance',
        can('edit_members') && 'add and edit members',
        can('send_messages') && 'send texts',
        can('manage_ministries') && 'manage ministries and titles',
        can('archive_members') && 'archive members',
    ].filter(Boolean);
    if (!also.length) return 'Worker: can look people up and write follow-up notes';
    return `Worker: can look people up, write follow-up notes, ${joinList(also)}`;
});

const leads = computed(() => (auth.user?.scoped ? joinList(auth.user.ministry_names ?? []) : ''));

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

        <section v-if="auth.user" aria-label="Your account">
            <p class="text-section font-bold">{{ auth.user.name }}</p>
            <p class="text-ink-soft">{{ auth.user.phone_display ?? auth.user.phone }}</p>
            <p v-if="auth.user.scoped" class="mt-2 font-semibold text-brand">
                {{ leads ? `You lead ${leads}` : "You don't lead a ministry yet. Ask an administrator." }}
            </p>
            <p class="mt-1 text-meta text-ink-soft">{{ role }}</p>

            <ul class="mt-5 divide-y divide-line border-y border-line">
                <li v-if="can('send_messages')">
                    <RouterLink to="/messages" class="flex min-h-14 items-center gap-3 active:bg-brand-soft/60">
                        <Icon name="message" class="size-5 shrink-0 text-brand" />
                        <span class="flex-1">
                            <span class="block font-semibold">Text messages</span>
                            <span class="block text-meta text-ink-soft">{{ can('manage') ? 'Send texts and set up birthday texts' : 'Send texts to members' }}</span>
                        </span>
                        <Icon name="chevron" class="size-5 shrink-0 text-ink-soft" />
                    </RouterLink>
                </li>
                <li v-if="can('manage')">
                    <RouterLink to="/workers" class="flex min-h-14 items-center gap-3 active:bg-brand-soft/60">
                        <Icon name="worker" class="size-5 shrink-0 text-brand" />
                        <span class="flex-1">
                            <span class="block font-semibold">Workers</span>
                            <span class="block text-meta text-ink-soft">Who can sign in, and what each worker can do</span>
                        </span>
                        <Icon name="chevron" class="size-5 shrink-0 text-ink-soft" />
                    </RouterLink>
                </li>
                <li>
                    <RouterLink to="/password" class="flex min-h-14 items-center gap-3 active:bg-brand-soft/60">
                        <Icon name="key" class="size-5 shrink-0 text-brand" />
                        <span class="flex-1 font-semibold">Change password</span>
                        <Icon name="chevron" class="size-5 shrink-0 text-ink-soft" />
                    </RouterLink>
                </li>
            </ul>
        </section>

        <section class="mt-10" aria-labelledby="sync-heading">
            <h2 id="sync-heading" class="text-section font-bold">This phone</h2>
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
        </section>

        <section class="mt-10" aria-labelledby="appearance-heading">
            <fieldset>
                <legend id="appearance-heading" class="text-section font-bold">Appearance</legend>
                <div class="mt-3 grid grid-cols-3 gap-2">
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
            </fieldset>
            <p class="field-hint">Automatic follows your phone: light by day, dark if your phone is set to dark.</p>
        </section>

        <section v-if="!install.installed && (install.prompt || isIos)" class="mt-10" aria-labelledby="install-heading">
            <h2 id="install-heading" class="text-section font-bold">Install the app</h2>
            <p class="mt-2 text-ink-soft">
                {{ install.prompt
                    ? 'Add Nachal to your home screen so it opens like an app, even without internet.'
                    : 'In Safari, tap the Share button, then Add to Home Screen.' }}
            </p>
            <button v-if="install.prompt" type="button" class="btn btn-primary mt-4" @click="promptInstall">
                <Icon name="download" class="size-5" />
                Install Nachal
            </button>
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

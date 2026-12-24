<script setup>
import { computed } from 'vue';
import Icon from '../components/Icon.vue';
import SettingsRow from '../components/SettingsRow.vue';
import TopBar from '../components/TopBar.vue';
import { auth, can } from '../auth';
import { db } from '../db';
import { useLiveQuery } from '../live';
import { ushersAt } from '../services';
import { joinList } from '../util';

/*
  Settings, then Account: who you are, what you're allowed to do, the services you mark, and
  your password. Administrators can edit their own name and number. Signing out is on the Settings page itself.
*/

// "Church Admin" is CA; a one-word name has one letter.
const initials = computed(() => {
    const words = (auth.user?.name ?? '').trim().split(/\s+/).filter(Boolean);
    return words.length > 1 ? `${words[0][0]}${words.at(-1)[0]}`.toUpperCase() : (words[0]?.[0] ?? '').toUpperCase();
});

const roleName = computed(() => {
    if (can('manage')) return 'Administrator';
    return auth.user?.scoped ? 'Ministry leader' : 'Worker';
});

// What they can do, in a sentence, from the switches an administrator set.
const canDo = computed(() => {
    if (can('manage')) return 'You can do everything, including adding workers and leaders.';
    if (auth.user?.scoped) {
        const also = [
            can('take_attendance') && 'take attendance at your ministry meetings',
            can('add_members') && 'add new people',
            can('edit_members') && 'change their details',
            can('send_messages') && 'text them',
            can('keep_open') && 'keep attendance open longer at the services you mark',
        ].filter(Boolean);
        return `You can look up your members and write follow-up notes${also.length ? `. You can also ${joinList(also)}` : ''}.`;
    }
    const also = [
        can('edit_members') && 'add and edit members',
        can('send_messages') && 'send texts',
        can('manage_ministries') && 'manage ministries, titles and areas',
        can('archive_members') && 'archive members',
        can('keep_open') && 'keep attendance open longer at the services you mark',
    ].filter(Boolean);
    return `You can look people up and write follow-up notes${also.length ? `. You can also ${joinList(also)}` : ''}.`;
});

// The services and churches whose attendance they're assigned to mark.
const allServices = useLiveQuery(() => db.services.toArray());
const marks = computed(() => (can('manage') ? '' : joinList(ushersAt(auth.user?.id, allServices.value ?? []))));

const leads = computed(() => (auth.user?.scoped ? joinList(auth.user.ministry_names ?? []) : ''));
</script>

<template>
    <main class="page">
        <TopBar fallback="/settings">
            <RouterLink v-if="can('manage')" to="/settings/account/edit" class="btn btn-quiet">
                <Icon name="edit" class="size-5" />
                Edit
            </RouterLink>
        </TopBar>
        <h1 class="mt-2 text-title font-bold tracking-tight">Account</h1>

        <section v-if="auth.user" class="mt-6">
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

            <h2 class="mt-8 text-meta font-semibold text-ink-soft">What you can do</h2>
            <p v-if="auth.user.scoped" class="mt-1 font-semibold text-brand">
                {{ leads ? `You lead ${leads}.` : "You don't lead a ministry yet. Ask an administrator." }}
            </p>
            <p class="mt-1">{{ canDo }}</p>
            <p v-if="!can('manage')" class="mt-1">
                {{ marks ? `You mark attendance at ${marks}.` : "You haven't been assigned a service or church to mark yet." }}
            </p>
            <p v-if="!can('manage')" class="mt-2 text-meta text-ink-soft">An administrator chooses these. Ask one if something is missing.</p>

            <div class="mt-6 border-t border-line pt-2">
                <SettingsRow v-if="can('manage')" to="/settings/account/edit" icon="account" label="Edit profile" hint="Your name, and the number you sign in with" />
                <SettingsRow to="/password" icon="lock" label="Change password" hint="Other phones signed in as you are signed out" />
            </div>
        </section>
    </main>
</template>

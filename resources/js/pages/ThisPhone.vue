<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import Icon from '../components/Icon.vue';
import TopBar from '../components/TopBar.vue';
import { dismissRejected, requestSync, syncState } from '../sync';
import { timeAgo } from '../util';

/*
  Settings, then Sync and offline copy: whether this phone is online, what's still waiting to
  upload, when it last synced, and anything the server didn't accept.
*/

// Re-render "synced 3 minutes ago" as time passes.
const now = ref(Date.now());
const timer = setInterval(() => (now.value = Date.now()), 30_000);
onBeforeUnmount(() => clearInterval(timer));

const status = computed(() => {
    const n = syncState.pending;
    if (n) return `${n} change${n === 1 ? '' : 's'} waiting to upload`;
    return 'Everything on this phone is uploaded';
});
</script>

<template>
    <main class="page">
        <TopBar fallback="/settings" />
        <h1 class="mt-2 text-title font-bold tracking-tight">Sync and offline copy</h1>
        <p class="mt-2 text-ink-soft">
            Nachal keeps a copy of the directory on this phone, so you can look people up and add members without internet.
        </p>

        <dl class="mt-6 divide-y divide-line border-y border-line">
            <div class="fact">
                <dt>Connection</dt>
                <dd class="flex items-center gap-2">
                    <Icon :name="syncState.online ? 'check' : 'cloud-off'" class="size-5 shrink-0" :class="syncState.online ? 'text-brand' : 'text-umber'" />
                    {{ syncState.online ? 'Online' : 'Offline. Changes upload when you reconnect.' }}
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

        <button type="button" class="btn btn-outline mt-5" :disabled="!syncState.online || syncState.syncing" @click="requestSync()">
            <Icon name="refresh" class="size-5" :class="syncState.syncing && 'animate-spin'" />
            {{ syncState.syncing ? 'Syncing…' : 'Sync now' }}
        </button>
    </main>
</template>

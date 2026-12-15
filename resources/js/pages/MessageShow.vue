<script setup>
import { computed, onMounted, ref } from 'vue';
import MessageText from '../components/MessageText.vue';
import TopBar from '../components/TopBar.vue';
import { errorMessage, isNetworkError } from '../api';
import { displayPhone } from '../phone';
import { useOptions } from '../options';
import { loadMessage, sentAt, statusLine } from '../messages';

/* One sent message: what it said, and who it reached. */
const props = defineProps({ id: { type: String, required: true } });
const options = useOptions();

const message = ref(null);
const loadError = ref('');

async function load() {
    loadError.value = '';
    try {
        message.value = await loadMessage(props.id);
    } catch (e) {
        loadError.value = isNetworkError(e)
            ? 'Connect to the internet to see who this message reached.'
            : e.response?.status === 404
              ? "This message isn't on the server."
              : errorMessage(e, "The message didn't load. Try again in a moment.");
    }
}
onMounted(load);

const notReached = computed(() => (message.value?.recipients ?? []).filter((r) => r.status !== 'sent'));
const reached = computed(() => (message.value?.recipients ?? []).filter((r) => r.status === 'sent'));

const byline = computed(() => {
    const m = message.value;
    if (!m) return '';
    const who = m.kind === 'birthday' ? 'sent automatically' : m.sent_by ? `by ${m.sent_by}` : '';
    return [sentAt(m.created_at), who].filter(Boolean).join(', ');
});

const phone = (r) => displayPhone(r.phone, options.value.phone_country_code) || r.phone;
</script>

<template>
    <main class="page">
        <TopBar fallback="/messages" />

        <div v-if="loadError" class="mt-8 rounded-xl bg-marigold-soft px-4 py-3 text-umber">
            <p>{{ loadError }}</p>
            <button type="button" class="btn btn-quiet mt-1 -ml-3 text-umber" @click="load">Try again</button>
        </div>

        <p v-else-if="!message" class="mt-8 text-ink-soft">Loading…</p>

        <template v-else>
            <h1 class="mt-2 text-title font-bold tracking-tight">{{ message.audience ?? 'Text message' }}</h1>
            <p class="mt-1 text-ink-soft">{{ byline }}</p>

            <div
                class="mt-5 rounded-2xl px-4 py-3.5"
                :class="message.status === 'sent' ? 'bg-brand text-on-brand' : message.status === 'partly' ? 'bg-marigold-soft text-umber' : 'bg-danger-soft text-danger'"
            >
                <p class="text-name font-bold">{{ statusLine(message) }}</p>
                <p class="mt-0.5 text-meta">
                    <template v-if="message.credits">Used {{ message.credits === 1 ? '1 text' : `${message.credits} texts` }} of credit.</template>
                    <template v-else>No credit was used.</template>
                </p>
                <p v-if="message.error" class="mt-2 font-medium">{{ message.error }}</p>
            </div>

            <MessageText :text="message.body" class="mt-5" />

            <section v-if="notReached.length" class="mt-8" aria-labelledby="not-reached-heading">
                <h2 id="not-reached-heading" class="text-section font-bold">Not reached <span class="font-normal text-ink-soft">{{ notReached.length }}</span></h2>
                <ul class="mt-2 divide-y divide-line">
                    <li v-for="r in notReached" :key="r.phone" class="py-3">
                        <RouterLink v-if="r.member_id" :to="`/members/${r.member_id}`" class="block font-semibold">{{ r.name }}</RouterLink>
                        <p v-else class="font-semibold">{{ r.name }}</p>
                        <p class="text-meta text-ink-soft">{{ phone(r) }}</p>
                        <p class="text-meta font-medium text-danger">{{ r.reason ?? 'Not sent' }}</p>
                    </li>
                </ul>
            </section>

            <section v-if="reached.length" class="mt-8" aria-labelledby="reached-heading">
                <h2 id="reached-heading" class="text-section font-bold">Sent to <span class="font-normal text-ink-soft">{{ reached.length }}</span></h2>
                <ul class="mt-2 divide-y divide-line">
                    <li v-for="r in reached" :key="r.phone" class="flex items-baseline justify-between gap-3 py-2.5">
                        <RouterLink v-if="r.member_id" :to="`/members/${r.member_id}`" class="min-w-0 truncate font-medium">{{ r.name }}</RouterLink>
                        <span v-else class="min-w-0 truncate font-medium">{{ r.name }}</span>
                        <span class="shrink-0 text-meta text-ink-soft">{{ phone(r) }}</span>
                    </li>
                </ul>
            </section>
        </template>
    </main>
</template>

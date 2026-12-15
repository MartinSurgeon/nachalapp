<script setup>
import { ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import logo from '../../images/nachal-logo-solid.png';
import logoDark from '../../images/nachal-logo-dark.png';
import { auth, login } from '../auth';
import { errorMessage, isNetworkError } from '../api';
import { requestSync } from '../sync';

const route = useRoute();
const router = useRouter();

const phone = ref('');
const password = ref('');
const remember = ref(true);
const busy = ref(false);
const error = ref('');

async function submit() {
    error.value = '';
    if (!phone.value.trim() || !password.value) {
        error.value = 'Enter your phone number and password.';
        return;
    }
    busy.value = true;
    try {
        await login(phone.value.trim(), password.value, remember.value);
        requestSync();
        const next = typeof route.query.next === 'string' && route.query.next.startsWith('/') ? route.query.next : '/';
        router.replace(next);
    } catch (e) {
        error.value = isNetworkError(e)
            ? "You're offline. Connect to the internet to sign in."
            : errorMessage(e, 'Signing in failed because of a server problem. Try again in a moment.');
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <main class="mx-auto flex min-h-dvh w-full max-w-md flex-col px-6 pt-[calc(env(safe-area-inset-top)+3.5rem)] pb-10">
        <h1>
            <img :src="logo" alt="Nachal Cathedral" width="640" height="184" class="h-auto w-60 dark:hidden" />
            <img :src="logoDark" alt="Nachal Cathedral" width="640" height="184" class="hidden h-auto w-60 dark:block" />
        </h1>
        <p class="mt-5 text-ink-soft">Member directory for church workers</p>

        <p v-if="auth.expired" class="mt-8 rounded-xl bg-marigold-soft px-4 py-3 text-umber">
            You've been signed out. Sign in again to keep syncing. Changes saved on this phone are kept.
        </p>

        <form class="mt-10 space-y-5" novalidate @submit.prevent="submit">
            <div>
                <label for="phone" class="field-label">Phone number</label>
                <!-- autocomplete="username" lets the phone's password manager save the number with the password. -->
                <input
                    id="phone"
                    v-model="phone"
                    type="tel"
                    inputmode="tel"
                    autocomplete="username"
                    spellcheck="false"
                    class="field-input"
                    :aria-invalid="Boolean(error)"
                />
            </div>
            <div>
                <label for="password" class="field-label">Password</label>
                <input
                    id="password"
                    v-model="password"
                    type="password"
                    autocomplete="current-password"
                    class="field-input"
                    aria-describedby="password-hint"
                    :aria-invalid="Boolean(error)"
                />
                <p id="password-hint" class="field-hint">First time? Use the 6-digit code from your church administrator.</p>
            </div>
            <label class="flex min-h-11 items-center gap-3">
                <input v-model="remember" type="checkbox" class="size-5 accent-brand" />
                Keep me signed in on this phone
            </label>

            <p v-if="error" role="alert" class="font-medium text-danger">{{ error }}</p>

            <button type="submit" class="btn btn-primary w-full" :disabled="busy">
                {{ busy ? 'Signing in…' : 'Sign in' }}
            </button>
        </form>

        <p class="mt-auto pt-12 text-meta text-ink-soft">Only numbers added by a church administrator can sign in. New here? Ask them to add yours.</p>
    </main>
</template>

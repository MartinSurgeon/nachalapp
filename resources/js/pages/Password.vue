<script setup>
import { computed, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import Icon from '../components/Icon.vue';
import Logo from '../components/Logo.vue';
import { auth, changePassword, logout } from '../auth';
import { errorMessage, isNetworkError } from '../api';
import { requestSync } from '../sync';
import { toast } from '../toast';
import { goBack } from '../util';

/*
  Two uses: a new worker who signed in with a one-time code chooses their
  password here before seeing anything else; anyone else changes theirs.
*/
const router = useRouter();
const firstTime = computed(() => Boolean(auth.user?.must_set_password));

const form = reactive({ current_password: '', password: '', password_confirmation: '' });
const errors = ref({});
const busy = ref(false);

async function submit() {
    errors.value = {};
    if (form.password.length < 8) {
        errors.value.password = 'Use at least 8 characters.';
        return;
    }
    if (form.password !== form.password_confirmation) {
        errors.value.password_confirmation = "The two passwords don't match.";
        return;
    }
    busy.value = true;
    try {
        const fields = { password: form.password, password_confirmation: form.password_confirmation };
        if (!firstTime.value) fields.current_password = form.current_password;
        const wasFirstTime = firstTime.value;
        await changePassword(fields);
        if (wasFirstTime) {
            requestSync();
            router.replace('/');
            toast(`Welcome, ${auth.user.name.split(' ')[0]}. The directory is downloading to this phone.`);
        } else {
            router.replace('/account');
            toast('Password changed. Other phones signed in as you have been signed out.');
        }
    } catch (e) {
        if (isNetworkError(e)) {
            errors.value.form = "You're offline. Connect to the internet to change your password.";
        } else if (e.response?.status === 422) {
            const all = e.response.data.errors ?? {};
            errors.value = Object.fromEntries(Object.entries(all).map(([key, list]) => [key, list[0]]));
        } else {
            errors.value.form = errorMessage(e, 'Saving failed because of a server problem. Try again in a moment.');
        }
    } finally {
        busy.value = false;
    }
}

async function notMe() {
    await logout();
    router.replace('/login');
}
</script>

<template>
    <main class="page">
        <template v-if="firstTime">
            <Logo class="mt-10 h-14 w-auto" />
            <h1 class="mt-6 text-title font-bold tracking-tight">Welcome, {{ auth.user.name.split(' ')[0] }}</h1>
            <p class="mt-2 text-ink-soft">
                Choose a password for {{ auth.user.phone_display ?? auth.user.phone }}. You'll use it from now on instead of the code.
            </p>
        </template>
        <template v-else>
            <div class="-ml-3 flex min-h-12 items-center">
                <button type="button" class="btn-icon" @click="goBack(router, '/account')">
                    <Icon name="back" class="size-6" />
                    <span class="sr-only">Back</span>
                </button>
            </div>
            <h1 class="mt-2 text-title font-bold tracking-tight">Change password</h1>
            <p class="mt-2 text-ink-soft">Other phones signed in as you will be signed out.</p>
        </template>

        <form class="mt-8 space-y-5" novalidate @submit.prevent="submit">
            <div v-if="!firstTime">
                <label for="current" class="field-label">Current password</label>
                <input
                    id="current"
                    v-model="form.current_password"
                    type="password"
                    autocomplete="current-password"
                    class="field-input"
                    :aria-invalid="Boolean(errors.current_password)"
                    aria-describedby="current-error"
                />
                <p v-if="errors.current_password" id="current-error" class="field-error">{{ errors.current_password }}</p>
            </div>
            <div>
                <!-- A hidden username lets the phone's password manager save the new password with the number. -->
                <input type="text" autocomplete="username" :value="auth.user?.phone" class="hidden" readonly tabindex="-1" aria-hidden="true" />
                <label for="new" class="field-label">New password</label>
                <input
                    id="new"
                    v-model="form.password"
                    type="password"
                    autocomplete="new-password"
                    class="field-input"
                    :aria-invalid="Boolean(errors.password)"
                    aria-describedby="new-hint"
                />
                <p v-if="errors.password" class="field-error">{{ errors.password }}</p>
                <p v-else id="new-hint" class="field-hint">At least 8 characters.</p>
            </div>
            <div>
                <label for="again" class="field-label">Type it again</label>
                <input
                    id="again"
                    v-model="form.password_confirmation"
                    type="password"
                    autocomplete="new-password"
                    class="field-input"
                    :aria-invalid="Boolean(errors.password_confirmation)"
                />
                <p v-if="errors.password_confirmation" class="field-error">{{ errors.password_confirmation }}</p>
            </div>

            <p v-if="errors.form" role="alert" class="font-medium text-danger">{{ errors.form }}</p>

            <button type="submit" class="btn btn-primary w-full" :disabled="busy">
                {{ busy ? 'Saving…' : firstTime ? 'Save password and continue' : 'Change password' }}
            </button>
        </form>

        <button v-if="firstTime" type="button" class="btn btn-quiet mt-6 -ml-3" @click="notMe">
            Not {{ auth.user.name.split(' ')[0] }}? Sign out
        </button>
    </main>
</template>

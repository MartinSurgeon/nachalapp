<script setup>
import { computed, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import TopBar from '../components/TopBar.vue';
import { errorMessage, isNetworkError } from '../api';
import { auth, updateProfile } from '../auth';
import { useOptions } from '../options';
import { displayPhone, normalizePhone } from '../phone';
import { toast } from '../toast';
import { goBack } from '../util';

/*
  An administrator's own name and the number they sign in with. Changing the number asks for
  their password, because whoever has the number and password has the account. Online only.
*/
const router = useRouter();
const options = useOptions();

const form = reactive({ name: auth.user.name ?? '', phone: auth.user.phone_display ?? auth.user.phone ?? '', current_password: '' });
const errors = ref({});
const busy = ref(false);

const typed = computed(() => normalizePhone(form.phone, options.value.phone_country_code));
const newNumber = computed(() => typed.value !== auth.user?.phone && form.phone.trim() !== '' && form.phone.trim() !== auth.user?.phone_display);

async function save() {
    errors.value = {};
    if (!form.name.trim()) errors.value.name = 'Enter your name.';
    if (!form.phone.trim()) errors.value.phone = 'Enter your phone number.';
    else if (newNumber.value && !typed.value) errors.value.phone = "That doesn't look like a phone number. Type it like 0241234567.";
    else if (newNumber.value && !form.current_password) errors.value.current_password = 'Enter your password to change the number you sign in with.';
    if (Object.keys(errors.value).length) return;

    busy.value = true;
    try {
        const changedNumber = newNumber.value;
        const fields = { name: form.name.trim(), phone: form.phone.trim() };
        if (changedNumber) fields.current_password = form.current_password;
        await updateProfile(fields);
        toast(changedNumber ? `Saved. Sign in with ${auth.user.phone_display} from now on.` : 'Profile saved');
        goBack(router, '/settings/account');
    } catch (e) {
        if (isNetworkError(e)) errors.value.form = "You're offline. Connect to the internet to change your profile.";
        else if (e.response?.status === 422) {
            errors.value = Object.fromEntries(Object.entries(e.response.data.errors ?? {}).map(([key, list]) => [key, list[0]]));
        } else errors.value.form = errorMessage(e, "Your profile didn't save. Try again in a moment.");
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <main class="page">
        <TopBar back-label="Cancel" fallback="/settings/account" />
        <h1 class="mt-2 text-title font-bold tracking-tight">Edit profile</h1>

        <form class="mt-6 space-y-5" novalidate @submit.prevent="save">
            <div>
                <label for="profile-name" class="field-label">Name</label>
                <input
                    id="profile-name"
                    v-model="form.name"
                    class="field-input"
                    maxlength="120"
                    autocomplete="name"
                    autocapitalize="words"
                    :aria-invalid="Boolean(errors.name)"
                    aria-describedby="profile-name-note"
                />
                <p v-if="errors.name" id="profile-name-note" class="field-error">{{ errors.name }}</p>
                <p v-else id="profile-name-note" class="field-hint">Shown beside members you add and attendance you mark.</p>
            </div>
            <div>
                <label for="profile-phone" class="field-label">Phone number</label>
                <input
                    id="profile-phone"
                    v-model="form.phone"
                    type="tel"
                    class="field-input"
                    maxlength="30"
                    autocomplete="tel"
                    :aria-invalid="Boolean(errors.phone)"
                    aria-describedby="profile-phone-note"
                />
                <p v-if="errors.phone" id="profile-phone-note" class="field-error">{{ errors.phone }}</p>
                <p v-else id="profile-phone-note" class="field-hint">
                    {{ newNumber && typed ? `You'll sign in with ${displayPhone(typed, options.phone_country_code)} from now on.` : 'The number you sign in with.' }}
                </p>
            </div>
            <div v-if="newNumber">
                <label for="profile-password" class="field-label">Your password</label>
                <input
                    id="profile-password"
                    v-model="form.current_password"
                    type="password"
                    class="field-input"
                    autocomplete="current-password"
                    :aria-invalid="Boolean(errors.current_password)"
                    aria-describedby="profile-password-note"
                />
                <p v-if="errors.current_password" id="profile-password-note" class="field-error">{{ errors.current_password }}</p>
                <p v-else id="profile-password-note" class="field-hint">Needed because you're changing the number you sign in with.</p>
            </div>

            <p v-if="errors.form" role="alert" class="font-medium text-danger">{{ errors.form }}</p>
            <button type="submit" class="btn btn-primary w-full" :disabled="busy">{{ busy ? 'Saving…' : 'Save profile' }}</button>
        </form>
    </main>
</template>

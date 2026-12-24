<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import Icon from './Icon.vue';

/*
  A password box with an eye to show what's typed. Hidden to begin with, and hidden again when the
  form is sent or the app is left, so a password doesn't stay on the screen. Attributes such as id
  and autocomplete go to the input itself.
*/
defineOptions({ inheritAttrs: false });
defineProps({
    // Which one, for screen readers, where a page has more than one: "new password".
    what: { type: String, default: 'password' },
});
const value = defineModel({ type: String, default: '' });

const input = ref(null);
const shown = ref(false);
const hide = () => (shown.value = false);

// Changing the type can move the cursor: put it back where the person was typing.
async function toggle() {
    const el = input.value;
    const [from, to] = [el.selectionStart, el.selectionEnd];
    shown.value = !shown.value;
    await nextTick();
    if (document.activeElement === el) el.setSelectionRange(from, to);
}

const onVisibility = () => document.hidden && hide();
let form = null;
onMounted(() => {
    form = input.value.form;
    form?.addEventListener('submit', hide);
    document.addEventListener('visibilitychange', onVisibility);
});
onBeforeUnmount(() => {
    form?.removeEventListener('submit', hide);
    document.removeEventListener('visibilitychange', onVisibility);
});
</script>

<template>
    <div class="relative">
        <!-- Shown, it's a plain text box to the phone: no capitals, corrections or spell checking. -->
        <input
            v-bind="$attrs"
            ref="input"
            v-model="value"
            :type="shown ? 'text' : 'password'"
            class="field-input pr-13"
            autocapitalize="none"
            autocorrect="off"
            spellcheck="false"
        />
        <!-- Keeps the cursor, and the phone's keyboard, in the box. -->
        <button
            type="button"
            class="btn-icon absolute inset-y-0 right-0 text-ink-soft"
            :aria-label="`${shown ? 'Hide' : 'Show'} ${what}`"
            @pointerdown.prevent
            @mousedown.prevent
            @click="toggle"
        >
            <Icon :name="shown ? 'eye-off' : 'eye'" class="size-6" />
        </button>
    </div>
</template>

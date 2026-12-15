<script setup>
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue';
import Icon from './Icon.vue';
import PhotoFramer from './PhotoFramer.vue';
import { can } from '../auth';
import { setMemberPhoto } from '../members';
import { contactLinks } from '../phone';
import { pendingPhotoUrl, useSteadySrc } from '../photos';
import { syncState } from '../sync';
import { titleColour, titleOf } from '../title-store';
import { toast } from '../toast';
import { fullName, initials } from '../util';

/*
  A member's photo, big, on a dark screen: opened by tapping their picture. Call and WhatsApp
  underneath; people who may edit members can also change or remove the photo here.
*/
const props = defineProps({ member: { type: Object, required: true } });
const emit = defineEmits(['close']);

const src = useSteadySrc(() => pendingPhotoUrl(props.member.id) ?? props.member.photo_url ?? null);
const title = computed(() => titleOf(props.member));
const links = computed(() => contactLinks(props.member.phone));
const canEdit = computed(() => can('edit_members'));

const framing = shallowRef(null);
const confirmingRemove = ref(false);
const error = ref('');

function choose(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    error.value = '';
    framing.value = file;
}

function savedMessage(done) {
    // navigator.onLine stays true when only the server is unreachable, so trust the last sync too.
    return navigator.onLine && syncState.online ? done : "Saved on this phone. It uploads when you're back online.";
}

async function framed(blob) {
    framing.value = null;
    try {
        await setMemberPhoto(props.member, blob);
        toast(savedMessage('Photo saved'));
    } catch {
        error.value = "Couldn't save on this phone. Free up some storage space, then try again.";
    }
}

function framingFailed() {
    framing.value = null;
    error.value = "That photo couldn't be opened. Choose a JPEG or PNG image.";
}

async function remove() {
    confirmingRemove.value = false;
    try {
        await setMemberPhoto(props.member, null);
        toast(savedMessage('Photo removed'));
    } catch {
        error.value = "Couldn't save on this phone. Free up some storage space, then try again.";
    }
}

function key(event) {
    if (event.key === 'Escape' && !framing.value) emit('close');
}

const closeButton = ref(null);
let overflow = '';
onMounted(() => {
    overflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    window.addEventListener('keydown', key);
    closeButton.value?.focus({ preventScroll: true });
});
onBeforeUnmount(() => {
    document.body.style.overflow = overflow;
    window.removeEventListener('keydown', key);
});
</script>

<template>
    <Teleport to="body">
        <div
            class="fixed inset-0 z-50 flex flex-col overflow-y-auto bg-[#120c14] text-white"
            role="dialog"
            aria-modal="true"
            aria-labelledby="viewer-name"
        >
            <div class="flex items-center px-3 pt-[calc(env(safe-area-inset-top)+0.5rem)]">
                <button ref="closeButton" type="button" class="btn-icon text-white active:bg-white/10" @click="emit('close')">
                    <Icon name="close" class="size-6" />
                    <span class="sr-only">Close</span>
                </button>
            </div>

            <div class="mx-auto flex w-full max-w-[30rem] flex-1 flex-col justify-center px-5 pb-[calc(env(safe-area-inset-bottom)+1.5rem)]">
                <div class="aspect-square w-full overflow-hidden rounded-3xl bg-white/5">
                    <img v-if="src" :src="src" :alt="`Photo of ${fullName(member)}`" class="size-full object-cover" />
                    <div v-else class="grid size-full place-items-center text-[5rem] font-bold text-white/35 select-none" aria-hidden="true">
                        {{ initials(member) }}
                    </div>
                </div>

                <h2 id="viewer-name" class="mt-6 text-title font-bold tracking-tight">{{ fullName(member) }}</h2>
                <p v-if="title" class="mt-2">
                    <span class="title-badge" :class="titleColour(title).badge">{{ title.name }}</span>
                </p>

                <ul v-if="links" class="mt-6 grid grid-cols-2 gap-2" aria-label="Contact">
                    <li>
                        <a :href="links.call" class="flex min-h-14 items-center justify-center gap-2 rounded-2xl bg-white/10 font-semibold active:bg-white/20">
                            <Icon name="call" class="size-5" />
                            Call
                            <span class="sr-only">{{ member.first_name }}</span>
                        </a>
                    </li>
                    <li>
                        <a :href="links.whatsapp" target="_blank" rel="noopener" class="flex min-h-14 items-center justify-center gap-2 rounded-2xl bg-white/10 font-semibold active:bg-white/20">
                            <Icon name="whatsapp" class="size-5" />
                            WhatsApp
                            <span class="sr-only">{{ member.first_name }}</span>
                        </a>
                    </li>
                </ul>
                <p v-else class="mt-6 text-meta text-white/60">No phone number added.</p>

                <div v-if="canEdit" class="mt-6 border-t border-white/15 pt-5">
                    <div v-if="!confirmingRemove" class="grid grid-cols-2 gap-2">
                        <label class="flex min-h-12 cursor-pointer items-center justify-center gap-2 rounded-2xl font-semibold text-white/90 shadow-[inset_0_0_0_1.5px_rgb(255_255_255/0.25)] active:bg-white/10" :class="!src && 'col-span-2'">
                            <input type="file" accept="image/*" class="sr-only" @change="choose" />
                            <Icon name="camera" class="size-5" />
                            {{ src ? 'Change photo' : 'Add photo' }}
                        </label>
                        <button
                            v-if="src"
                            type="button"
                            class="flex min-h-12 items-center justify-center gap-2 rounded-2xl font-semibold text-[#f2928a] active:bg-white/10"
                            @click="confirmingRemove = true"
                        >
                            <Icon name="trash" class="size-5" />
                            Remove photo
                        </button>
                    </div>
                    <div v-else>
                        <p class="font-semibold">Remove {{ member.first_name }}'s photo?</p>
                        <p class="mt-1 text-meta text-white/70">Their initials show instead, on every phone.</p>
                        <div class="mt-4 grid grid-cols-2 gap-2">
                            <button type="button" class="min-h-12 rounded-2xl bg-[#f2928a] font-semibold text-[#3d0f0c]" @click="remove">Remove photo</button>
                            <button type="button" class="min-h-12 rounded-2xl font-semibold text-white/90 shadow-[inset_0_0_0_1.5px_rgb(255_255_255/0.25)]" @click="confirmingRemove = false">
                                Keep it
                            </button>
                        </div>
                    </div>
                    <p v-if="error" class="mt-3 text-meta font-semibold text-[#f2928a]" role="alert">{{ error }}</p>
                </div>
            </div>
        </div>

        <PhotoFramer v-if="framing" :file="framing" @done="framed" @cancel="framing = null" @error="framingFailed" />
    </Teleport>
</template>

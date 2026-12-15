<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { decodePhoto, photoSize } from '../photos';

/*
  After a photo is taken or chosen: drag it and zoom it (two fingers, the slider, or the mouse wheel)
  until the face sits in the circle, then "Use photo". Saves a square JPEG of what's inside the frame,
  so the face is centred in every round picture in the app.
*/
const props = defineProps({ file: { type: Blob, required: true } });
const emit = defineEmits(['done', 'cancel', 'error']);

const OUTPUT = 800; // Saved size in pixels, the same as before framing existed.
const MAX_ZOOM = 4;

const stage = ref(null);
const canvas = ref(null);
const ready = ref(false);
const saving = ref(false);
const zoom = ref(1); // 1 = the photo just fills the frame

let source = null;
let size = 0; // the frame's width in CSS pixels
let minScale = 1;
let scale = 1; // frame pixels per photo pixel
let x = 0; // where the photo's top-left corner sits in the frame
let y = 0;

const width = () => photoSize(source).width;
const height = () => photoSize(source).height;

function measure() {
    size = stage.value.clientWidth;
    const ratio = window.devicePixelRatio || 1;
    canvas.value.width = Math.round(size * ratio);
    canvas.value.height = Math.round(size * ratio);
}

function fit() {
    minScale = Math.max(size / width(), size / height());
    scale = minScale;
    x = (size - width() * scale) / 2;
    y = (size - height() * scale) / 2;
    zoom.value = 1;
    draw();
}

/** The photo must always cover the whole frame. */
function keepCovered() {
    x = Math.min(0, Math.max(size - width() * scale, x));
    y = Math.min(0, Math.max(size - height() * scale, y));
}

function draw() {
    if (!source || !canvas.value) return;
    const ratio = window.devicePixelRatio || 1;
    const context = canvas.value.getContext('2d');
    context.setTransform(ratio, 0, 0, ratio, 0, 0);
    context.fillStyle = '#fff';
    context.fillRect(0, 0, size, size);
    context.imageSmoothingQuality = 'high';
    context.drawImage(source, x, y, width() * scale, height() * scale);
}

/** Zoom to a new scale, keeping the point (cx, cy) of the frame still. */
function zoomAt(next, cx, cy) {
    const clamped = Math.min(minScale * MAX_ZOOM, Math.max(minScale, next));
    const k = clamped / scale;
    x = cx - (cx - x) * k;
    y = cy - (cy - y) * k;
    scale = clamped;
    keepCovered();
    zoom.value = scale / minScale;
    draw();
}

function panBy(dx, dy) {
    x += dx;
    y += dy;
    keepCovered();
    draw();
}

// Dragging with one finger or the mouse; pinching with two fingers.
const pointers = new Map();
let lastPinch = null;

function point(event) {
    const box = stage.value.getBoundingClientRect();
    return { x: event.clientX - box.left, y: event.clientY - box.top };
}

function pinchOf() {
    const [a, b] = [...pointers.values()];
    return { distance: Math.hypot(a.x - b.x, a.y - b.y), x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 };
}

function down(event) {
    stage.value.setPointerCapture(event.pointerId);
    pointers.set(event.pointerId, point(event));
    lastPinch = pointers.size === 2 ? pinchOf() : null;
}

function move(event) {
    if (!pointers.has(event.pointerId)) return;
    const before = pointers.get(event.pointerId);
    const now = point(event);
    pointers.set(event.pointerId, now);

    if (pointers.size === 1) {
        panBy(now.x - before.x, now.y - before.y);
    } else if (pointers.size === 2 && lastPinch) {
        const pinch = pinchOf();
        panBy(pinch.x - lastPinch.x, pinch.y - lastPinch.y);
        if (lastPinch.distance > 0) zoomAt(scale * (pinch.distance / lastPinch.distance), pinch.x, pinch.y);
        lastPinch = pinch;
    }
}

function up(event) {
    pointers.delete(event.pointerId);
    lastPinch = pointers.size === 2 ? pinchOf() : null;
}

function wheel(event) {
    const at = point(event);
    zoomAt(scale * Math.exp(-event.deltaY / 400), at.x, at.y);
}

function slide(event) {
    zoomAt(minScale * Number(event.target.value), size / 2, size / 2);
}

function key(event) {
    const step = event.shiftKey ? 40 : 12;
    const moves = { ArrowLeft: [step, 0], ArrowRight: [-step, 0], ArrowUp: [0, step], ArrowDown: [0, -step] };
    if (moves[event.key]) {
        panBy(...moves[event.key]);
    } else if (event.key === '+' || event.key === '=') {
        zoomAt(scale * 1.15, size / 2, size / 2);
    } else if (event.key === '-') {
        zoomAt(scale / 1.15, size / 2, size / 2);
    } else {
        return;
    }
    event.preventDefault();
}

function escape(event) {
    if (event.key === 'Escape') emit('cancel');
}

/** What's inside the frame, as a square JPEG. */
function use() {
    saving.value = true;
    const side = size / scale; // the frame's width in photo pixels
    const out = Math.max(1, Math.min(OUTPUT, Math.round(side)));
    const result = document.createElement('canvas');
    result.width = out;
    result.height = out;
    const context = result.getContext('2d');
    context.fillStyle = '#fff';
    context.fillRect(0, 0, out, out);
    context.imageSmoothingQuality = 'high';
    context.drawImage(source, -x / scale, -y / scale, side, side, 0, 0, out, out);
    result.toBlob(
        (blob) => {
            saving.value = false;
            if (blob) emit('done', blob);
            else emit('error');
        },
        'image/jpeg',
        0.85,
    );
}

async function load(file) {
    ready.value = false;
    try {
        source?.close?.();
        source = await decodePhoto(file);
        await nextTick();
        measure();
        fit();
        ready.value = true;
        stage.value?.focus({ preventScroll: true });
    } catch {
        emit('error');
    }
}

function resized() {
    if (!source) return;
    measure();
    fit();
}

watch(() => props.file, load);

let overflow = '';
onMounted(() => {
    overflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    window.addEventListener('resize', resized);
    window.addEventListener('keydown', escape);
    load(props.file);
});

onBeforeUnmount(() => {
    document.body.style.overflow = overflow;
    window.removeEventListener('resize', resized);
    window.removeEventListener('keydown', escape);
    source?.close?.();
});
</script>

<template>
    <Teleport to="body">
        <div
            class="fixed inset-0 z-[60] flex flex-col items-center overflow-y-auto bg-[#120c14] px-5 pt-[calc(env(safe-area-inset-top)+1.25rem)] pb-[calc(env(safe-area-inset-bottom)+1.25rem)] text-white"
            role="dialog"
            aria-modal="true"
            aria-labelledby="framer-title"
        >
            <div class="w-full max-w-[26rem]">
                <h2 id="framer-title" class="text-section font-bold">Frame the face</h2>
                <p class="mt-1 text-meta text-white/70">Drag the photo so the face sits in the circle. Pinch or use the slider to zoom.</p>

                <div
                    ref="stage"
                    class="relative mt-5 aspect-square w-full touch-none overflow-hidden rounded-2xl bg-white/5 outline-none select-none focus-visible:ring-2 focus-visible:ring-white"
                    tabindex="0"
                    aria-label="Photo. Use the arrow keys to move it, plus and minus to zoom."
                    @pointerdown="down"
                    @pointermove="move"
                    @pointerup="up"
                    @pointercancel="up"
                    @wheel.prevent="wheel"
                    @keydown="key"
                >
                    <canvas ref="canvas" class="block size-full cursor-grab active:cursor-grabbing" aria-hidden="true"></canvas>
                    <!-- The round frame: everything outside it is dimmed. -->
                    <div
                        class="pointer-events-none absolute inset-[6%] rounded-full shadow-[0_0_0_100vmax_rgb(18_12_20/0.62)] ring-2 ring-white/85"
                        aria-hidden="true"
                    ></div>
                    <p v-if="!ready" class="absolute inset-0 grid place-items-center text-meta text-white/70">Opening photo…</p>
                </div>

                <label class="mt-5 flex items-center gap-3">
                    <span class="text-meta font-semibold text-white/80">Zoom</span>
                    <input
                        type="range"
                        class="framer-zoom h-11 flex-1"
                        min="1"
                        :max="MAX_ZOOM"
                        step="0.01"
                        :value="zoom"
                        :disabled="!ready"
                        @input="slide"
                    />
                </label>

                <div class="mt-5 grid gap-3">
                    <button type="button" class="btn btn-primary" :disabled="!ready || saving" @click="use">
                        {{ saving ? 'Saving…' : 'Use photo' }}
                    </button>
                    <button type="button" class="btn min-h-12 text-white/85 active:bg-white/10" @click="emit('cancel')">Cancel</button>
                </div>
            </div>
        </div>
    </Teleport>
</template>

<style scoped>
.framer-zoom {
    accent-color: var(--color-brand);
}
</style>

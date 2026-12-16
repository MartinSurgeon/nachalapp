<script setup>
// A row of chips that runs off the side of the screen.
// A finger swipes it on a phone. On a computer it also moves with the mouse wheel,
// by dragging it with the mouse, and with the arrow buttons that show at its ends.
// The edge that has more chips past it fades, so it's plain there's more to see.
import { nextTick, onBeforeUnmount, onMounted, onUpdated, ref } from 'vue';
import Icon from './Icon.vue';

defineOptions({ inheritAttrs: false });

const row = ref(null);
const canBack = ref(false);
const canForward = ref(false);

function update() {
    const el = row.value;
    if (!el) return;
    const max = el.scrollWidth - el.clientWidth;
    canBack.value = el.scrollLeft > 2;
    canForward.value = el.scrollLeft < max - 2;
}

const reduceMotion = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;

function page(direction) {
    const el = row.value;
    el.scrollBy({ left: direction * el.clientWidth * 0.75, behavior: reduceMotion() ? 'auto' : 'smooth' });
}

// The mouse wheel turns up and down; here it moves the row sideways instead. Once the row
// reaches its end, the wheel goes back to scrolling the page, so it never gets stuck.
function onWheel(e) {
    const el = row.value;
    if (e.ctrlKey || el.scrollWidth <= el.clientWidth) return;
    if (Math.abs(e.deltaX) >= Math.abs(e.deltaY)) return; // a trackpad already swipes sideways
    const max = el.scrollWidth - el.clientWidth;
    const delta = e.deltaY * (e.deltaMode === 1 ? 32 : e.deltaMode === 2 ? el.clientWidth : 1);
    if ((delta < 0 && el.scrollLeft <= 0) || (delta > 0 && el.scrollLeft >= max - 1)) return;
    e.preventDefault();
    el.scrollLeft += delta;
}

// Drag with the mouse. A drag isn't a click, so the chip under the mouse isn't chosen.
let drag = null;
let swallowClick = false;

function onPointerDown(e) {
    if (e.pointerType !== 'mouse' || e.button !== 0) return;
    drag = { x: e.clientX, left: row.value.scrollLeft, moved: false, id: e.pointerId };
    window.addEventListener('pointermove', onPointerMove);
    window.addEventListener('pointerup', onPointerUp);
    window.addEventListener('pointercancel', onPointerUp);
}

function onPointerMove(e) {
    if (!drag) return;
    const dx = e.clientX - drag.x;
    if (!drag.moved && Math.abs(dx) < 5) return;
    if (!drag.moved) {
        drag.moved = true;
        row.value.classList.add('is-dragging');
    }
    row.value.scrollLeft = drag.left - dx;
}

function onPointerUp() {
    window.removeEventListener('pointermove', onPointerMove);
    window.removeEventListener('pointerup', onPointerUp);
    window.removeEventListener('pointercancel', onPointerUp);
    if (drag?.moved) {
        row.value?.classList.remove('is-dragging');
        swallowClick = true;
        setTimeout(() => (swallowClick = false), 0);
    }
    drag = null;
}

function onClickCapture(e) {
    if (!swallowClick) return;
    swallowClick = false;
    e.preventDefault();
    e.stopPropagation();
}

// A chip reached with the Tab key is brought fully into view.
function onFocusIn(e) {
    e.target.scrollIntoView?.({ block: 'nearest', inline: 'nearest', behavior: reduceMotion() ? 'auto' : 'smooth' });
}

let resize;
onMounted(() => {
    update();
    resize = new ResizeObserver(update);
    resize.observe(row.value);
});
onUpdated(() => nextTick(update));
onBeforeUnmount(() => {
    resize?.disconnect();
    onPointerUp();
});
</script>

<template>
    <div class="scroll-row relative -mx-5" :class="$attrs.class">
        <div
            ref="row"
            v-bind="{ ...$attrs, class: undefined }"
            class="no-scrollbar flex gap-2 overflow-x-auto px-5 pb-0.5"
            :class="{ 'fade-start': canBack, 'fade-end': canForward }"
            @scroll.passive="update"
            @wheel="onWheel"
            @pointerdown="onPointerDown"
            @click.capture="onClickCapture"
            @focusin="onFocusIn"
            @dragstart.prevent
        >
            <slot />
        </div>
        <!-- Arrows only for a mouse: the Tab key and a finger already reach every chip. -->
        <button v-if="canBack" type="button" class="scroll-arrow left-1" tabindex="-1" aria-hidden="true" @click="page(-1)">
            <Icon name="back" class="size-4" />
        </button>
        <button v-if="canForward" type="button" class="scroll-arrow right-1" tabindex="-1" aria-hidden="true" @click="page(1)">
            <Icon name="chevron" class="size-4" />
        </button>
    </div>
</template>

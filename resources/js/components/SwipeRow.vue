<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import Icon from './Icon.vue';

/*
  A list row with a quick action, reachable four ways so everyone finds one that suits them:
  - phone: swipe the row left to show the action; swipe far to do it straight away
  - phone: press and hold for a menu of everything you can do with this person
  - computer: double-click the row for the action; right-click for the menu
  - keyboard and screen readers: the menu key (or Shift+F10) opens the menu
  A single tap or click still opens the row as before.

  Emits 'action' (the swipe/double-click action) and 'menu' (the press-and-hold menu).
  With no actionLabel, only the menu is offered.
*/
const props = defineProps({
    actionLabel: { type: String, default: '' },
    actionIcon: { type: String, default: 'archive' },
    // What the row is, for screen readers: "Ama Mensah".
    label: { type: String, default: '' },
});
const emit = defineEmits(['action', 'menu']);

const REVEAL = 88; // px the action button takes when the row is swiped open
const FULL = 0.55; // swipe past this share of the row's width to act at once
const HOLD_MS = 500;
const SLOP = 9; // px a finger may wander before it counts as a move
const DOUBLE_MS = 260;

const root = ref(null);
const actionLayer = ref(null);
const offset = ref(0);
const dragging = ref(false);
const open = ref(false);
const pastFull = ref(false);

let start = null; // { x, y, id, type, base }
let axis = null; // 'x' while swiping, 'y' once the page is scrolling
let holdTimer = null;
let swallowClick = false;
let held = false; // the press-and-hold menu opened during this touch
let clickTimer = null;
let pendingLink = null;

const hasAction = computed(() => Boolean(props.actionLabel));
const reduceMotion = typeof matchMedia === 'function' && matchMedia('(prefers-reduced-motion: reduce)').matches;

function width() {
    return root.value?.offsetWidth || 360;
}

function buzz(ms = 12) {
    navigator.vibrate?.(ms);
}

/*
  Lifting the finger after a press and hold makes the browser "tap" whatever is under it now,
  which is the menu's backdrop: that tap would close the menu at once. Swallow that one tap.
*/
function swallowGhostTap() {
    const eat = (event) => {
        event.preventDefault();
        event.stopPropagation();
    };
    document.addEventListener('click', eat, { capture: true, once: true });
    setTimeout(() => document.removeEventListener('click', eat, { capture: true }), 450);
}

function clearHold() {
    clearTimeout(holdTimer);
    holdTimer = null;
}

function close() {
    open.value = false;
    offset.value = 0;
}

function onPointerDown(event) {
    if (event.button !== 0 && event.pointerType === 'mouse') return;
    start = { x: event.clientX, y: event.clientY, id: event.pointerId, type: event.pointerType, base: offset.value };
    axis = null;
    swallowClick = false;
    held = false;

    // Press and hold (touch and pen; a mouse has right-click).
    if (event.pointerType !== 'mouse') {
        holdTimer = setTimeout(() => {
            holdTimer = null;
            if (axis) return;
            swallowClick = true;
            held = true;
            buzz(18);
            close();
            emit('menu');
        }, HOLD_MS);
    }
}

function onPointerMove(event) {
    if (!start || event.pointerId !== start.id) return;
    const dx = event.clientX - start.x;
    const dy = event.clientY - start.y;

    if (!axis) {
        if (Math.abs(dx) < SLOP && Math.abs(dy) < SLOP) return;
        clearHold();
        // Mostly sideways, on a touch screen, with an action to show: a swipe. Otherwise a scroll.
        axis = hasAction.value && start.type !== 'mouse' && Math.abs(dx) > Math.abs(dy) * 1.2 ? 'x' : 'y';
        if (axis === 'x') {
            dragging.value = true;
            root.value?.setPointerCapture?.(event.pointerId);
        }
    }
    if (axis !== 'x') return;

    // Only to the left; a little resistance past the full width.
    let next = Math.min(0, start.base + dx);
    const limit = -width();
    if (next < limit) next = limit + (next - limit) * 0.2;
    offset.value = next;

    const full = -next > width() * FULL;
    if (full !== pastFull.value) {
        pastFull.value = full;
        if (full) buzz(10);
    }
}

function onPointerUp(event) {
    clearHold();
    if (held) {
        held = false;
        swallowGhostTap();
    }
    if (!start || event.pointerId !== start.id) return;
    const wasSwipe = axis === 'x';
    start = null;
    axis = null;
    dragging.value = false;
    if (!wasSwipe) return;

    swallowClick = true;
    if (pastFull.value) {
        pastFull.value = false;
        close();
        emit('action');
    } else if (-offset.value > REVEAL * 0.6) {
        open.value = true;
        offset.value = -REVEAL;
    } else {
        close();
    }
}

function onPointerCancel() {
    clearHold();
    if (held) {
        held = false;
        swallowGhostTap();
    }
    start = null;
    axis = null;
    dragging.value = false;
    pastFull.value = false;
    if (!open.value) offset.value = 0;
}

// Taps on the row: open it, unless a swipe or hold just happened, or the row is swiped open.
function onClickCapture(event) {
    // The uncovered action button does its own job.
    if (actionLayer.value?.contains(event.target)) return;
    if (swallowClick || open.value) {
        event.preventDefault();
        event.stopPropagation();
        swallowClick = false;
        if (open.value) close();
        return;
    }
    // With a mouse and an action, wait a moment to tell a click from a double-click.
    if (hasAction.value && event.detail > 0 && matchMedia('(hover: hover) and (pointer: fine)').matches) {
        const link = event.target.closest('a[href]');
        if (!link || event.metaKey || event.ctrlKey || event.shiftKey) return;
        event.preventDefault();
        event.stopPropagation();
        if (event.detail >= 2) return; // the dblclick handler takes it
        pendingLink = link;
        clearTimeout(clickTimer);
        clickTimer = setTimeout(() => {
            const target = pendingLink;
            pendingLink = null;
            // Let the link do its normal job (the router handles it), without waiting again.
            target?.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, detail: 0 }));
        }, DOUBLE_MS);
    }
}

function onDoubleClick(event) {
    if (!hasAction.value) return;
    event.preventDefault();
    clearTimeout(clickTimer);
    pendingLink = null;
    window.getSelection?.()?.removeAllRanges();
    emit('action');
}

function onContextMenu(event) {
    // A touch press-and-hold is handled above; this is right-click and the keyboard's menu key.
    event.preventDefault();
    if (start?.type === 'touch' || swallowClick) return;
    clearHold();
    close();
    emit('menu');
}

function onKeydown(event) {
    if (event.key === 'Escape' && open.value) close();
}

function act() {
    close();
    emit('action');
}

onBeforeUnmount(() => {
    clearHold();
    clearTimeout(clickTimer);
});

defineExpose({ close });
</script>

<template>
    <div
        ref="root"
        class="relative overflow-hidden select-none [-webkit-touch-callout:none]"
        style="touch-action: pan-y"
        @pointerdown="onPointerDown"
        @pointermove="onPointerMove"
        @pointerup="onPointerUp"
        @pointercancel="onPointerCancel"
        @click.capture="onClickCapture"
        @dblclick="onDoubleClick"
        @contextmenu="onContextMenu"
        @keydown="onKeydown"
    >
        <!-- Behind the row: the action, uncovered as the row slides left. -->
        <div
            v-if="hasAction && (offset || open)"
            ref="actionLayer"
            class="absolute inset-y-0 right-0 flex items-center justify-end overflow-hidden bg-umber text-canvas"
            :style="{ width: `${Math.max(-offset, 0)}px` }"
            :aria-hidden="!open"
        >
            <button
                type="button"
                class="flex h-full min-w-[88px] flex-col items-center justify-center gap-1 px-3 text-meta font-semibold"
                :class="pastFull && 'w-full'"
                :tabindex="open ? 0 : -1"
                @click.stop="act"
            >
                <Icon :name="actionIcon" class="size-6" />
                {{ actionLabel }}
                <span class="sr-only">{{ label }}</span>
            </button>
        </div>
        <!-- Solid only while moved, so the page's grain shows through the rest of the time. -->
        <div
            class="relative"
            :class="[!dragging && !reduceMotion && 'transition-transform duration-200 ease-out', offset && 'bg-canvas']"
            :style="{ transform: offset ? `translateX(${offset}px)` : undefined }"
        >
            <slot />
        </div>
    </div>
</template>

<script setup>
import { useRoute } from 'vue-router';
import Icon from './Icon.vue';
import { useReminders } from '../reminders';

const route = useRoute();
// How many things are waiting for this person, on the Home tab until they're done.
const { count } = useReminders();

const items = [
    { tab: 'home', to: '/', icon: 'home', label: 'Home' },
    { tab: 'members', to: '/members', icon: 'members', label: 'Members' },
    { tab: 'attendance', to: '/attendance', icon: 'attendance', label: 'Attendance' },
    { tab: 'ministries', to: '/ministries', icon: 'ministries', label: 'Ministries' },
    { tab: 'settings', to: '/settings', icon: 'settings', label: 'Settings' },
];
</script>

<template>
    <nav
        class="fixed inset-x-0 bottom-0 z-30 border-t border-line bg-paper/95 pb-[env(safe-area-inset-bottom)] backdrop-blur"
        aria-label="Main"
    >
        <ul class="mx-auto grid max-w-lg grid-cols-5">
            <li v-for="item in items" :key="item.tab">
                <RouterLink
                    :to="item.to"
                    class="group flex min-w-0 flex-col items-center gap-0.5 pt-2 pb-2.5 text-ink-soft aria-[current=page]:text-brand"
                    :aria-current="route.meta.tab === item.tab ? 'page' : undefined"
                >
                    <span class="relative">
                        <span class="pebble-1 block px-3.5 py-1 group-aria-[current=page]:bg-brand-soft">
                            <Icon :name="item.icon" class="size-6" />
                        </span>
                        <span
                            v-if="item.tab === 'home' && count"
                            class="absolute -top-1 left-1/2 ml-1 grid h-5 min-w-5 place-items-center rounded-full bg-danger px-1 text-[0.75rem] leading-none font-bold text-on-danger tabular-nums"
                        >
                            {{ count > 9 ? '9+' : count }}<span class="sr-only"> to do.</span>
                        </span>
                    </span>
                    <span class="max-w-full truncate px-0.5 text-[0.75rem] font-medium tracking-tight">{{ item.label }}</span>
                </RouterLink>
            </li>
        </ul>
    </nav>
</template>

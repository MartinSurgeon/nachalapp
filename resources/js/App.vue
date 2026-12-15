<script setup>
import { onMounted, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import BottomNav from './components/BottomNav.vue';
import ToastHost from './components/ToastHost.vue';
import { auth, verifySession } from './auth';
import { requestSync, startAutoSync } from './sync';

const route = useRoute();
const router = useRouter();

// Signed out (or the session expired): go to the sign-in screen.
watch(
    () => auth.user,
    (user) => {
        if (!user && !route.meta.guest) router.replace('/login');
    },
);

onMounted(() => {
    startAutoSync();
    if (auth.user) {
        requestSync();
        verifySession();
    }
});
</script>

<template>
    <RouterView v-slot="{ Component }">
        <KeepAlive include="MembersPage">
            <component :is="Component" />
        </KeepAlive>
    </RouterView>
    <BottomNav v-if="auth.user && route.meta.tab" />
    <ToastHost />
</template>

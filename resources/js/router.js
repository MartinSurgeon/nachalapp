import { createRouter, createWebHistory } from 'vue-router';
import { auth, can } from './auth';
import Login from './pages/Login.vue';
import Home from './pages/Home.vue';
import Members from './pages/Members.vue';
import MemberShow from './pages/MemberShow.vue';
import MemberForm from './pages/MemberForm.vue';
import Archived from './pages/Archived.vue';
import Ministries from './pages/Ministries.vue';
import Titles from './pages/Titles.vue';
import Areas from './pages/Areas.vue';
import Services from './pages/Services.vue';
import ServiceShow from './pages/ServiceShow.vue';
import Settings from './pages/Settings.vue';
import Account from './pages/Account.vue';
import ThisPhone from './pages/ThisPhone.vue';
import ProfileForm from './pages/ProfileForm.vue';
import Password from './pages/Password.vue';
import Workers from './pages/Workers.vue';
import Attendance from './pages/Attendance.vue';
import GatheringShow from './pages/GatheringShow.vue';
import Missed from './pages/Missed.vue';
import NotSeen from './pages/NotSeen.vue';
import Messages from './pages/Messages.vue';
import MessageNew from './pages/MessageNew.vue';
import MessageShow from './pages/MessageShow.vue';

// Pages are bundled together (no lazy loading) so every screen is available offline.
const routes = [
    { path: '/login', component: Login, meta: { guest: true } },
    { path: '/', component: Home, meta: { tab: 'home' } },
    { path: '/members', component: Members, meta: { tab: 'members' } },
    { path: '/members/new', component: MemberForm, meta: { can: 'add_members' } },
    { path: '/members/archived', component: Archived, meta: { tab: 'members' } },
    { path: '/members/:id', component: MemberShow, props: true, meta: { tab: 'members' } },
    { path: '/members/:id/edit', component: MemberForm, props: true, meta: { can: 'edit_members' } },
    { path: '/attendance', component: Attendance, meta: { tab: 'attendance' } },
    { path: '/attendance/not-seen', component: NotSeen, meta: { tab: 'attendance' } },
    { path: '/attendance/missed', component: Missed, meta: { tab: 'attendance' } },
    { path: '/attendance/:id', component: GatheringShow, props: true, meta: { tab: 'attendance' } },
    { path: '/ministries', component: Ministries, meta: { tab: 'ministries' } },
    { path: '/titles', component: Titles, meta: { tab: 'ministries' } },
    { path: '/areas', component: Areas, meta: { tab: 'settings' } },
    { path: '/services', component: Services, meta: { can: 'manage', tab: 'attendance' } },
    { path: '/services/:id', component: ServiceShow, props: true, meta: { can: 'manage', tab: 'attendance' } },
    { path: '/settings', component: Settings, meta: { tab: 'settings' } },
    { path: '/settings/account', component: Account, meta: { tab: 'settings' } },
    { path: '/settings/account/edit', component: ProfileForm, meta: { can: 'manage', tab: 'settings' } },
    { path: '/settings/phone', component: ThisPhone, meta: { tab: 'settings' } },
    // The old address, from before Account became part of Settings.
    { path: '/account', redirect: '/settings' },
    { path: '/password', component: Password, meta: { tab: 'settings' } },
    { path: '/workers', component: Workers, meta: { can: 'manage', tab: 'settings' } },
    { path: '/messages', component: Messages, meta: { can: 'send_messages', tab: 'settings' } },
    { path: '/messages/new', component: MessageNew, meta: { can: 'send_messages' } },
    { path: '/messages/:id', component: MessageShow, props: true, meta: { can: 'send_messages', tab: 'settings' } },
    { path: '/:pathMatch(.*)*', redirect: '/' },
];

export const router = createRouter({
    history: createWebHistory(),
    routes,
    scrollBehavior(to, from, saved) {
        // Same page, other details (like opening a photo): stay where you are.
        if (to.path === from.path) return false;
        return saved ?? { top: 0 };
    },
});

router.beforeEach((to) => {
    if (to.meta.guest) {
        return auth.user ? '/' : true;
    }
    if (!auth.user) {
        return { path: '/login', query: to.fullPath === '/' ? {} : { next: to.fullPath } };
    }
    // Signed in with a one-time code: choose a password before anything else.
    if (auth.user.must_set_password) {
        return to.path === '/password' ? true : '/password';
    }
    if (to.meta.can && !can(to.meta.can)) {
        return '/';
    }
    return true;
});

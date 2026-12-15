// Fonts ship with the app (Latin only) so they work offline.
import '@fontsource-variable/sora/wght.css';

import { createApp } from 'vue';
import App from './App.vue';
import { router } from './router';
import './install';
import './theme';
import './titles';

createApp(App).use(router).mount('#app');

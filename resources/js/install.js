import { reactive } from 'vue';

/* Lets the Account screen offer "Install" where the browser supports it. */
export const install = reactive({
    prompt: null,
    installed: window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true,
});

export const isIos =
    /iphone|ipad|ipod/i.test(navigator.userAgent) ||
    (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

window.addEventListener('beforeinstallprompt', (event) => {
    event.preventDefault();
    install.prompt = event;
});

window.addEventListener('appinstalled', () => {
    install.installed = true;
    install.prompt = null;
});

export async function promptInstall() {
    const prompt = install.prompt;
    if (!prompt) return;
    install.prompt = null;
    await prompt.prompt();
}

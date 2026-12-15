import { ref } from 'vue';

/*
  Light or dark. "auto" follows the phone's own setting and changes with it
  (many phones switch to dark at night). The choice is kept on this phone only.
  resources/views/app.blade.php sets the same thing before the page draws, so
  it never flashes the wrong colours.
*/
const KEY = 'nachal.theme';
const BAR = { light: '#f4eff4', dark: '#151016' };

const dark = window.matchMedia('(prefers-color-scheme: dark)');

function stored() {
    const value = localStorage.getItem(KEY);
    return value === 'light' || value === 'dark' ? value : 'auto';
}

export const theme = ref(stored());

function apply() {
    const mode = theme.value === 'auto' ? (dark.matches ? 'dark' : 'light') : theme.value;
    document.documentElement.dataset.theme = mode;
    document.querySelector('meta[name="theme-color"]')?.setAttribute('content', BAR[mode]);
}

/** 'auto', 'light' or 'dark'. */
export function setTheme(value) {
    theme.value = value;
    if (value === 'auto') localStorage.removeItem(KEY);
    else localStorage.setItem(KEY, value);
    apply();
}

dark.addEventListener('change', apply);
apply();

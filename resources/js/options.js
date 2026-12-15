import { computed } from 'vue';
import { getMeta } from './db';
import { useLiveQuery } from './live';
import { DEFAULT_RELATIVES } from './relatives';

// Used until the first sync brings the lists from config/nachal.php.
const DEFAULTS = {
    genders: { male: 'Male', female: 'Female' },
    relatives: DEFAULT_RELATIVES,
    roles: { admin: 'Administrator', worker: 'Worker' },
    phone_country_code: '233',
    missing_after_weeks: 3,
    missed_text: "Hello {name}, we've missed you at Nachal Cathedral these past few weeks. We hope you're well, and we'd love to see you on Sunday. God bless you.",
};

/** The choices for gender, family links and roles, as set on the server. */
export function useOptions() {
    const stored = useLiveQuery(() => getMeta('options'));
    return computed(() => ({ ...DEFAULTS, ...(stored.value ?? {}) }));
}

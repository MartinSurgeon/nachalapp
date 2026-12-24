<script setup>
defineProps({ name: { type: String, required: true } });

// 24px line icons, drawn for Nachal.
const ICONS = {
    home: '<path d="M3.5 10.5 12 3.5l8.5 7"/><path d="M5.5 9v11h5v-6h3v6h5V9"/>',
    members:
        '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.6 3.3-5.5 6.5-5.5s5.7 1.9 6.5 5.5"/><path d="M15.5 4.8a3.5 3.5 0 0 1 0 6.4"/><path d="M18 14.9c1.9.8 3.1 2.5 3.5 5.1"/>',
    ministries: '<circle cx="12" cy="6.5" r="3"/><circle cx="6" cy="16.5" r="3"/><circle cx="18" cy="16.5" r="3"/>',
    account: '<circle cx="12" cy="8" r="4"/><path d="M4 21c1-4.2 4-6.5 8-6.5s7 2.3 8 6.5"/>',
    plus: '<path d="M12 5v14M5 12h14"/>',
    search: '<circle cx="11" cy="11" r="6.5"/><path d="m20 20-4.2-4.2"/>',
    camera:
        '<path d="M4 8.5A1.5 1.5 0 0 1 5.5 7h2.2l1.5-2.5h5.6L16.3 7h2.2A1.5 1.5 0 0 1 20 8.5v9a1.5 1.5 0 0 1-1.5 1.5h-13A1.5 1.5 0 0 1 4 17.5z"/><circle cx="12" cy="12.5" r="3.5"/>',
    back: '<path d="M15 5l-7 7 7 7"/>',
    chevron: '<path d="M9 5l7 7-7 7"/>',
    edit: '<path d="M4 20h4L19 9a2.8 2.8 0 0 0-4-4L4 16z"/><path d="M13.5 6.5l4 4"/>',
    trash: '<path d="M4 7h16M9 7V4.5h6V7M6.5 7l1 13h9l1-13"/>',
    'cloud-off':
        '<path d="M3 3l18 18"/><path d="M8.5 6.3A6 6 0 0 1 17.7 10h.3a4 4 0 0 1 2.6 7"/><path d="M17 19H7a4.5 4.5 0 0 1-1.6-8.7"/>',
    refresh:
        '<path d="M20 11a8 8 0 0 0-14.6-4.5L4 8"/><path d="M4 4v4h4"/><path d="M4 13a8 8 0 0 0 14.6 4.5L20 16"/><path d="M20 20v-4h-4"/>',
    close: '<path d="M6 6l12 12M18 6 6 18"/>',
    check: '<path d="m5 12.5 4.5 4.5L19 7.5"/>',
    // The church's records, kept safe: the nightly backup.
    database:
        '<ellipse cx="12" cy="5.5" rx="7.5" ry="2.5"/><path d="M4.5 5.5v13c0 1.4 3.4 2.5 7.5 2.5s7.5-1.1 7.5-2.5v-13"/><path d="M4.5 12c0 1.4 3.4 2.5 7.5 2.5s7.5-1.1 7.5-2.5"/>',
    alert: '<path d="M10.3 4.9 3.2 17.4a2 2 0 0 0 1.7 3h14.2a2 2 0 0 0 1.7-3L13.7 4.9a2 2 0 0 0-3.4 0z"/><path d="M12 9.5v4.2M12 16.8v.2"/>',
    cake: '<path d="M4 21h16M5 21v-7.5A1.5 1.5 0 0 1 6.5 12h11a1.5 1.5 0 0 1 1.5 1.5V21"/><path d="M5 16c1.5 1 2.5 1 3.5 0s2.5-1 3.5 0 2.5 1 3.5 0 2.5-1 3.5 0"/><path d="M12 12V8.5M12 6c-.8-.8-.8-1.8 0-3 .8 1.2.8 2.2 0 3z"/>',
    pin: '<path d="M12 21s-6.5-5.8-6.5-11a6.5 6.5 0 0 1 13 0c0 5.2-6.5 11-6.5 11z"/><circle cx="12" cy="10" r="2.5"/>',
    clock: '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>',
    download: '<path d="M12 4v11M7 10.5l5 5 5-5M5 20h14"/>',
    // Two people joined by a line: a family link.
    family:
        '<circle cx="6.5" cy="7" r="2.5"/><circle cx="17.5" cy="7" r="2.5"/><path d="M2.5 19c.5-3.4 2-5.5 4-5.5s3.5 2.1 4 5.5M13.5 19c.5-3.4 2-5.5 4-5.5s3.5 2.1 4 5.5"/><path d="M9.5 9.5h5"/>',
    // Stacked bars: arrange into groups.
    group: '<path d="M4 6h16M4 12h10M4 18h6"/>',
    // Sliders: narrow a list down.
    filter: '<path d="M4 7.5h9M19 7.5h1M4 16.5h1M11 16.5h9"/><circle cx="16" cy="7.5" r="2.5"/><circle cx="8" cy="16.5" r="2.5"/>',
    key: '<circle cx="8" cy="15" r="4"/><path d="m11 12 8.5-8.5M16.5 6.5l2.5 2.5M14 9l2 2"/>',
    worker:
        '<circle cx="10" cy="8" r="4"/><path d="M3 21c1-4.2 3.6-6.5 7-6.5 1.4 0 2.6.4 3.7 1.1"/><path d="M18 14v7M14.5 17.5h7"/>',
    // A clipboard with a tick: taking attendance.
    attendance:
        '<rect x="5" y="5" width="14" height="16" rx="1.5"/><rect x="9" y="3" width="6" height="4" rx="1"/><path d="m8.5 13.5 2.5 2.5 4.5-5"/>',
    minus: '<path d="M5 12h14"/>',
    call: '<path d="M5 4.5h3.2l1.6 4-2.1 1.3a10.5 10.5 0 0 0 6.5 6.5l1.3-2.1 4 1.6V19a1.5 1.5 0 0 1-1.5 1.5A15.5 15.5 0 0 1 3.5 6 1.5 1.5 0 0 1 5 4.5z"/>',
    // A speech bubble with a handset: chatting on WhatsApp (drawn plainly, not the brand mark).
    whatsapp:
        '<path d="M4.5 20l1.2-3.8A8.5 8.5 0 1 1 8 18.8z"/><path d="M9.3 8.8h1.4l.7 1.7-.9.6a4.6 4.6 0 0 0 2.6 2.6l.6-.9 1.7.7v1.4a.8.8 0 0 1-.8.8 6.2 6.2 0 0 1-6.1-6.1.8.8 0 0 1 .8-.8z"/>',
    message: '<path d="M4 5.5A1.5 1.5 0 0 1 5.5 4h13A1.5 1.5 0 0 1 20 5.5v9a1.5 1.5 0 0 1-1.5 1.5H10l-4.5 4V16h0A1.5 1.5 0 0 1 4 14.5z"/><path d="M8 9h8M8 12h5"/>',
    mail: '<path d="M4.5 6h15A1.5 1.5 0 0 1 21 7.5v9a1.5 1.5 0 0 1-1.5 1.5h-15A1.5 1.5 0 0 1 3 16.5v-9A1.5 1.5 0 0 1 4.5 6z"/><path d="m3.5 7 8.5 6.5L20.5 7"/>',
    phone: '<path d="M8 3h8a1.5 1.5 0 0 1 1.5 1.5v15A1.5 1.5 0 0 1 16 21H8a1.5 1.5 0 0 1-1.5-1.5v-15A1.5 1.5 0 0 1 8 3z"/><path d="M11 18h2"/>',
    // A box with a lid: taken off the lists but kept.
    archive: '<rect x="3.5" y="4.5" width="17" height="4" rx="1"/><path d="M5 8.5V18a1.5 1.5 0 0 0 1.5 1.5h11A1.5 1.5 0 0 0 19 18V8.5"/><path d="M10 12.5h4"/>',
    // Out of the box again: brought back.
    restore: '<rect x="3.5" y="4.5" width="17" height="4" rx="1"/><path d="M5 8.5V18a1.5 1.5 0 0 0 1.5 1.5h11A1.5 1.5 0 0 0 19 18V8.5"/><path d="M12 17v-5.5M9.5 14 12 11.5l2.5 2.5"/>',
    note: '<path d="M6 3.5h8.5L19 8v11a1.5 1.5 0 0 1-1.5 1.5h-11A1.5 1.5 0 0 1 5 19V5a1.5 1.5 0 0 1 1-1.5z"/><path d="M14 3.5V8h5M8.5 12.5h7M8.5 16h5"/>',
    // Show a password, and hide it again.
    eye: '<path d="M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12z"/><circle cx="12" cy="12" r="3"/>',
    'eye-off':
        '<path d="M9.8 5.8A8.9 8.9 0 0 1 12 5.5c6 0 9.5 6.5 9.5 6.5a16 16 0 0 1-2.6 3.3M6.3 7.3A15.6 15.6 0 0 0 2.5 12S6 18.5 12 18.5a9 9 0 0 0 4.6-1.3"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2M3.5 3.5l17 17"/>',
    lock: '<rect x="5" y="10.5" width="14" height="10" rx="1.5"/><path d="M8 10.5V7.5a4 4 0 0 1 8 0v3"/>',
    copy: '<rect x="8.5" y="8.5" width="11" height="11" rx="2.5"/><path d="M15.5 8.5V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v7.5a2 2 0 0 0 2 2h2.5"/>',
    // A title such as Reverend.
    tag: '<path d="M3.5 12.2V5a1.5 1.5 0 0 1 1.5-1.5h7.2l8.3 8.3a1.5 1.5 0 0 1 0 2.1l-6.4 6.4a1.5 1.5 0 0 1-2.1 0z"/><circle cx="8" cy="8" r="1.4"/>',
    // A cog: the Settings tab.
    settings:
        '<path d="M10.3 3.4a1.75 1.75 0 0 1 3.4 0l.2.9a1.75 1.75 0 0 0 2.6 1.1l.8-.5a1.75 1.75 0 0 1 2.4 2.4l-.5.8a1.75 1.75 0 0 0 1.1 2.6l.9.2a1.75 1.75 0 0 1 0 3.4l-.9.2a1.75 1.75 0 0 0-1.1 2.6l.5.8a1.75 1.75 0 0 1-2.4 2.4l-.8-.5a1.75 1.75 0 0 0-2.6 1.1l-.2.9a1.75 1.75 0 0 1-3.4 0l-.2-.9a1.75 1.75 0 0 0-2.6-1.1l-.8.5a1.75 1.75 0 0 1-2.4-2.4l.5-.8a1.75 1.75 0 0 0-1.1-2.6l-.9-.2a1.75 1.75 0 0 1 0-3.4l.9-.2a1.75 1.75 0 0 0 1.1-2.6l-.5-.8a1.75 1.75 0 0 1 2.4-2.4l.8.5a1.75 1.75 0 0 0 2.6-1.1z"/><circle cx="12" cy="12" r="3"/>',
    // Half light, half dark: light or dark look.
    appearance: '<circle cx="12" cy="12" r="8.5"/><path d="M12 3.5a8.5 8.5 0 0 0 0 17z" fill="currentColor"/>',
    // A phone held upright: this phone.
    device: '<rect x="6.5" y="2.75" width="11" height="18.5" rx="2.25"/><path d="M10.75 18.25h2.5"/>',
    // Out through a door: sign out.
    logout: '<path d="M13.5 4.5H7a1.5 1.5 0 0 0-1.5 1.5v12A1.5 1.5 0 0 0 7 19.5h6.5"/><path d="M10.5 12h10M17 8.5l3.5 3.5-3.5 3.5"/>',
    more: '<circle cx="5.5" cy="12" r="1.25" fill="currentColor"/><circle cx="12" cy="12" r="1.25" fill="currentColor"/><circle cx="18.5" cy="12" r="1.25" fill="currentColor"/>',
};
</script>

<template>
    <svg
        viewBox="0 0 24 24"
        fill="none"
        stroke="currentColor"
        stroke-width="1.75"
        stroke-linecap="round"
        stroke-linejoin="round"
        aria-hidden="true"
        focusable="false"
        v-html="ICONS[name]"
    />
</template>

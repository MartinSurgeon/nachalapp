import { reactive } from 'vue';

/*
  The church's titles (Bishop, Reverend…), kept in memory so any name can be shown with its
  title without a database lookup. titles.js fills it from this device's copy of the directory.
*/
export const titles = reactive(new Map());

export function setTitles(list) {
    titles.clear();
    for (const title of list) titles.set(title.id, title);
}

/** The member's title, or null. */
export function titleOf(member) {
    return member?.title_id ? (titles.get(member.title_id) ?? null) : null;
}

/** What goes before the name: "Rev.", or the whole title when it has no short form. */
export function prefixOf(title) {
    return title ? title.short_name || title.name : '';
}

/*
  Each title keeps one colour everywhere. The server picks it when the title is added (the colour the
  other titles use least) and stores it: Bishop purple, Reverend gold, Pastor blue, Minister Shepherd
  rose, the next one green. Same order as Title::COLOURS. Written out in full so Tailwind finds the classes.
*/
const COLOURS = [
    { text: 'text-brand', badge: 'bg-brand-soft text-brand' },
    { text: 'text-umber', badge: 'bg-marigold-soft text-umber' },
    { text: 'text-slate', badge: 'bg-slate-soft text-slate' },
    { text: 'text-rose', badge: 'bg-rose-soft text-rose' },
    { text: 'text-sage', badge: 'bg-sage-soft text-sage' },
];

export function titleColour(title) {
    return COLOURS[(title?.colour ?? 0) % COLOURS.length];
}

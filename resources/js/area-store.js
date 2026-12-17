import { reactive } from 'vue';

/*
  The church's areas (Adenta, Kasoa…), kept in memory so any list can show where someone lives
  without a database lookup. areas.js fills it from this device's copy of the directory.
*/
export const areas = reactive(new Map());

export function setAreas(list) {
    areas.clear();
    for (const area of list) areas.set(area.id, area);
}

/** The member's area, or null. */
export function areaOf(member) {
    return member?.area_id != null ? (areas.get(member.area_id) ?? null) : null;
}

/**
 * The name of the place where they live, for lists and search: their area's name.
 * A record from before areas (this phone hasn't downloaded them yet) has only the typed place.
 */
export function placeOf(member) {
    if (!member) return '';
    if (member.area_id != null) return areas.get(member.area_id)?.name ?? '';
    return 'area_id' in member ? '' : (member.location?.trim() ?? '');
}

/** How names are compared, as the server does: "East  legon " and "East Legon" are the same. */
export function areaKey(name) {
    return (name ?? '').trim().replace(/\s+/g, ' ').toLowerCase();
}

/** The name as it's kept: spaces at the ends and doubled spaces taken out. */
export function tidyAreaName(name) {
    return (name ?? '').trim().replace(/\s+/g, ' ');
}

const compact = (name) =>
    areaKey(name)
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .replace(/[^a-z0-9]/g, '');

// How many letters differ, counting two swapped letters as one ("Kasoa" and "Kasao").
function distance(a, b) {
    const d = Array.from({ length: a.length + 1 }, (_, i) => [i, ...Array(b.length).fill(0)]);
    for (let j = 1; j <= b.length; j++) d[0][j] = j;
    for (let i = 1; i <= a.length; i++) {
        for (let j = 1; j <= b.length; j++) {
            const cost = a[i - 1] === b[j - 1] ? 0 : 1;
            d[i][j] = Math.min(d[i - 1][j] + 1, d[i][j - 1] + 1, d[i - 1][j - 1] + cost);
            if (i > 1 && j > 1 && a[i - 1] === b[j - 2] && a[i - 2] === b[j - 1]) d[i][j] = Math.min(d[i][j], d[i - 2][j - 2] + 1);
        }
    }
    return d[a.length][b.length];
}

// Whether two names are so close they may be one place typed two ways. Different numbers mean different places.
function nearlySame(nameA, nameB) {
    const a = compact(nameA);
    const b = compact(nameB);
    if (!a || !b) return false;
    if (a.replace(/\D/g, '') !== b.replace(/\D/g, '')) return false;
    const shorter = Math.min(a.length, b.length);
    const limit = shorter >= 8 ? 2 : shorter >= 4 ? 1 : 0;
    return a === b || (limit > 0 && Math.abs(a.length - b.length) <= limit && distance(a, b) <= limit);
}

/** The areas whose names are close to one being typed: "Adentan" finds Adenta. */
export function closeAreas(name, list) {
    return list.filter((area) => nearlySame(name, area.name));
}

/**
 * Pairs of areas whose names are so close they may be one place typed two ways: "Adenta" and
 * "Adentan", "East-Legon" and "East Legon". Names whose numbers differ ("Community 1" and
 * "Community 2") are different places. Each pair lists the area with more people first.
 *
 * @param {Array<{id: number, name: string, people?: Array}>} list
 */
export function lookAlikes(list) {
    const pairs = [];
    for (let i = 0; i < list.length; i++) {
        for (let j = i + 1; j < list.length; j++) {
            if (!nearlySame(list[i].name, list[j].name)) continue;
            const [first, second] = (list[j].people?.length ?? 0) > (list[i].people?.length ?? 0) ? [list[j], list[i]] : [list[i], list[j]];
            pairs.push([first, second]);
        }
    }
    return pairs;
}

/**
 * A Ghana Post GPS digital address written one way, as the server stores it: "ga1234567" and
 * "GA 123 4567" are both "GA-123-4567". Null when it isn't one.
 */
export function normalizeDigitalAddress(text) {
    const compactText = (text ?? '').toUpperCase().replace(/[\s.-]+/g, '');
    const parts = compactText.match(/^([A-Z]{2})(\d{3,4})(\d{4})$/);
    return parts ? `${parts[1]}-${parts[2]}-${parts[3]}` : null;
}

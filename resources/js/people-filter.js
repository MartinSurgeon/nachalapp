import { areaKey, placeOf } from './area-store';
import { AGE_GROUPS, GENDER_TITLES } from './grouping';
import { hasParts, isIn, serviceLabel } from './service-people';
import { ageOn } from './util';

/*
  Narrowing a list of people: by ministry, service, area, age and gender. Several choices in one
  part mean any of them (Choir or Media); choices in different parts must all be true (Choir, and
  lives in Madina). Used by the members list, a service's list and its Add people sheet.

  The choices are kept as text ({ ministry: ['3', 'none'], area: ['12'] }), so they can live in
  the page's address: Back brings the same list, and links like /members?ministry=3 work.
*/
export const FILTER_KEYS = ['ministry', 'service', 'area', 'age', 'gender'];

const TITLES = { ministry: 'Ministry', service: 'Service or church', area: 'Area', age: 'Age', gender: 'Gender' };
const NONE = 'none';
const NONE_LABELS = {
    ministry: 'Not in a ministry',
    service: 'Not on a list yet',
    area: 'No area added',
    age: 'Age not known',
    gender: 'Not set',
};

/** Every part, with nothing chosen. */
export function noFilters() {
    return Object.fromEntries(FILTER_KEYS.map((key) => [key, []]));
}

export function countFilters(filters) {
    return FILTER_KEYS.reduce((n, key) => n + (filters[key]?.length ?? 0), 0);
}

/** From the page's address, whatever is typed there: "3,5", repeated keys, blanks. */
export function filtersFromQuery(query) {
    const filters = noFilters();
    for (const key of FILTER_KEYS) {
        const values = [query[key]].flat().flatMap((v) => String(v ?? '').split(','));
        filters[key] = [...new Set(values.map((v) => v.trim()).filter(Boolean))];
    }
    return filters;
}

/** For the page's address; parts with nothing chosen are left out. */
export function filtersToQuery(filters) {
    return Object.fromEntries(FILTER_KEYS.filter((key) => filters[key]?.length).map((key) => [key, filters[key].join(',')]));
}

/** The choices with one switched on or off. */
export function toggleFilter(filters, key, value) {
    const now = filters[key] ?? [];
    return { ...filters, [key]: now.includes(value) ? now.filter((v) => v !== value) : [...now, value] };
}

function areaValue(member) {
    const place = placeOf(member);
    if (!place) return NONE;
    // A place typed on this phone and not uploaded yet has no id.
    return member.area_id != null ? String(member.area_id) : `~${areaKey(place).replaceAll(',', ' ')}`;
}

/**
 * What the filter needs to know, worked out once for a list of people.
 *
 * @param {Array} members everyone in the list being narrowed
 * @param {{ ministries: Array, services?: Array, usual?: Map, genders?: object, today?: Date }} about
 *        leave services out where filtering by them makes no sense
 */
export function filterIndex(members, { ministries = [], services = [], usual = null, genders = {}, today = new Date() }) {
    const ministryIds = new Set(ministries.map((m) => m.id));
    // Services with a list of their own. One open to everyone would list everyone.
    const listed = services.filter((s) => !s.open && !hasParts(s, services));
    const values = new Map();
    const areaLabels = new Map();
    const orNone = (list) => (list.length ? list : [NONE]);

    for (const m of members) {
        const area = areaValue(m);
        if (area !== NONE) areaLabels.set(area, placeOf(m));
        const age = ageOn(m.date_of_birth, today);
        values.set(m.id, {
            ministry: orNone((m.ministry_ids ?? []).filter((id) => ministryIds.has(id)).map(String)),
            service: orNone(listed.filter((s) => isIn(m, s, usual)).map((s) => String(s.id))),
            area: [area],
            age: [age === null ? NONE : AGE_GROUPS.find((g) => age <= g.max).key],
            gender: [m.gender || NONE],
        });
    }

    const byLabel = (a, b) => a.label.localeCompare(b.label, undefined, { numeric: true, sensitivity: 'base' });
    const choices = {
        ministry: ministries.map((m) => ({ value: String(m.id), label: m.name })).sort(byLabel),
        service: listed.map((s) => ({ value: String(s.id), label: serviceLabel(s, services) })).sort(byLabel),
        area: [...areaLabels].map(([value, label]) => ({ value, label })).sort(byLabel),
        age: AGE_GROUPS.map((g) => ({ value: g.key, label: g.title })),
        gender: [...new Set([...Object.keys(GENDER_TITLES), ...Object.keys(genders)])].map((key) => ({
            value: key,
            label: GENDER_TITLES[key] ?? genders[key],
        })),
    };
    for (const key of FILTER_KEYS) {
        if (choices[key].length) choices[key].push({ value: NONE, label: NONE_LABELS[key] });
    }
    return { values, choices };
}

function passes(values, filters, except = null) {
    return FILTER_KEYS.every((key) => key === except || !filters[key]?.length || filters[key].some((v) => values[key].includes(v)));
}

/** The people who fit every part chosen. */
export function applyFilters(members, filters, index) {
    if (!countFilters(filters)) return members;
    return members.filter((m) => index.values.has(m.id) && passes(index.values.get(m.id), filters));
}

/** Without choices that no longer exist, like a ministry deleted since the link was made. */
export function knownFilters(filters, index) {
    return Object.fromEntries(
        FILTER_KEYS.map((key) => [key, (filters[key] ?? []).filter((v) => index.choices[key].some((c) => c.value === v))]),
    );
}

/**
 * The parts to show, each choice with how many people it would list alongside what's chosen in
 * the other parts. Parts that couldn't narrow anything (everyone has the same answer) are left out.
 */
export function filterSections(members, filters, index) {
    return FILTER_KEYS.map((key) => {
        const counts = new Map();
        const ever = new Set();
        for (const m of members) {
            const values = index.values.get(m.id);
            if (!values) continue;
            const counted = passes(values, filters, key);
            for (const v of values[key]) {
                ever.add(v);
                if (counted) counts.set(v, (counts.get(v) ?? 0) + 1);
            }
        }
        const on = filters[key] ?? [];
        const options = index.choices[key]
            .filter((c) => ever.has(c.value) || on.includes(c.value))
            .map((c) => ({ ...c, count: counts.get(c.value) ?? 0, on: on.includes(c.value) }));
        return { key, title: TITLES[key], options };
    }).filter((s) => s.options.length > 1 || s.options.some((o) => o.on));
}

/** What's chosen, for the chips above the list: [{ key, value, label }]. */
export function chosenFilters(filters, index) {
    return FILTER_KEYS.flatMap((key) =>
        index.choices[key].filter((c) => filters[key]?.includes(c.value)).map((c) => ({ key, value: c.value, label: c.label })),
    );
}

const plain = (text) =>
    (text ?? '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase();

/** Whether every word typed is somewhere in the text, in any order: "mensah ama" finds Ama Mensah. */
export function matchesWords(text, query) {
    const hay = plain(text);
    return plain(query).split(/\s+/).filter(Boolean).every((word) => hay.includes(word));
}

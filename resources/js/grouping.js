import { placeOf } from './area-store';
import { familyGroups } from './relatives';
import { ageOn, byName, monthName, parseBirth } from './util';

/*
  Ways to arrange the members list. Each returns sections of
  { key, title, members }, in the order they should be shown.
*/
export const GROUPINGS = [
    { key: 'name', label: 'Name', hint: 'A to Z, like your phone’s contacts' },
    { key: 'location', label: 'Area', hint: 'Who lives in the same area' },
    { key: 'family', label: 'Family', hint: 'Relatives together, oldest first' },
    { key: 'ministry', label: 'Ministry', hint: 'People in each ministry' },
    { key: 'birthday', label: 'Birthday month', hint: 'Starting with this month' },
    { key: 'age', label: 'Age group', hint: 'Children, teens, young adults, adults, seniors' },
    { key: 'gender', label: 'Gender', hint: 'Men and women' },
];

const normalize = (text) =>
    (text ?? '')
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase();

/** Collect members into sections by a key; members can be listed under more than one key. */
function collect(members, keysOf) {
    const map = new Map();
    for (const member of members) {
        for (const key of keysOf(member)) {
            if (!map.has(key)) map.set(key, []);
            map.get(key).push(member);
        }
    }
    return map;
}

function alphabetical(members) {
    const out = [];
    for (const member of [...members].sort(byName)) {
        const first = normalize(member.first_name?.[0] ?? '').toUpperCase();
        const letter = /[A-Z]/.test(first) ? first : '#';
        if (out.at(-1)?.key !== letter) out.push({ key: letter, title: letter, letter: true, members: [] });
        out.at(-1).members.push(member);
    }
    return out;
}

function byLocation(members) {
    // Grouped by their area. "Madina", "madina " and "MADINA" are the same place, for records
    // from before areas that only have the typed place; the most used spelling is shown.
    const spellings = new Map();
    const map = collect(members, (m) => {
        const place = placeOf(m);
        if (!place) return ['~none'];
        const key = normalize(place).replace(/\s+/g, ' ');
        const counts = spellings.get(key) ?? new Map();
        counts.set(place, (counts.get(place) ?? 0) + 1);
        spellings.set(key, counts);
        return [key];
    });
    const title = (key) => [...spellings.get(key).entries()].sort((a, b) => b[1] - a[1])[0][0];
    return [...map.entries()]
        .filter(([key]) => key !== '~none')
        .map(([key, list]) => ({ key, title: title(key), members: list.sort(byName) }))
        .sort((a, b) => a.title.localeCompare(b.title))
        .concat(map.has('~none') ? [{ key: '~none', title: 'No area added', quiet: true, members: map.get('~none').sort(byName) }] : []);
}

function oldestFirst(a, b) {
    // Someone whose year isn't known ("--12-25") goes with those without a date.
    const year = (m) => (m.date_of_birth && !m.date_of_birth.startsWith('--') ? m.date_of_birth : '9999');
    const da = year(a);
    const db = year(b);
    return da === db ? byName(a, b) : da.localeCompare(db);
}

function byFamily(members, allMembers) {
    // Families are worked out from everyone, so a search still keeps people in their family.
    const familyOf = familyGroups(allMembers);
    const map = collect(members, (m) => [familyOf.has(m.id) ? familyOf.get(m.id) : '~none']);
    const sections = [];
    for (const [key, list] of map) {
        if (key === '~none') continue;
        // Named after the most common last name, e.g. "Mensah family".
        const counts = new Map();
        for (const m of allMembers.filter((p) => familyOf.get(p.id) === key)) {
            counts.set(m.last_name, (counts.get(m.last_name) ?? 0) + 1);
        }
        const names = [...counts.entries()].sort((a, b) => b[1] - a[1] || a[0].localeCompare(b[0])).map(([name]) => name);
        const title = names.length > 1 ? `${names[0]} and ${names[1]} family` : `${names[0]} family`;
        sections.push({ key: `f${key}`, title, members: list.sort(oldestFirst) });
    }
    sections.sort((a, b) => a.title.localeCompare(b.title));
    if (map.has('~none')) {
        sections.push({ key: '~none', title: 'No family linked yet', quiet: true, members: map.get('~none').sort(byName) });
    }
    return sections;
}

function byMinistry(members, ministries) {
    const map = collect(members, (m) => (m.ministry_ids?.length ? m.ministry_ids : ['~none']));
    const sections = ministries
        .filter((g) => map.has(g.id))
        .map((g) => ({ key: `m${g.id}`, title: g.name, members: map.get(g.id).sort(byName) }));
    if (map.has('~none')) {
        sections.push({ key: '~none', title: 'Not in a ministry', quiet: true, members: map.get('~none').sort(byName) });
    }
    return sections;
}

function byBirthday(members, today) {
    const thisMonth = today.getMonth() + 1;
    const map = collect(members, (m) => [parseBirth(m.date_of_birth)?.m ?? '~none']);
    const sections = [];
    for (let i = 0; i < 12; i++) {
        const month = ((thisMonth - 1 + i) % 12) + 1;
        if (!map.has(month)) continue;
        sections.push({
            key: `b${month}`,
            title: i === 0 ? `${monthName(month - 1)} (this month)` : monthName(month - 1),
            members: map.get(month).sort((a, b) => parseBirth(a.date_of_birth).d - parseBirth(b.date_of_birth).d || byName(a, b)),
        });
    }
    if (map.has('~none')) {
        sections.push({ key: '~none', title: 'Birthday not added', quiet: true, members: map.get('~none').sort(byName) });
    }
    return sections;
}

export const AGE_GROUPS = [
    { key: 'child', title: 'Children (up to 12)', max: 12 },
    { key: 'teen', title: 'Teens (13 to 17)', max: 17 },
    { key: 'young', title: 'Young adults (18 to 35)', max: 35 },
    { key: 'adult', title: 'Adults (36 to 59)', max: 59 },
    { key: 'senior', title: 'Seniors (60 and over)', max: Infinity },
];

function byAge(members, today) {
    const map = collect(members, (m) => {
        const age = ageOn(m.date_of_birth, today);
        return [age === null ? '~none' : AGE_GROUPS.find((g) => age <= g.max).key];
    });
    const sections = AGE_GROUPS.filter((g) => map.has(g.key)).map((g) => ({
        key: g.key,
        title: g.title,
        members: map.get(g.key).sort(byName),
    }));
    if (map.has('~none')) {
        sections.push({ key: '~none', title: 'Age not known', quiet: true, members: map.get('~none').sort(byName) });
    }
    return sections;
}

export const GENDER_TITLES = { male: 'Men', female: 'Women' };

function byGender(members, genders) {
    const map = collect(members, (m) => [m.gender ?? '~none']);
    return [...Object.keys(genders), '~none']
        .filter((key) => map.has(key))
        .map((key) => ({
            key,
            title: GENDER_TITLES[key] ?? genders[key] ?? 'Not set',
            quiet: key === '~none',
            members: map.get(key).sort(byName),
        }));
}

export function groupMembers(by, members, { allMembers = members, ministries = [], genders = {}, today = new Date() } = {}) {
    switch (by) {
        case 'location':
            return byLocation(members);
        case 'family':
            return byFamily(members, allMembers);
        case 'ministry':
            return byMinistry(members, ministries);
        case 'birthday':
            return byBirthday(members, today);
        case 'age':
            return byAge(members, today);
        case 'gender':
            return byGender(members, genders);
        default:
            return alphabetical(members);
    }
}

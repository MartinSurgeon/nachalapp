/*
  Family links between people in the church. A link says what the relative is
  to the member ("parent" means the relative is the member's parent). Labels
  follow the relative's gender: a parent shows as Father or Mother.
  The list comes from config/nachal.php on sync; this copy is used until then.
*/
export const DEFAULT_RELATIVES = {
    spouse: { inverse: 'spouse', male: 'Husband', female: 'Wife', close: true },
    parent: { inverse: 'child', male: 'Father', female: 'Mother', close: true },
    child: { inverse: 'parent', male: 'Son', female: 'Daughter', close: true },
    sibling: { inverse: 'sibling', male: 'Brother', female: 'Sister', close: true },
    grandparent: { inverse: 'grandchild', male: 'Grandfather', female: 'Grandmother', close: false },
    grandchild: { inverse: 'grandparent', male: 'Grandson', female: 'Granddaughter', close: false },
    aunt_uncle: { inverse: 'niece_nephew', male: 'Uncle', female: 'Aunt', close: false },
    niece_nephew: { inverse: 'aunt_uncle', male: 'Nephew', female: 'Niece', close: false },
    cousin: { inverse: 'cousin', male: 'Cousin', female: 'Cousin', close: false },
    parent_in_law: { inverse: 'child_in_law', male: 'Father-in-law', female: 'Mother-in-law', close: false },
    child_in_law: { inverse: 'parent_in_law', male: 'Son-in-law', female: 'Daughter-in-law', close: false },
    sibling_in_law: { inverse: 'sibling_in_law', male: 'Brother-in-law', female: 'Sister-in-law', close: false },
    guardian: { inverse: 'ward', male: 'Guardian', female: 'Guardian', close: false },
    ward: { inverse: 'guardian', male: 'Ward', female: 'Ward', close: false },
};

// Words used when the relative's gender doesn't settle it.
const NEUTRAL = {
    spouse: 'Spouse',
    parent: 'Parent',
    child: 'Child',
    sibling: 'Sibling',
    grandparent: 'Grandparent',
    grandchild: 'Grandchild',
    aunt_uncle: 'Aunt or uncle',
    niece_nephew: 'Niece or nephew',
    cousin: 'Cousin',
    parent_in_law: 'Parent-in-law',
    child_in_law: 'Child-in-law',
    sibling_in_law: 'Sibling-in-law',
    guardian: 'Guardian',
    ward: 'Ward',
};

export function inverseOf(kind, kinds = DEFAULT_RELATIVES) {
    return kinds[kind]?.inverse ?? kind;
}

/** "Wife", "Father", "Cousin"... for a relative of the given gender. */
export function relativeLabel(kind, gender, kinds = DEFAULT_RELATIVES) {
    return kinds[kind]?.[gender] ?? NEUTRAL[kind] ?? kind;
}

/**
 * The choices shown when adding a relative: each gendered word on its own
 * (Husband, Wife, Father, Mother...) so people pick the word they'd say.
 * Close family first.
 */
export function relativeChoices(kinds = DEFAULT_RELATIVES) {
    const choices = [];
    for (const [kind, info] of Object.entries(kinds)) {
        if (info.male === info.female) {
            choices.push({ kind, gender: null, label: info.male, close: info.close });
        } else {
            choices.push({ kind, gender: 'male', label: info.male, close: info.close });
            choices.push({ kind, gender: 'female', label: info.female, close: info.close });
        }
    }
    return {
        close: choices.filter((c) => c.close),
        more: choices.filter((c) => !c.close),
    };
}

const ORDER = Object.keys(DEFAULT_RELATIVES);

/** Sort links the way a family is usually described: spouse, parents, children, siblings, then the rest. */
export function sortLinks(links) {
    return [...links].sort((a, b) => ORDER.indexOf(a.kind) - ORDER.indexOf(b.kind));
}

/**
 * Families: groups of people connected through family links (spouse, parent,
 * child, in-laws...). Returns a Map from member id to a family number.
 */
export function familyGroups(members) {
    const byId = new Map(members.map((m) => [m.id, m]));
    const familyOf = new Map();
    let next = 0;
    for (const member of members) {
        if (familyOf.has(member.id) || !(member.relatives ?? []).length) continue;
        const family = next++;
        const stack = [member.id];
        while (stack.length) {
            const id = stack.pop();
            if (familyOf.has(id)) continue;
            familyOf.set(id, family);
            for (const link of byId.get(id)?.relatives ?? []) {
                if (byId.has(link.member_id) && !familyOf.has(link.member_id)) stack.push(link.member_id);
            }
        }
    }
    return familyOf;
}

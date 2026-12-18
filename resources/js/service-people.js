/*
  Who is on which service's list: plain functions, without the phone's storage, so the
  attendance reports can use them (and be tried out on their own). See services.js.

  Nobody has to be sorted into a service first: people choose their service, and switch. So a
  service's list is everyone it is open to (all, for a Midweek service), the people put in it
  (on the member form or the service's page, through a ministry too), and the people the app
  learned come to it: those marked there on one of their last few visits.
*/

/** How many of someone's latest visits decide where they usually come. */
export const USUAL_VISITS = 6;

export function partsOf(service, services) {
    return services.filter((s) => s.parent_id === service.id).sort(byServiceName);
}

export function hasParts(service, services) {
    return services.some((s) => s.parent_id === service.id);
}

export function byServiceName(a, b) {
    return a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' });
}

/** "K church" alone, or "Saved Church · K church" when it is a part. */
export function serviceLabel(service, services) {
    if (!service) return '';
    const parent = service.parent_id ? services.find((s) => s.id === service.parent_id) : null;
    return parent ? `${parent.name} · ${service.name}` : service.name;
}

/**
 * Where each person usually comes, learned from attendance: the services and churches of their
 * last few visits. A Map of member id to a Set of service ids. Ministry meetings, one-off events
 * and services deleted since are left out. Someone who stops coming keeps their places, so the
 * list they used to be on still expects them; someone who moves to another service drops off
 * the old one after a few visits.
 */
export function usualServices(gatherings, services, visits = USUAL_VISITS) {
    const known = new Set(services.map((s) => s.id));
    const lists = gatherings
        .filter((g) => g.service_id && !g.ministry_id && known.has(g.service_id))
        .sort((a, b) => b.held_on.localeCompare(a.held_on));
    const usual = new Map();
    const seen = new Map();
    for (const g of lists) {
        for (const id of g.present_ids ?? []) {
            const times = seen.get(id) ?? 0;
            if (times >= visits) continue;
            seen.set(id, times + 1);
            if (!usual.has(id)) usual.set(id, new Set());
            usual.get(id).add(g.service_id);
        }
    }
    return usual;
}

/** Whether this member was put in this service: by hand, or through one of its ministries. */
export function isChosen(member, service) {
    if (!service) return false;
    if (member.service_ids?.includes(service.id)) return true;
    return (service.ministry_ids ?? []).some((id) => member.ministry_ids?.includes(id));
}

/**
 * Whether this member is on this service's list (not counting a church's parts): it is open to
 * everyone, they were put in it, or (given what usualServices learned) they usually come to it.
 */
export function isIn(member, service, usual = null) {
    if (!service) return false;
    if (service.open) return true;
    if (isChosen(member, service)) return true;
    return Boolean(usual?.get(member.id)?.has(service.id));
}

/** Whether this member is in this service, or in any part of it. */
export function isInAny(member, service, services, usual = null) {
    if (isIn(member, service, usual)) return true;
    return partsOf(service, services).some((part) => isIn(member, part, usual));
}

/**
 * The services and churches someone is on the list of, for their page and the member form.
 * Each has its label, and `chosen`: put in by hand or through a ministry (otherwise learned).
 * Open ones, which list everyone, are left out.
 */
export function servicesOf(member, services, usual = null) {
    return services
        .filter((s) => !hasParts(s, services) && !s.open && isIn(member, s, usual))
        .map((s) => ({ ...s, label: serviceLabel(s, services), chosen: isChosen(member, s) }))
        .sort((a, b) => a.label.localeCompare(b.label));
}

/*
  Who is on which service's list: plain functions, without the phone's storage, so the
  attendance reports can use them (and be tried out on their own). See services.js.
*/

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

/** Whether this member is on this service's list (not counting a church's parts). */
export function isIn(member, service) {
    if (!service) return false;
    if (service.open) return true;
    if (member.service_ids?.includes(service.id)) return true;
    return (service.ministry_ids ?? []).some((id) => member.ministry_ids?.includes(id));
}

/** Whether this member is in this service, or in any part of it. */
export function isInAny(member, service, services) {
    if (isIn(member, service)) return true;
    return partsOf(service, services).some((part) => isIn(member, part));
}

/** The services and churches someone is in, as labels: for their page. */
export function servicesOf(member, services) {
    return services
        .filter((s) => !hasParts(s, services) && !s.open && isIn(member, s))
        .map((s) => ({ ...s, label: serviceLabel(s, services) }))
        .sort((a, b) => a.label.localeCompare(b.label));
}

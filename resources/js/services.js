import { db } from './db';
import { http } from './api';
import { auth, can } from './auth';
import { requestSync } from './sync';

/*
  Services and churches inside Nachal: First service, Midweek service, Saved Church with its
  parts J, K and I church. An administrator sets them up (online only); every phone keeps a copy.

  A service's people: everyone, when it is open; otherwise the people put in it (each member's
  service_ids), everyone in the ministries put in it (its ministry_ids), and the people who
  usually come to it, learned from attendance (service-people.js). A church with parts has no
  list of its own: each part has one, and the church shows them together.

  Who marks it: administrators, its ushers, and the ushers of the church it is part of.
  When: at any time, or, once it has days and times, from an hour before it starts until it ends,
  unless someone allowed keeps it open longer (service-times.js).
*/

export {
    USUAL_VISITS,
    byServiceName,
    hasParts,
    isChosen,
    isIn,
    isInAny,
    lastVisits,
    partsOf,
    serviceLabel,
    servicesOf,
    usualServices,
    visitsUntilOff,
} from './service-people';
import { byServiceName, partsOf, serviceLabel } from './service-people';

/** Whether the signed-in person may mark this service's lists. */
export function canMarkService(service, services, user = auth.user) {
    if (!service || !user) return false;
    if (can('manage')) return true;
    const ushers = (s) => (s?.ushers ?? []).some((u) => u.id === user.id);
    if (ushers(service)) return true;
    const parent = service.parent_id ? services.find((s) => s.id === service.parent_id) : null;
    return ushers(parent);
}

/**
 * Whether the signed-in person may keep this service's lists open after their end time:
 * administrators, and people allowed to ("Keep attendance open longer") who mark it.
 */
export function canKeepOpen(service, services, user = auth.user) {
    if (!service || !user) return false;
    if (can('manage')) return true;
    return can('keep_open') && canMarkService(service, services, user);
}

/**
 * The lists the signed-in person may start, as groups for the "Take attendance" sheet:
 * [{ service, parts: [] }] for a church with parts, [{ service }] for one without.
 * A church with parts appears when any of its parts may be marked.
 */
export function markableServices(services) {
    const tops = services.filter((s) => !s.parent_id).sort(byServiceName);
    const out = [];
    for (const top of tops) {
        const parts = partsOf(top, services);
        if (parts.length) {
            const mine = parts.filter((p) => canMarkService(p, services));
            if (mine.length) out.push({ service: top, parts: mine });
        } else if (canMarkService(top, services)) {
            out.push({ service: top, parts: [] });
        }
    }
    return out;
}

/**
 * Whether the signed-in person may mark this list. A service's list: its ushers. A ministry's
 * meeting: its leaders who may take attendance. Anything else (a one-off, or a list from before
 * services): administrators.
 */
export function canMarkGathering(gathering, services) {
    if (!gathering || !auth.user) return false;
    if (can('manage')) return true;
    if (gathering.service_id) {
        return canMarkService(services.find((s) => s.id === gathering.service_id), services);
    }
    if (gathering.ministry_id) {
        return Boolean(auth.user.scoped) && can('take_attendance') && (auth.user.ministry_ids ?? []).includes(gathering.ministry_id);
    }
    return false;
}

/** The ministries whose meetings the signed-in person may start lists for. */
export function markableMinistries(ministries) {
    if (can('manage')) return ministries;
    if (auth.user?.scoped && can('take_attendance')) {
        return ministries.filter((m) => (auth.user.ministry_ids ?? []).includes(m.id));
    }
    return [];
}

/** Which services a worker or leader ushers at: for the Workers page and Account. */
export function ushersAt(userId, services) {
    return services
        .filter((s) => (s.ushers ?? []).some((u) => u.id === userId))
        .map((s) => serviceLabel(s, services))
        .sort();
}

// Changes go straight to the server (they need a connection), then into this phone's copy.

export async function createService(fields) {
    const { data } = await http.post('/services', fields);
    await db.services.put(data.service);
    requestSync();
    return data.service;
}

export async function updateService(id, fields) {
    const { data } = await http.put(`/services/${id}`, fields);
    await db.services.put(data.service);
    requestSync();
    return data.service;
}

/** Put people in a service, or take them out. Their copies on this phone change at once. */
export async function changePeople(service, { add = [], remove = [] }) {
    const { data } = await http.post(`/services/${service.id}/people`, { add, remove });
    await db.transaction('rw', db.services, db.members, async () => {
        await db.services.put(data.service);
        const people = await db.members.bulkGet([...add, ...remove]);
        for (const m of people.filter(Boolean)) {
            const ids = new Set(m.service_ids ?? []);
            if (add.includes(m.id)) ids.add(service.id);
            else ids.delete(service.id);
            await db.members.update(m.id, { service_ids: [...ids].sort((a, b) => a - b) });
        }
    });
    requestSync();
    return data.service;
}

export async function deleteService(id) {
    await http.delete(`/services/${id}`);
    await db.transaction('rw', db.services, db.members, async () => {
        await db.services.delete(id);
        await db.members
            .filter((m) => (m.service_ids ?? []).includes(id))
            .modify((m) => {
                m.service_ids = m.service_ids.filter((x) => x !== id);
            });
    });
    requestSync();
}

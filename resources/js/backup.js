import { addDays, formatDate, localYmd, todayYmd } from './util';

/*
  What an administrator is told about the nightly backup, worked out from what the server said at the
  last sync (see app/Support/Backups.php). "Late" is measured on the server's clock at that sync, so a
  phone that has been offline for a week doesn't raise a false alarm.
*/
const HOUR = 3_600_000;
const LATE = 36 * HOUR;

const ASK_SERVER = 'Whoever looks after the server should check, in cPanel under Cron Jobs, that the line from step 12 of the setup guide is there.';

/** "2:00 am" from "02:00". */
export function clockTime(hhmm = '02:00') {
    const [h, m] = String(hhmm).split(':').map(Number);
    return `${h % 12 || 12}:${String(m || 0).padStart(2, '0')} ${h < 12 ? 'am' : 'pm'}`;
}

/** "today at 2:00 am", "yesterday at 2:00 am", "on 14 December 2026 at 2:00 am". */
function when(iso, today) {
    const ymd = localYmd(iso);
    const day = ymd === today ? 'today' : ymd === addDays(today, -1) ? 'yesterday' : `on ${formatDate(ymd)}`;
    const date = new Date(iso);
    return `${day} at ${clockTime(`${date.getHours()}:${date.getMinutes()}`)}`;
}

/**
 * @param {object|null|undefined} status  what the last sync said, or nothing for anyone but administrators
 * @returns {{ ok: boolean, title: string, detail: string, error?: string } | null}
 */
export function backupReport(status, today = todayYmd()) {
    if (!status) return null;

    const nightly = clockTime(status.time);
    const checked = Date.parse(status.checked_at ?? '') || Date.now();

    if (status.error) {
        const detail =
            status.failed_part === 'photos' && status.last_at
                ? `The database was copied ${when(status.last_at, today)}, but the copy of the member photos didn't work.`
                : status.last_at
                  ? `The last good copy is from ${when(status.last_at, today)}.`
                  : 'There is no good copy yet.';
        return {
            ok: false,
            title: status.failed_part === 'photos' ? "The photos couldn't be backed up" : "The last backup didn't work",
            detail: `${detail} Show this message to whoever looks after the server:`,
            error: status.error,
        };
    }

    if (status.last_at && checked - Date.parse(status.last_at) > LATE) {
        return {
            ok: false,
            title: `No backup since ${formatDate(localYmd(status.last_at))}`,
            detail: `The app should copy the database every night at ${nightly}. ${ASK_SERVER}`,
        };
    }

    if (status.last_at) {
        return {
            ok: true,
            title: `Backed up ${when(status.last_at, today)}`,
            detail: `A copy of the database is made every night at ${nightly} and kept for ${status.keep_days} days${status.photos ? ', with the member photos whenever they change' : ''}.`,
        };
    }

    if (checked - Date.parse(status.since) > LATE) {
        return {
            ok: false,
            title: 'No backup has been made yet',
            detail: `The app should copy the database every night at ${nightly}, but the server hasn't started it. ${ASK_SERVER}`,
        };
    }

    return {
        ok: true,
        title: `The first backup is made tonight at ${nightly}`,
        detail: `After that, a copy of the database is made every night and kept for ${status.keep_days} days.`,
    };
}

import { prefixOf, titleOf } from './title-store';

/** A random id for a new member. randomUUID needs HTTPS, so fall back when it's missing. */
export function uuid() {
    if (globalThis.crypto?.randomUUID) return crypto.randomUUID();
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = [...bytes].map((b) => b.toString(16).padStart(2, '0')).join('');
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

/** A stable small number from a string: picks each person's pebble shape and colour. */
export function hash(text = '') {
    let h = 0;
    for (const char of text) h = (h * 31 + char.charCodeAt(0)) | 0;
    return Math.abs(h);
}

/** "Kwame Mensah": the name alone, for sorting and initials. */
export function plainName(member) {
    return `${member?.first_name ?? ''} ${member?.last_name ?? ''}`.trim();
}

/** "Rev. Kwame Mensah": the name with the short form of their title, as shown to people. */
export function fullName(member) {
    const prefix = prefixOf(titleOf(member));
    return prefix ? `${prefix} ${plainName(member)}` : plainName(member);
}

export function initials(member) {
    return `${member?.first_name?.[0] ?? ''}${member?.last_name?.[0] ?? ''}`.toUpperCase();
}

const MONTHS = [
    'January', 'February', 'March', 'April', 'May', 'June',
    'July', 'August', 'September', 'October', 'November', 'December',
];

export function monthName(index) {
    return MONTHS[index];
}

/** "1988-03-12" → { y: 1988, m: 3, d: 12 }. Dates stay plain text to avoid time zone shifts. */
export function parseDate(ymd) {
    if (!ymd) return null;
    const [y, m, d] = ymd.split('-').map(Number);
    return y && m && d ? { y, m, d } : null;
}

/**
 * A date of birth: "1988-12-25" → { y: 1988, m: 12, d: 25 }. "--12-25" is a birthday whose year
 * isn't known (the way ISO 8601 writes a date without a year) → { y: null, m: 12, d: 25 }.
 */
export function parseBirth(value) {
    const noYear = /^--(\d{2})-(\d{2})$/.exec(value ?? '');
    if (noYear) return { y: null, m: Number(noYear[1]), d: Number(noYear[2]) };
    return parseDate(value);
}

/** "25 December 1988", or "25 December" when the year isn't known. */
export function formatBirth(value) {
    const p = parseBirth(value);
    return p ? `${p.d} ${MONTHS[p.m - 1]}${p.y ? ` ${p.y}` : ''}` : '';
}

/** Day, month and (maybe) year back into "1988-12-25" or "--12-25". */
export function birthValue(year, month, day) {
    const two = (n) => String(n).padStart(2, '0');
    if (!month || !day) return '';
    return year ? `${year}-${two(month)}-${two(day)}` : `--${two(month)}-${two(day)}`;
}

/** How many days the month has: 29 for February when the year isn't known. */
export function daysInMonth(month, year) {
    return new Date(Date.UTC(year || 2000, month, 0)).getUTCDate();
}

export function formatDate(ymd) {
    const p = parseDate(ymd);
    return p ? `${p.d} ${MONTHS[p.m - 1]} ${p.y}` : '';
}

export function ageOn(ymd, today = new Date()) {
    const p = parseDate(ymd);
    if (!p) return null;
    const month = today.getMonth() + 1;
    let age = today.getFullYear() - p.y;
    if (month < p.m || (month === p.m && today.getDate() < p.d)) age--;
    return age;
}

export function weekday(y, m, d) {
    return new Date(y, m - 1, d).toLocaleDateString('en-GB', { weekday: 'long' });
}

export function todayYmd() {
    const now = new Date();
    const pad = (n) => String(n).padStart(2, '0');
    return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
}

/** A server time such as "2026-12-03T14:05:00+00:00" as this phone's calendar date, "2026-12-03". */
export function localYmd(iso) {
    const date = iso ? new Date(iso) : null;
    if (!date || Number.isNaN(date.getTime())) return '';
    const pad = (n) => String(n).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

export function timeAgo(iso, now = Date.now()) {
    if (!iso) return 'never';
    const seconds = Math.round((now - new Date(iso).getTime()) / 1000);
    if (seconds < 45) return 'just now';
    const minutes = Math.round(seconds / 60);
    if (minutes < 60) return `${minutes} minute${minutes === 1 ? '' : 's'} ago`;
    const hours = Math.round(minutes / 60);
    if (hours < 24) return `${hours} hour${hours === 1 ? '' : 's'} ago`;
    const days = Math.round(hours / 24);
    return `${days} day${days === 1 ? '' : 's'} ago`;
}

export function people(count) {
    if (count === 0) return 'No one yet';
    return count === 1 ? '1 person' : `${count} people`;
}

/** "First service", "First and K church" style: "A, B and C". */
export function joinList(items) {
    return items.length < 2 ? items.join('') : `${items.slice(0, -1).join(', ')} and ${items.at(-1)}`;
}

/** Alphabetical by name; titles don't count, so Rev. Kwame sorts under K. */
export function byName(a, b) {
    return plainName(a).localeCompare(plainName(b), undefined, { sensitivity: 'base' });
}

/** Go back if there is somewhere to go back to in this app, otherwise to the fallback. */
export function goBack(router, fallback) {
    if (window.history.state?.back) router.back();
    else router.replace(fallback);
}

/** "2026-12-14" plus some days, as "YYYY-MM-DD" (calendar dates, no time zone shifts). */
export function addDays(ymd, days) {
    const p = parseDate(ymd);
    const date = new Date(Date.UTC(p.y, p.m - 1, p.d + days));
    return date.toISOString().slice(0, 10);
}

/** Whole days from one date to another. */
export function daysBetween(fromYmd, toYmd) {
    const a = parseDate(fromYmd);
    const b = parseDate(toYmd);
    return Math.round((Date.UTC(b.y, b.m - 1, b.d) - Date.UTC(a.y, a.m - 1, a.d)) / 86_400_000);
}

/** "Sunday 14 December", with the year only when it isn't this year. */
export function dayAndDate(ymd, today = todayYmd()) {
    const p = parseDate(ymd);
    if (!p) return '';
    const year = p.y === parseDate(today).y ? '' : ` ${p.y}`;
    return `${weekday(p.y, p.m, p.d)} ${p.d} ${monthName(p.m - 1)}${year}`;
}

/** "today", "yesterday", "5 days ago", "3 weeks ago", "2 months ago". */
export function daysAgo(ymd, today = todayYmd()) {
    const days = daysBetween(ymd, today);
    if (days <= 0) return 'today';
    if (days === 1) return 'yesterday';
    if (days < 14) return `${days} days ago`;
    if (days < 60) return `${Math.floor(days / 7)} weeks ago`;
    return `${Math.floor(days / 30)} months ago`;
}

import { http } from './api';

/*
  Text messages, sent from the church's SMSOnlineGH account. Online only: the
  phone chooses the people from its copy of the directory, and the server
  looks up their numbers and sends.
*/

/** { sms: { configured, test, sender, max_parts }, birthday: { enabled, text, time }, messages: [...] } */
export async function loadMessages() {
    const { data } = await http.get('/messages');
    return data;
}

export async function loadMessage(id) {
    const { data } = await http.get(`/messages/${id}`);
    return data.message;
}

/** { balance: { amount, currency } | null, error? } */
export async function loadBalance() {
    const { data } = await http.get('/messages/balance');
    return data;
}

/**
 * The id is made on the phone when the message is written. Sending again with the
 * same id (after a dropped connection) returns the first send instead of texting
 * everyone twice.
 */
export async function sendMessage(id, fields) {
    const { data } = await http.post(`/messages/${id}`, fields, { timeout: 180000 });
    return data.message;
}

export async function saveBirthday(fields) {
    const { data } = await http.put('/messages/birthday', fields);
    return data.birthday;
}

/** "GH₵120.50", or "1,200 texts" for an account that counts texts. */
export function formatBalance(balance) {
    if (!balance) return '';
    if (!balance.currency) return `${Math.floor(balance.amount).toLocaleString('en-GB')} texts`;
    try {
        return new Intl.NumberFormat('en-GH', { style: 'currency', currency: balance.currency }).format(balance.amount);
    } catch {
        return `${balance.currency} ${balance.amount.toFixed(2)}`;
    }
}

/** "Monday 15 December, 9:41", with the year when it isn't this year. */
export function sentAt(iso) {
    const date = new Date(iso);
    const sameYear = date.getFullYear() === new Date().getFullYear();
    const day = date.toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long', ...(sameYear ? {} : { year: 'numeric' }) });
    const time = date.toLocaleTimeString('en-GB', { hour: 'numeric', minute: '2-digit' });
    return `${day.replace(',', '')}, ${time}`;
}

export function statusLine(message) {
    if (message.status === 'sending') return 'Still sending';
    if (message.status === 'failed') return 'Not sent';
    const sent = `Sent to ${message.sent_count === 1 ? '1 person' : `${message.sent_count} people`}`;
    return message.failed_count ? `${sent}, ${message.failed_count} not reached` : sent;
}

/**
 * Puts {name} where the cursor is in a message box, with a space before it when
 * needed, and leaves the cursor after it.
 */
export function insertName(textarea, text, NAME) {
    const start = textarea?.selectionStart ?? text.length;
    const end = textarea?.selectionEnd ?? text.length;
    const before = text.slice(0, start);
    const insert = (before && !/\s$/.test(before) ? ' ' : '') + NAME;
    const next = before + insert + text.slice(end);
    requestAnimationFrame(() => {
        textarea?.focus();
        textarea?.setSelectionRange(before.length + insert.length, before.length + insert.length);
    });
    return next;
}

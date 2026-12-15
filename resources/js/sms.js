/*
  How long a text message is, in the units phone networks charge for: the same
  rules as app/Support/Sms/SmsText.php, so the counter on the phone matches
  what the server sends.

  Plain letters (the GSM alphabet) fit 160 to a text, or 153 a part when a
  message is split. One character outside it, such as ɛ, ɔ or an emoji, turns
  the whole message into Unicode: 70 to a text, or 67 a part.
*/

import { prefixOf, titleOf } from './title-store';

/** Written in a message, it becomes each person's first name, with their title if they have one. */
export const NAME = '{name}';

const GSM_BASIC =
    '@£$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&\'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà';

// These take two characters' room each.
const GSM_EXTENDED = '^{}\\[~]|€\f';

const PLAIN = [
    [/[‘’‚′]/g, "'"],
    [/[“”„″]/g, '"'],
    [/[–—−]/g, '-'],
    [/…/g, '...'],
    [/[   ]/g, ' '],
    [/\r\n/g, '\n'],
    [/\t/g, ' '],
    // Characters a text can't carry at all.
    [/[\u0000-\u0008\u000B\u000E-\u001F\u007F​-‍﻿]/g, ''],
];

/** Phone keyboards type curly quotes and long dashes; plain ones keep a text in the cheaper alphabet. */
export function tidy(text = '') {
    let out = text;
    for (const [pattern, plain] of PLAIN) out = out.replace(pattern, plain);
    return out.trim();
}

export function isGsm(text = '') {
    for (const char of text) {
        if (!GSM_BASIC.includes(char) && !GSM_EXTENDED.includes(char)) return false;
    }
    return true;
}

/** { unicode, length, parts, perPart } */
export function measure(text = '', forceUnicode = false) {
    const unicode = forceUnicode || !isGsm(text);
    let length = 0;
    let single = 160;
    let part = 153;
    if (unicode) {
        length = text.length; // UTF-16 units, so an emoji takes two
        single = 70;
        part = 67;
    } else {
        for (const char of text) length += GSM_EXTENDED.includes(char) ? 2 : 1;
    }
    const parts = length === 0 ? 0 : length <= single ? 1 : Math.ceil(length / part);
    return { unicode, length, parts, perPart: length <= single ? single : part };
}

export const usesName = (text = '') => text.includes(NAME);

export const forPerson = (text, firstName) => text.split(NAME).join(firstName);

/** How a text greets someone: "Rev. Kwame" with a title, else "Kwame". Mirrors Member::greetingName. */
export function firstNameOf(member) {
    const first = member.first_name?.trim() || 'friend';
    const prefix = prefixOf(titleOf(member));
    return prefix ? `${prefix} ${first}` : first;
}

/** A message with {name} filled in for one person, e.g. to open in WhatsApp. */
export const textFor = (text, member) => forPerson(tidy(text), firstNameOf(member));

/**
 * Who a message reaches: members with a phone number, a number shared by two
 * members (a family phone) once. Mirrors Texter::recipients on the server.
 */
export function plan(body, members) {
    const seen = new Set();
    const people = [];
    let noPhone = 0;
    for (const member of members) {
        if (!member.phone) {
            noPhone += 1;
            continue;
        }
        if (seen.has(member.phone)) continue;
        seen.add(member.phone);
        people.push({ member, name: firstNameOf(member) });
    }

    const text = tidy(body);
    const copies = usesName(text) ? people.map((p) => forPerson(text, p.name)) : [text];
    const unicode = copies.some((copy) => !isGsm(copy));
    const measured = copies.map((copy) => measure(copy, unicode));
    // Before anyone is chosen, count with a typical name.
    const longest = measured.length
        ? measured.reduce((a, b) => (b.length > a.length ? b : a))
        : measure(forPerson(text, 'Abena'), unicode);
    const each = usesName(text) ? measured.map((m) => m.parts) : people.map(() => longest.parts);

    return {
        text,
        people,
        noPhone,
        unicode,
        longest, // the longest copy, for the counter
        texts: each.reduce((sum, n) => sum + n, 0), // credit used, about
        mostParts: Math.max(0, ...each, text ? longest.parts : 0),
    };
}

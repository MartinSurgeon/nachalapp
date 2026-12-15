/*
  Phone numbers, the same way the server reads them (app/Support/PhoneNumber.php),
  so a number typed offline is stored exactly as the server would store it.
  "024 123 4567", "+233 24 123 4567" and "00233241234567" all become +233241234567.
*/
export const DEFAULT_COUNTRY_CODE = '233';

/** Any common way of typing a number → "+233241234567", or null if it isn't one. */
export function normalizePhone(input, countryCode = DEFAULT_COUNTRY_CODE) {
    const raw = String(input ?? '').trim().replaceAll('(0)', '');
    if (!raw || /[a-z]/i.test(raw)) return null;

    const international = raw.startsWith('+');
    let digits = raw.replace(/\D+/g, '');

    if (!international) {
        if (digits.startsWith('00')) digits = digits.slice(2);
        else if (digits.startsWith('0')) digits = countryCode + digits.slice(1);
        else if (!(digits.startsWith(countryCode) && digits.length > 10)) digits = countryCode + digits;
    }
    if (digits.startsWith(`${countryCode}0`)) digits = countryCode + digits.slice(countryCode.length + 1);
    if (digits.startsWith(countryCode) && digits.length - countryCode.length < 7) return null;

    return digits.length >= 8 && digits.length <= 15 ? `+${digits}` : null;
}

/** "+233241234567" → "024 123 4567". Numbers from other countries stay as they are. */
export function displayPhone(e164, countryCode = DEFAULT_COUNTRY_CODE) {
    if (!e164) return '';
    const prefix = `+${countryCode}`;
    if (!e164.startsWith(prefix)) return e164;
    const local = `0${e164.slice(prefix.length)}`;
    return local.length === 10 ? `${local.slice(0, 3)} ${local.slice(3, 6)} ${local.slice(6)}` : local;
}

/**
 * Links that open the phone's dialler, messages app and WhatsApp. With a
 * message, the messages app and WhatsApp open with it already typed, ready to
 * change before sending. ("?&body=" is the form both Android and iPhone read.)
 */
export function contactLinks(e164, message = '') {
    if (!e164) return null;
    const text = message ? encodeURIComponent(message) : '';
    return {
        call: `tel:${e164}`,
        text: text ? `sms:${e164}?&body=${text}` : `sms:${e164}`,
        whatsapp: text ? `https://wa.me/${e164.slice(1)}?text=${text}` : `https://wa.me/${e164.slice(1)}`,
    };
}

import type { MessageKey } from '@/i18n';

/**
 * Typing a date of birth, day first, on a number pad.
 *
 * The API speaks ISO (`1990-05-20`); nobody types their birthday that way, and
 * doing it by hand meant finding the dash on a second keyboard. These
 * functions are the whole translation, so both date fields agree on it.
 */
const ISO = /^(\d{4})-(\d{2})-(\d{2})/;

/** Digits in, `DD/MM/YYYY` out, as far as it has been typed. */
export function maskDate(raw: string): string {
  // iOS autofill and a paste both hand over ISO; masking its digits in place
  // would read the year as a day.
  if (ISO.test(raw)) return isoToDisplay(raw);
  const digits = raw.replace(/\D/g, '').slice(0, 8);
  return [digits.slice(0, 2), digits.slice(2, 4), digits.slice(4)].filter(Boolean).join('/');
}

export function isoToDisplay(iso: string | null | undefined): string {
  const match = ISO.exec(iso ?? '');
  return match ? `${match[3]}/${match[2]}/${match[1]}` : '';
}

/** The ISO date, or null when the text is not yet — or not at all — a real day. */
export function displayToIso(display: string): string | null {
  const match = /^(\d{2})\/(\d{2})\/(\d{4})$/.exec(display);
  if (!match) return null;
  const iso = `${match[3]}-${match[2]}-${match[1]}`;
  const date = new Date(`${iso}T00:00:00Z`);
  // `Date` rolls 31/02 over to March rather than refusing it, so compare back.
  return !Number.isNaN(date.getTime()) && date.toISOString().startsWith(iso) ? iso : null;
}

/** What to tell someone whose date cannot be sent, or null when it can. Empty is the caller's call. */
export function dateProblem(display: string): MessageKey | null {
  if (displayToIso(display) !== null) return null;
  return display.length < 'DD/MM/YYYY'.length ? 'common.dateIncomplete' : 'common.dateInvalid';
}

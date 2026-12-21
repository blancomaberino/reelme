import { foldSearch } from '@/lib/search-text';

/** The API's rule: letters, digits and underscore, 3 to 30 of them. */
const MIN = 3;
const MAX = 30;

/**
 * A username to start from, built from the person's name. From the NAME and not
 * the email on purpose: a username is public, and half of an email address is
 * not something to publish on someone's behalf.
 *
 * Empty when the name yields too little to be valid — an empty field asks to be
 * filled in, a two-letter suggestion only fails later.
 */
export function suggestUsername(name: string): string {
  const slug = foldSearch(name).replace(/[^a-z0-9_]/g, '').slice(0, MAX);
  return slug.length >= MIN ? slug : '';
}

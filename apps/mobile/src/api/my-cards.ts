import { cardChanges, type CardChanges } from '@/lib/my-cards';
import { useSessionStore } from '@/stores/session';
import { useSettingsStore } from '@/stores/settings';

import { api } from './client';
import { getToken } from './token';

/** The limits of the API, which would refuse the whole request over one of them. */
const MAX_CARDS = 50;
const MAX_LENGTH = 64;

const sendable = (cards: string[]) =>
  cards.filter((card) => card.trim() !== '' && card.trim().length <= MAX_LENGTH).slice(0, MAX_CARDS);

/** Save what changed, and get the account's list back. The token is the caller's, not whichever is current. */
async function changeAccountCards({ add, remove }: CardChanges, token: string): Promise<string[]> {
  const { data } = await api.patch<{ data: { cards: string[] } }>(
    '/me/cards',
    { add: sendable(add), remove: sendable(remove) },
    { headers: { Authorization: `Bearer ${token}` } },
  );
  return data.data.cards;
}

let running: Promise<void> | null = null;

/**
 * Bring this phone and the account to the same cards. Safe to call at any moment:
 * one run at a time, nothing to do for a guest, and a failure waits for the next call.
 */
export function syncMyCards(): Promise<void> {
  running ??= run()
    .catch(() => {
      // The phone keeps the change and what the account was last known to have.
    })
    .finally(() => {
      running = null;
    });
  return running;
}

async function run(): Promise<void> {
  for (;;) {
    const id = signedInAs();
    const token = await getToken();
    if (id === null || !token || signedInAs() !== id || !useSettingsStore.getState().cardsLoaded) return;

    const sent = useSettingsStore.getState().cardsFor(id);
    const saved = await changeAccountCards(cardChanges(sent.known, sent.cards), token);

    // Another session by now: this answer is not for it, and it needs a run of its own.
    if ((await getToken()) !== token || signedInAs() !== id) continue;
    const changedMeanwhile = useSettingsStore.getState().settleCards(id, sent.cards, saved);
    if (!changedMeanwhile) return;
  }
}

function signedInAs(): string | null {
  const { status, user } = useSessionStore.getState();
  return status === 'authed' && user ? user.id : null;
}

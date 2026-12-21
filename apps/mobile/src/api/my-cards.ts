import { cardChanges, type CardChanges } from '@/lib/my-cards';
import { signedInId, useSessionStore } from '@/stores/session';
import { useSettingsStore } from '@/stores/settings';

import { api } from './client';
import { getToken } from './token';

/** The limits of the API, which would refuse the whole request over one of them. */
const MAX_CARDS = 50;
const MAX_LENGTH = 64;

/** A card's number instead of its bank's name. */
const CARD_NUMBER = /\d(?:[\s.-]*\d){12,}/;

const sendable = (cards: string[]) =>
  cards.filter((card) => card.trim() !== '' && card.trim().length <= MAX_LENGTH).slice(0, MAX_CARDS);

/** Save what changed, and get the account's list back. The token is the caller's, not whichever is current. */
async function changeAccountCards({ add, remove }: CardChanges, token: string): Promise<string[]> {
  const { data } = await api.patch<{ data: { cards: string[] } }>(
    '/me/cards',
    { add: sendable(add.filter((card) => !CARD_NUMBER.test(card))), remove: sendable(remove) },
    { headers: { Authorization: `Bearer ${token}` } },
  );
  return data.data.cards;
}

let running: Promise<void> | null = null;
/** Asked for while a run was under way: that run may fail for a reason that is gone by then. */
let again = false;

/**
 * Bring this phone and the account to the same cards. Safe to call at any moment:
 * one run at a time, nothing to do for a guest, and a failure waits for the next call.
 */
export function syncMyCards(): Promise<void> {
  if (running) {
    again = true;
    return running;
  }
  running = runUntilDone().finally(() => {
    running = null;
  });
  return running;
}

async function runUntilDone(): Promise<void> {
  do {
    again = false;
    try {
      return await run();
    } catch {
      // The phone keeps the change and what the account was last known to have.
    }
  } while (again);
}

async function run(): Promise<void> {
  // An empty list would say nothing until the phone's is read, and this is the next chance to.
  if (signedInId(useSessionStore.getState()) !== null) await useSettingsStore.getState().loadCards();

  for (;;) {
    const id = signedInId(useSessionStore.getState());
    const token = await getToken();
    if (id === null || !token || signedInId(useSessionStore.getState()) !== id) return;

    const sent = useSettingsStore.getState().claimCardsFor(id);
    const saved = await changeAccountCards(cardChanges(sent.known, sent.cards), token);

    // Another session by now: this answer is not for it, and it needs a run of its own.
    if ((await getToken()) !== token || signedInId(useSessionStore.getState()) !== id) continue;
    const changedMeanwhile = useSettingsStore.getState().settleCards(id, sent.cards, saved);
    if (!changedMeanwhile) return;
  }
}

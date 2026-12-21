import * as SecureStore from 'expo-secure-store';
import { create } from 'zustand';

import { LOCALIZED_KEY_PREFIXES } from '@/api/keys';
import { queryClient } from '@/api/query-client';
import { type AccountCards, applyCardChanges, cardChanges, noChanges, readCards, sameCard } from '@/lib/my-cards';
import { createWriteQueue } from '@/lib/write-queue';

export type Locale = 'es' | 'en';
export type Currency = '$' | '€' | '£';

// Spanish is the default ("main app language must be Spanish"); the user can
// override it in Settings and the choice persists in SecureStore (already a
// dependency for the auth token — no extra native module / AsyncStorage rebuild).
const LOCALE_KEY = 'app_locale';
const CURRENCY_KEY = 'app_currency';
const MY_CARDS_KEY = 'my_cards';
export const DEFAULT_LOCALE: Locale = 'es';
// The price tier is an abstract affordability glyph; "$" reads right for the
// Spanish/LatAm-first audience (was "€" from the European MERCADO flourish).
export const DEFAULT_CURRENCY: Currency = '$';
export const CURRENCIES: Currency[] = ['$', '€', '£'];

type SettingsState = {
  locale: Locale;
  currency: Currency;
  /**
   * The cards this person pays with, as the labels the API lists. A guest's live on
   * the phone only; `api/my-cards.ts` keeps an account's in step with it. Which banks
   * somebody uses is theirs, so they stay in SecureStore, out of the crash reports
   * and the persisted query cache.
   */
  myCards: string[];
  /** What the account had when last asked: the difference is what is left to send. */
  cardsAccount: AccountCards | null;
  /** Until the phone's list is read, an empty one means nothing. */
  cardsLoaded: boolean;
  /** Persist + apply a new locale (subscribers re-render via the store). */
  setLocale: (locale: Locale) => void;
  /** Persist + apply the price-glyph currency symbol. */
  setCurrency: (currency: Currency) => void;
  /** Persist + add or remove one of the person's cards. */
  toggleMyCard: (card: string) => void;
  /** Make the cards here this account's: a guest's join it, another account's are dropped. */
  claimCardsFor: (accountId: string) => { cards: string[]; known: string[] };
  /**
   * Take the account's list, keeping what changed here since `sent`. True when there
   * is such a change, still to be sent.
   */
  settleCards: (accountId: string, sent: string[], saved: string[]) => boolean;
  /** Forget them, here and on disk: they belong to whoever is signing out. */
  clearMyCards: () => Promise<void>;
  /** Read the phone's list, once. Rejects, and can be asked again, when the phone will not say. */
  loadCards: () => Promise<void>;
  /** Load saved settings on boot; falls back to the Spanish / "$" defaults. */
  hydrate: () => Promise<void>;
};

const enqueue = createWriteQueue();

/** One record, so an app closed halfway never keeps the cards without whose they are. */
function saveCards(): void {
  if (!useSettingsStore.getState().cardsLoaded) {
    // Writing now would lose the list that is there.
    void useSettingsStore.getState().loadCards().then(saveCards, () => {});
    return;
  }
  const { myCards: cards, cardsAccount: account } = useSettingsStore.getState();
  void enqueue(() => SecureStore.setItemAsync(MY_CARDS_KEY, JSON.stringify({ cards, account }))).catch(() => {
    // Best effort: they are still here until the app closes, and in the account.
  });
}

export const useSettingsStore = create<SettingsState>((set, get) => ({
  locale: DEFAULT_LOCALE,
  currency: DEFAULT_CURRENCY,
  myCards: [],
  cardsAccount: null,
  cardsLoaded: false,
  setLocale: (locale) => {
    set({ locale });
    void SecureStore.setItemAsync(LOCALE_KEY, locale);
  },
  setCurrency: (currency) => {
    set({ currency });
    void SecureStore.setItemAsync(CURRENCY_KEY, currency);
  },
  toggleMyCard: (card) => {
    const current = get().myCards;
    const without = current.filter((mine) => !sameCard(mine, card));
    const myCards = without.length === current.length ? [...current, card] : without;
    set({ myCards });
    saveCards();
  },
  claimCardsFor: (accountId) => {
    const { cardsAccount } = get();
    if (cardsAccount?.id !== accountId) {
      // Somebody else's cards must not end up in this account.
      set({ myCards: cardsAccount ? [] : get().myCards, cardsAccount: { id: accountId, cards: [] } });
      saveCards();
    }
    return { cards: get().myCards, known: get().cardsAccount?.cards ?? [] };
  },
  settleCards: (accountId, sent, saved) => {
    const { myCards: current, cardsAccount } = get();
    const since = cardChanges(sent, current);
    const next = applyCardChanges(saved, since);
    // The same cards keep the same array: the map closes the open pin on a new one.
    const myCards = noChanges(cardChanges(current, next)) ? current : next;
    if (myCards !== current || !noChanges(cardChanges(cardsAccount?.cards ?? [], saved))) {
      set({ myCards, cardsAccount: { id: accountId, cards: saved } });
      saveCards();
    }
    return !noChanges(since);
  },
  clearMyCards: async () => {
    // Loaded, or a read still under way would bring them back.
    set({ myCards: [], cardsAccount: null, cardsLoaded: true });
    await enqueue(() => SecureStore.deleteItemAsync(MY_CARDS_KEY));
  },
  loadCards: async () => {
    if (get().cardsLoaded) return;
    const saved = await SecureStore.getItemAsync(MY_CARDS_KEY);
    // Once: a later read could bring back what a save on its way has changed.
    if (get().cardsLoaded) return;
    const { cards, account } = readCards(saved);
    // With those chosen before it could be read.
    set({ myCards: applyCardChanges(cards, { add: get().myCards, remove: [] }), cardsAccount: account, cardsLoaded: true });
  },
  hydrate: async () => {
    const cards = get().loadCards();
    // Awaited last, so that its failure does not cost the language.
    cards.catch(() => {});
    const [savedLocale, savedCurrency] = await Promise.all([
      SecureStore.getItemAsync(LOCALE_KEY),
      SecureStore.getItemAsync(CURRENCY_KEY),
    ]);
    if (savedLocale === 'es' || savedLocale === 'en') set({ locale: savedLocale });
    if (savedCurrency === '$' || savedCurrency === '€' || savedCurrency === '£') set({ currency: savedCurrency });
    await cards;
  },
}));

/**
 * Anything the SERVER localizes is re-asked for whenever the language changes.
 *
 * Switching language only changes `Accept-Language` on the NEXT request, so a
 * cached payload is still the one the API rendered for the old one. Opening
 * hours are the visible case (T-168): the API writes those lines itself, so a
 * cached place shows an English week under a Spanish UI until something
 * refetches it.
 *
 * **A subscription, not a call inside each setter, and that is the whole
 * lesson.** The first version put the rule in `setLocale`; `hydrate()` — the
 * cold start of every user who ever switched, and so the path most likely to
 * change the language — wrote the field directly and skipped it. Moving it to
 * both writers only moved the problem: a third writer, including a bare
 * `useSettingsStore.setState({ locale })` from anywhere, would skip it again,
 * and the test enumerating the store's own methods could not see that either.
 *
 * Subscribing puts the rule where the STATE changes rather than where a caller
 * happens to be, so it holds for every writer that exists and every writer that
 * will. See CLAUDE.md, Wiring & seams #5.
 *
 * Scoped to the keys the server actually localizes ({@link LOCALIZED_KEY_PREFIXES},
 * which lives beside the key factory so it is under the nose of whoever adds the
 * next localized endpoint) — not to everything, since clearing the whole cache
 * would also discard the payload that restores a session offline.
 */
useSettingsStore.subscribe((state, previous) => {
  if (state.locale === previous.locale) {
    return;
  }

  for (const queryKey of LOCALIZED_KEY_PREFIXES) {
    void queryClient.invalidateQueries({ queryKey });
  }
});

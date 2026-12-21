import { waitFor } from '@testing-library/react-native';
import * as SecureStore from 'expo-secure-store';

import { LOCALIZED_KEY_PREFIXES } from '@/api/keys';
import { queryClient } from '@/api/query-client';

import { DEFAULT_CURRENCY, DEFAULT_LOCALE, useSettingsStore } from '../settings';

beforeEach(() => {
  useSettingsStore.setState({ locale: DEFAULT_LOCALE, currency: DEFAULT_CURRENCY });
  (SecureStore.setItemAsync as jest.Mock).mockClear();
});

it('defaults to Spanish', () => {
  expect(DEFAULT_LOCALE).toBe('es');
  expect(useSettingsStore.getState().locale).toBe('es');
});

it('setLocale updates the store and persists to SecureStore', () => {
  useSettingsStore.getState().setLocale('en');
  expect(useSettingsStore.getState().locale).toBe('en');
  expect(SecureStore.setItemAsync).toHaveBeenCalledWith('app_locale', 'en');
});

it('hydrate applies a saved locale', async () => {
  await SecureStore.setItemAsync('app_locale', 'en');
  await useSettingsStore.getState().hydrate();
  expect(useSettingsStore.getState().locale).toBe('en');
});

it('hydrate keeps the Spanish default when nothing is saved', async () => {
  (SecureStore.getItemAsync as jest.Mock).mockResolvedValue(null);
  await useSettingsStore.getState().hydrate();
  expect(useSettingsStore.getState().locale).toBe('es');
});

it('defaults currency to $ and setCurrency persists', () => {
  expect(DEFAULT_CURRENCY).toBe('$');
  expect(useSettingsStore.getState().currency).toBe('$');
  useSettingsStore.getState().setCurrency('€');
  expect(useSettingsStore.getState().currency).toBe('€');
  expect(SecureStore.setItemAsync).toHaveBeenCalledWith('app_currency', '€');
});

it('hydrate applies a saved currency', async () => {
  (SecureStore.getItemAsync as jest.Mock).mockImplementation(async (k: string) =>
    k === 'app_currency' ? '£' : null,
  );
  await useSettingsStore.getState().hydrate();
  expect(useSettingsStore.getState().currency).toBe('£');
});

describe('my cards', () => {
  const store = () => useSettingsStore.getState();
  const saved = async () => JSON.parse((await SecureStore.getItemAsync('my_cards')) ?? 'null') as unknown;

  beforeEach(async () => {
    (SecureStore.getItemAsync as jest.Mock).mockReset().mockImplementation(async (k: string) => disk.get(k) ?? null);
    (SecureStore.setItemAsync as jest.Mock).mockReset().mockImplementation(async (k: string, v: string) => {
      disk.set(k, v);
    });
    (SecureStore.deleteItemAsync as jest.Mock).mockReset().mockImplementation(async (k: string) => {
      disk.delete(k);
    });
    await store().clearMyCards();
    useSettingsStore.setState({ cardsLoaded: false });
  });
  const disk = new Map<string, string>();

  it('adds a card, takes it off again whatever its case, and saves both', async () => {
    store().toggleMyCard('Santander');
    store().toggleMyCard('BBVA');
    expect(store().myCards).toEqual(['Santander', 'BBVA']);
    await waitFor(async () => expect(await saved()).toEqual({ cards: ['Santander', 'BBVA'], account: null }));

    store().toggleMyCard('santander');
    expect(store().myCards).toEqual(['BBVA']);
    await waitFor(async () => expect(await saved()).toEqual({ cards: ['BBVA'], account: null }));
  });

  it.each([
    ['{"cards":["Itaú","OCA"],"account":null}', ['Itaú', 'OCA'], null],
    ['{"cards":["Itaú",7,null],"account":{"id":"1","cards":["OCA"]}}', ['Itaú'], { id: '1', cards: ['OCA'] }],
    // Unreadable: no account either, or its cards would look taken off.
    ['{"cards":7,"account":{"id":"1","cards":["OCA"]}}', [], null],
    ['{"cards":["Itaú"],"account":{"id":1}}', ['Itaú'], null],
    ['not json', [], null],
    ['null', [], null],
  ])('hydrates %s', async (raw, cards, account) => {
    disk.set('my_cards', raw);
    expect(store().cardsLoaded).toBe(false);
    await store().hydrate();
    expect(store()).toMatchObject({ myCards: cards, cardsAccount: account, cardsLoaded: true });
  });

  it('reads them once, or an old copy could bring back one just taken off', async () => {
    disk.set('my_cards', '{"cards":["Itaú"],"account":null}');
    await store().hydrate();
    (SecureStore.setItemAsync as jest.Mock).mockImplementation(async () => {});
    store().toggleMyCard('Itaú');
    await store().hydrate();
    expect(store().myCards).toEqual([]);
  });

  it('does not count as loaded when the phone could not be read', async () => {
    (SecureStore.getItemAsync as jest.Mock).mockRejectedValue(new Error('keychain unavailable'));
    await expect(store().hydrate()).rejects.toThrow('keychain unavailable');
    expect(store().cardsLoaded).toBe(false);
  });

  it('does not write over a list it has not read, and joins to it what was chosen meanwhile', async () => {
    disk.set('my_cards', '{"cards":["Itaú"],"account":{"id":"1","cards":["Itaú"]}}');
    (SecureStore.getItemAsync as jest.Mock).mockRejectedValueOnce(new Error('keychain unavailable'));
    store().toggleMyCard('OCA');
    await waitFor(() => expect(SecureStore.getItemAsync).toHaveBeenCalled());
    expect(SecureStore.setItemAsync).not.toHaveBeenCalled();
    expect(store().myCards).toEqual(['OCA']);

    await store().hydrate();
    expect(store()).toMatchObject({ myCards: ['Itaú', 'OCA'], cardsAccount: { id: '1', cards: ['Itaú'] } });
  });

  it('does not bring back, from a read under way, what a sign-out forgot', async () => {
    disk.set('my_cards', '{"cards":["Itaú"],"account":{"id":"1","cards":[]}}');
    const reading = store().hydrate();
    await store().clearMyCards();
    await reading;
    expect(store()).toMatchObject({ myCards: [], cardsAccount: null });
  });

  it('forgets them even when an earlier save is still on its way', async () => {
    await store().hydrate();
    let finish = () => {};
    (SecureStore.setItemAsync as jest.Mock).mockImplementationOnce(
      (k: string, v: string) =>
        new Promise<void>((resolve) => {
          finish = () => {
            disk.set(k, v);
            resolve();
          };
        }),
    );
    store().toggleMyCard('Santander');
    const cleared = store().clearMyCards();
    await waitFor(() => expect(SecureStore.setItemAsync).toHaveBeenCalled());
    finish();
    await cleared;
    expect(disk.has('my_cards')).toBe(false);
  });
});

describe('locale change re-asks for what the server localized (T-168)', () => {
  // Asserted as an INVARIANT over every writer, not as a property of one setter.
  //
  // Two rounds of this were wrong in the same way. First the rule lived in
  // `setLocale`, and `hydrate()` wrote the field directly and skipped it — found
  // in review, because the test drove the setter it was written beside. Then it
  // lived in BOTH writers, and a bare `setState({ locale })` from anywhere would
  // still skip it — found in review again, because the test enumerated the
  // store's own methods and a direct setState is not one of them.
  //
  // It is now a SUBSCRIPTION: the rule is where the state changes, not where a
  // caller happens to be. That is what makes the last case below passable at all,
  // and it is why these are written as "every way the locale can change" rather
  // than as a list of functions.
  // The spy is on the MODULE SINGLETON, which is deliberate and is what the app
  // uses: `_layout.tsx` wraps everything in `PersistQueryClientProvider
  // client={queryClient}` from '@/api/query-client'. Screen tests build their own
  // client, so this could not be asserted there without lying about which object
  // production talks to. What is left untested is whether an invalidation makes a
  // mounted screen refetch — that is react-query's behaviour, not ours.
  const writers: [string, (next: 'es' | 'en') => Promise<void> | void][] = [
    ['setLocale (the user picks a language in Settings)', (next) =>
      useSettingsStore.getState().setLocale(next)],
    ['hydrate (a cold start restores the saved language)', async (next) => {
      (SecureStore.getItemAsync as jest.Mock).mockImplementation(async (key: string) =>
        key === 'app_locale' ? next : null,
      );
      await useSettingsStore.getState().hydrate();
    }],
    // Not a supported call site — deliberately here anyway. If a future writer
    // reaches the field by any route, this is the case that already covers it.
    ['a direct setState from outside the store', (next) =>
      useSettingsStore.setState({ locale: next })],
  ];

  it.each(writers)('invalidates the places tree via %s', async (_name, change) => {
    const spy = jest.spyOn(queryClient, 'invalidateQueries').mockResolvedValue();
    useSettingsStore.setState({ locale: 'es' });
    spy.mockClear();

    await change('en');

    expect(useSettingsStore.getState().locale).toBe('en');
    // EVERY localized prefix, not just places. The first version invalidated
    // `['places']` alone and left the tag catalog in the old language — a Spanish
    // filter sheet beside English hours, surviving cold starts because
    // `['me','places','tags']` is persisted for 24h. Asserting the whole list
    // means adding a localized endpoint without adding its key turns this red.
    for (const queryKey of LOCALIZED_KEY_PREFIXES) {
      expect(spy).toHaveBeenCalledWith({ queryKey });
    }
    expect(spy).toHaveBeenCalledTimes(LOCALIZED_KEY_PREFIXES.length);
    spy.mockRestore();
  });

  it.each(writers)('does NOT invalidate via %s when the locale is unchanged', async (_name, change) => {
    // `hydrate()` runs on every cold start, so invalidating unconditionally would
    // discard the offline cache each launch — the cost that made bumping the
    // persist buster the wrong fix for this.
    const spy = jest.spyOn(queryClient, 'invalidateQueries').mockResolvedValue();
    useSettingsStore.setState({ locale: 'es' });
    spy.mockClear();

    await change('es');

    expect(spy).not.toHaveBeenCalled();
    spy.mockRestore();
  });

  it('leaves the currency alone — only the language re-asks', () => {
    // The subscription fires on EVERY state change, so it has to discriminate.
    // Without the locale comparison it would refetch on a currency toggle too,
    // which is a cache thrash with no cause.
    const spy = jest.spyOn(queryClient, 'invalidateQueries').mockResolvedValue();

    useSettingsStore.getState().setCurrency('€');

    expect(spy).not.toHaveBeenCalled();
    spy.mockRestore();
  });
});

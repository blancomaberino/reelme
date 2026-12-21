import { focusManager, onlineManager } from '@tanstack/react-query';
import { act, renderHook, waitFor } from '@testing-library/react-native';
import type { AxiosRequestConfig } from 'axios';
import AxiosMockAdapter from 'axios-mock-adapter';
import * as SecureStore from 'expo-secure-store';

import { api } from '@/api/client';
import { setToken } from '@/api/token';
import { useSessionStore } from '@/stores/session';
import { useSettingsStore } from '@/stores/settings';
import { makeMe } from '@/test/me-fixture';

import { useMyCardsSync } from '../useMyCardsSync';

/** The API: one list per token, changed the way PATCH /me/cards does. */
const accounts: Record<string, string[]> = {};
let mock: AxiosMockAdapter;

type Sent = { add: string[]; remove: string[]; token: string };
const sent = (): Sent[] =>
  mock.history.patch.map((r) => ({
    ...(JSON.parse(String(r.data)) as { add: string[]; remove: string[] }),
    token: String(r.headers?.Authorization).replace('Bearer ', ''),
  }));

type Answer = [number, unknown];
/** How the next request is answered, when not the usual way. */
let next: ((config: AxiosRequestConfig) => Answer | Promise<Answer>) | null = null;

function answer(config: AxiosRequestConfig): Answer {
  const token = String(config.headers?.Authorization).replace('Bearer ', '');
  const { add, remove } = JSON.parse(String(config.data)) as { add: string[]; remove: string[] };
  accounts[token] = [...(accounts[token] ?? []).filter((card) => !remove.includes(card)), ...add];
  return [200, { data: { cards: accounts[token] } }];
}

const cards = () => useSettingsStore.getState().myCards;
const phone = (myCards: string[], account: { id: string; cards: string[] } | null = null) =>
  useSettingsStore.setState({ myCards, cardsAccount: account, cardsLoaded: true });

async function signIn(id: string) {
  await setToken(`tok_${id}`);
  act(() => useSessionStore.getState().setUser(makeMe({ id })));
}

/** Let whatever is under way finish. */
const settle = () => act(async () => void (await new Promise((resolve) => setTimeout(resolve, 20))));

let unmount: () => void;
const start = () => {
  ({ unmount } = renderHook(() => useMyCardsSync()));
};

beforeEach(() => {
  mock = new AxiosMockAdapter(api);
  mock.onPatch('/me/cards').reply(async (config) => {
    const reply = next ?? answer;
    next = null;
    return reply(config);
  });
  for (const token of Object.keys(accounts)) delete accounts[token];
  useSessionStore.setState({ user: null, status: 'guest' });
  phone([]);
});

afterEach(async () => {
  unmount();
  await settle();
  mock.restore();
  focusManager.setFocused(undefined);
  onlineManager.setOnline(true);
});

it("asks nothing for a guest, and joins a guest's cards to the account at sign-in", async () => {
  accounts.tok_1 = ['OCA'];
  phone(['Santander']);
  start();
  act(() => useSettingsStore.getState().toggleMyCard('BBVA'));
  await settle();
  expect(sent()).toEqual([]);

  await signIn('1');

  await waitFor(() => expect(cards()).toEqual(['OCA', 'Santander', 'BBVA']));
  expect(accounts.tok_1).toEqual(['OCA', 'Santander', 'BBVA']);
});

it('takes on launch what another phone added and took off, and asks once', async () => {
  accounts.tok_1 = ['OCA', 'BBVA'];
  phone(['OCA', 'Santander'], { id: '1', cards: ['OCA', 'Santander'] });
  await signIn('1');
  start();

  await waitFor(() => expect(cards()).toEqual(['OCA', 'BBVA']));
  await settle();
  expect(sent()).toEqual([{ add: [], remove: [], token: 'tok_1' }]);
});

it('says nothing about a phone it could not read, and reads it on coming back', async () => {
  accounts.tok_1 = ['OCA', 'BBVA'];
  await signIn('1');
  await SecureStore.setItemAsync('my_cards', '{"cards":["BBVA","Itaú"],"account":{"id":"1","cards":["OCA","BBVA"]}}');
  useSettingsStore.setState({ myCards: [], cardsAccount: null, cardsLoaded: false });
  const read = jest.mocked(SecureStore.getItemAsync);
  const working = read.getMockImplementation()!;
  read.mockImplementation(async (key) => {
    if (key === 'my_cards') throw new Error('keychain unavailable');
    return working(key);
  });
  start();
  await settle();
  expect(sent()).toEqual([]);

  read.mockImplementation(working);
  act(() => focusManager.setFocused(false));
  act(() => focusManager.setFocused(true));
  await waitFor(() => expect(accounts.tok_1).toEqual(['BBVA', 'Itaú']));
  expect(cards()).toEqual(['BBVA', 'Itaú']);
});

it.each([
  ['the connection comes back', () => onlineManager.setOnline(true), ['OCA']],
  ['a card is taken off', () => useSettingsStore.getState().toggleMyCard('OCA'), []],
])('tries again when %s during a save that then fails', async (_name, meanwhile, expected) => {
  accounts.tok_1 = [];
  let fail = () => {};
  next = () => new Promise((resolve) => (fail = () => resolve([503, {}])));
  phone(['OCA'], { id: '1', cards: [] });
  await signIn('1');
  onlineManager.setOnline(false);
  start();
  await waitFor(() => expect(sent()).toHaveLength(1));

  act(meanwhile);
  await act(async () => fail());
  await waitFor(() => expect(sent()).toHaveLength(2));
  await settle();
  expect(accounts.tok_1).toEqual(expected);
  expect(sent()).toHaveLength(2);
});

it('asks for the account that signed in while the save of the one before was failing', async () => {
  accounts.tok_2 = ['BBVA'];
  let fail = () => {};
  next = () => new Promise((resolve) => (fail = () => resolve([503, {}])));
  phone(['OCA'], { id: '1', cards: [] });
  await signIn('1');
  start();
  await waitFor(() => expect(sent()).toHaveLength(1));

  act(() => useSessionStore.getState().clear());
  await act(() => useSettingsStore.getState().clearMyCards());
  await signIn('2');
  await act(async () => fail());

  await waitFor(() => expect(cards()).toEqual(['BBVA']));
  expect(accounts.tok_2).toEqual(['BBVA']);
});

it('sends each change, and keeps one made offline until there is a connection', async () => {
  accounts.tok_1 = ['OCA'];
  phone(['OCA'], { id: '1', cards: ['OCA'] });
  await signIn('1');
  start();
  await settle();

  act(() => useSettingsStore.getState().toggleMyCard('BBVA'));
  await waitFor(() => expect(accounts.tok_1).toEqual(['OCA', 'BBVA']));
  await settle();

  next = () => [503, {}];
  act(() => onlineManager.setOnline(false));
  act(() => useSettingsStore.getState().toggleMyCard('OCA'));
  await settle();
  expect(accounts.tok_1).toEqual(['OCA', 'BBVA']);
  expect(cards()).toEqual(['BBVA']);

  act(() => onlineManager.setOnline(true));
  await waitFor(() => expect(accounts.tok_1).toEqual(['BBVA']));
  expect(cards()).toEqual(['BBVA']);
});

it('asks again on coming back to the app', async () => {
  phone([], { id: '1', cards: [] });
  await signIn('1');
  start();
  await settle();

  accounts.tok_1 = ['Itaú'];
  act(() => focusManager.setFocused(false));
  await settle();
  expect(cards()).toEqual([]);
  act(() => focusManager.setFocused(true));
  await waitFor(() => expect(cards()).toEqual(['Itaú']));
});

it('keeps and sends a change made while a save is under way', async () => {
  phone(['OCA'], { id: '1', cards: ['OCA'] });
  accounts.tok_1 = ['OCA', 'BBVA'];
  next = (config) => {
    useSettingsStore.getState().toggleMyCard('OCA');
    useSettingsStore.getState().toggleMyCard('Itaú');
    return answer(config);
  };
  await signIn('1');
  start();

  await waitFor(() => expect(accounts.tok_1).toEqual(['BBVA', 'Itaú']));
  await settle();
  expect(cards()).toEqual(['BBVA', 'Itaú']);
});

it('writes nothing after a sign-out, nor for the account that signs in meanwhile', async () => {
  accounts.tok_2 = ['BBVA'];
  let finish = () => {};
  next = (config) =>
    new Promise((resolve) => {
      finish = () => resolve(answer(config));
    });
  phone(['OCA']);
  await signIn('1');
  start();
  await waitFor(() => expect(sent()).toHaveLength(1));

  act(() => useSessionStore.getState().clear());
  await act(() => useSettingsStore.getState().clearMyCards());
  await signIn('2');
  await act(async () => finish());
  // And the second account does not wait for a reason of its own to be asked.
  await waitFor(() => expect(cards()).toEqual(['BBVA']));
  await settle();
  expect(cards()).toEqual(['BBVA']);
  expect(accounts.tok_2).toEqual(['BBVA']);
});

it('does not take a sign-out for taking the cards off, when the same person comes back', async () => {
  let finish = () => {};
  next = (config) =>
    new Promise((resolve) => {
      finish = () => resolve(answer(config));
    });
  accounts.tok_1 = ['OCA'];
  phone(['OCA'], { id: '1', cards: ['OCA'] });
  await signIn('1');
  start();
  await waitFor(() => expect(sent()).toHaveLength(1));

  act(() => useSessionStore.getState().clear());
  await act(() => useSettingsStore.getState().clearMyCards());
  accounts.tok_new = ['OCA'];
  await setToken('tok_new');
  act(() => useSessionStore.getState().setUser(makeMe({ id: '1' })));
  await act(async () => finish());

  await waitFor(() => expect(cards()).toEqual(['OCA']));
  expect(accounts.tok_new).toEqual(['OCA']);
});

it("drops another account's cards when the sign-out could not clear them", async () => {
  accounts.tok_2 = ['BBVA'];
  phone(['OCA'], { id: '1', cards: [] });
  await signIn('2');
  start();

  await waitFor(() => expect(cards()).toEqual(['BBVA']));
  expect(accounts.tok_2).toEqual(['BBVA']);
});

it('leaves out a name the API would refuse, and saves the rest', async () => {
  phone(['a'.repeat(65), '4111 1111 1111 1111', 'OCA'], { id: '1', cards: [] });
  await signIn('1');
  start();

  await waitFor(() => expect(cards()).toEqual(['OCA']));
  expect(sent()[0].add).toEqual(['OCA']);
});

it('keeps the same list when nothing changed, so the open pin stays open', async () => {
  const mine = ['BBVA', 'OCA'];
  accounts.tok_1 = ['OCA', 'BBVA'];
  phone(mine, { id: '1', cards: mine });
  await signIn('1');
  start();
  await waitFor(() => expect(sent()).toHaveLength(1));
  await settle();
  expect(cards()).toBe(mine);
});

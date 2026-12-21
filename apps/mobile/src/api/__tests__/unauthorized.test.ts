import AxiosMockAdapter from 'axios-mock-adapter';
import * as SecureStore from 'expo-secure-store';

import { api } from '@/api/client';
import { queryClient } from '@/api/query-client';
import { clearToken, getToken, setToken } from '@/api/token';
import { useMapStore } from '@/stores/map';
import { useSessionStore } from '@/stores/session';
import { useSettingsStore } from '@/stores/settings';
import { useViewportStore } from '@/stores/viewport';

import { mockRouter } from '../../../jest.setup';

const REGION = { latitude: -34.9, longitude: -56.16, latitudeDelta: 0.1, longitudeDelta: 0.1 };

let mock: AxiosMockAdapter;

beforeEach(() => {
  mockRouter.replace.mockClear();
  mockRouter.push.mockClear();
  mock = new AxiosMockAdapter(api);
  mock.onAny().reply(401, { error: { code: 'unauthenticated', message: 'no' } });
});
afterEach(() => {
  mock.restore();
  useSessionStore.setState({ user: null, status: 'guest' });
});

it('sends someone whose session ended to sign in, whatever they were reading', async () => {
  await setToken('expired');
  useSessionStore.setState({ status: 'authed' });
  useSettingsStore.setState({ myCards: ['Itaú'] });
  useViewportStore.setState({ saved: REGION });

  await expect(api.get('/me/lists')).rejects.toBeTruthy();

  expect(mockRouter.replace).toHaveBeenCalledWith('/(auth)/login');
  expect(useSessionStore.getState().status).toBe('guest');
  expect(useSettingsStore.getState().myCards).toEqual([]);
  expect(useViewportStore.getState().saved).toBeNull();
});

it("does not end a session that began while a guest's request was on its way", async () => {
  await clearToken();
  useSessionStore.setState({ user: null, status: 'guest' });
  mock.reset();
  mock.onGet('/me/quotas').reply(async () => {
    await setToken('fresh');
    useSessionStore.setState({ status: 'authed' });
    return [401, { error: { code: 'unauthenticated', message: 'no' } }];
  });

  await expect(api.get('/me/quotas')).rejects.toBeTruthy();

  expect(await getToken()).toBe('fresh');
  expect(useSessionStore.getState().status).toBe('authed');
  await clearToken();
});

it('does not throw a guest out of a screen because something on it needs an account', async () => {
  useSessionStore.setState({ user: null, status: 'guest' });

  await expect(api.get('/me/lists')).rejects.toBeTruthy();

  expect(mockRouter.replace).not.toHaveBeenCalled();
});

it('asks a guest to sign in when they do something that needs an account, over the screen they were on', async () => {
  useSessionStore.setState({ user: null, status: 'guest' });
  queryClient.setQueryData(['places', 'near'], ['what they were browsing']);

  await expect(api.post('/me/lists', { name: 'Playa' })).rejects.toBeTruthy();

  expect(mockRouter.push).toHaveBeenCalledWith('/(auth)/login');
  expect(queryClient.getQueryData(['places', 'near'])).toEqual(['what they were browsing']);
  queryClient.clear();
});

it('ends a session it could not ask about at launch, once the API refuses its token', async () => {
  await setToken('revoked');
  useSessionStore.setState({ user: null, status: 'guest' });
  useMapStore.getState().setList({ id: '1', name: 'Viaje' });

  await expect(api.get('/me/lists')).rejects.toBeTruthy();

  expect(await getToken()).toBeNull();
  expect(mockRouter.replace).toHaveBeenCalledWith('/(auth)/login');
  expect(useMapStore.getState().filters.list).toBeNull();
});

it("does not end a session because of the previous one's token", async () => {
  await setToken('old');
  useSessionStore.setState({ status: 'authed' });
  mock.reset();
  mock.onGet('/me/quotas').reply(async () => {
    await setToken('fresh');
    return [401, { error: { code: 'unauthenticated', message: 'no' } }];
  });

  await expect(api.get('/me/quotas')).rejects.toBeTruthy();

  expect(await getToken()).toBe('fresh');
  expect(useSessionStore.getState().status).toBe('authed');
  await clearToken();
});

it('leaves a guest alone when the session they left answers late, even to a write', async () => {
  await setToken('old');
  useSessionStore.setState({ status: 'authed' });
  mock.reset();
  mock.onPost('/me/lists').reply(async () => {
    await clearToken();
    useSessionStore.setState({ user: null, status: 'guest' });
    useSettingsStore.setState({ myCards: ['Visa'] });
    return [401, { error: { code: 'unauthenticated', message: 'no' } }];
  });

  await expect(api.post('/me/lists', {})).rejects.toBeTruthy();

  expect(mockRouter.replace).not.toHaveBeenCalled();
  expect(mockRouter.push).not.toHaveBeenCalled();
  expect(useSettingsStore.getState().myCards).toEqual(['Visa']);
  useSettingsStore.setState({ myCards: [] });
});

it('ends a session that lost its token', async () => {
  await clearToken();
  useSessionStore.setState({ status: 'authed' });

  await expect(api.get('/me/lists')).rejects.toBeTruthy();

  expect(useSessionStore.getState().status).toBe('guest');
  expect(mockRouter.replace).toHaveBeenCalledWith('/(auth)/login');
});

it('forgets what the session had cached even when the Keychain fails', async () => {
  await setToken('expired');
  useSessionStore.setState({ status: 'authed' });
  queryClient.setQueryData(['lists'], ['private']);
  const failing = jest.spyOn(SecureStore, 'deleteItemAsync').mockRejectedValue(new Error('keychain'));

  await expect(api.get('/me/lists')).rejects.toBeTruthy();
  failing.mockRestore();

  expect(useSessionStore.getState().status).toBe('guest');
  expect(queryClient.getQueryData(['lists'])).toBeUndefined();
  expect(mockRouter.replace).toHaveBeenCalledWith('/(auth)/login');
});

it("sends the session a caller names, and that one's end does not end the one since", async () => {
  await setToken('fresh');
  useSessionStore.setState({ status: 'authed' });
  let named: unknown;
  mock.reset();
  mock.onPatch('/me/cards').reply((config) => {
    named = config.headers?.Authorization;
    return [401, { error: { code: 'unauthenticated', message: 'no' } }];
  });

  await expect(api.patch('/me/cards', {}, { headers: { Authorization: 'Bearer old' } })).rejects.toBeTruthy();

  expect(named).toBe('Bearer old');
  expect(await getToken()).toBe('fresh');
  expect(useSessionStore.getState().status).toBe('authed');
  await clearToken();
});

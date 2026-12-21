import AxiosMockAdapter from 'axios-mock-adapter';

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

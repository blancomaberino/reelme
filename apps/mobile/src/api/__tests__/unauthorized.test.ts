import AxiosMockAdapter from 'axios-mock-adapter';

import { api } from '@/api/client';
import { queryClient } from '@/api/query-client';
import { getToken, setToken } from '@/api/token';
import { useMapStore } from '@/stores/map';
import { useSessionStore } from '@/stores/session';

import { mockRouter } from '../../../jest.setup';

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
  useSessionStore.setState({ status: 'authed' });

  await expect(api.get('/me/lists')).rejects.toBeTruthy();

  expect(mockRouter.replace).toHaveBeenCalledWith('/(auth)/login');
  expect(useSessionStore.getState().status).toBe('guest');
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

import AxiosMockAdapter from 'axios-mock-adapter';

import { api } from '@/api/client';
import { useSessionStore } from '@/stores/session';

import { mockRouter } from '../../../jest.setup';

let mock: AxiosMockAdapter;

beforeEach(() => {
  mockRouter.replace.mockClear();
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

it('sends a guest to sign in when they do something that needs an account', async () => {
  useSessionStore.setState({ user: null, status: 'guest' });

  await expect(api.post('/me/lists', { name: 'Playa' })).rejects.toBeTruthy();

  expect(mockRouter.replace).toHaveBeenCalledWith('/(auth)/login');
});

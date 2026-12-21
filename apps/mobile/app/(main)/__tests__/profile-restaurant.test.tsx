import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import AxiosMockAdapter from 'axios-mock-adapter';
import * as SecureStore from 'expo-secure-store';
import type { ReactNode } from 'react';

import ProfileScreen from '../profile';
import { api } from '@/api/client';
import type { Me } from '@/api/types';
import { useSessionStore } from '@/stores/session';
import { makeMe } from '@/test/me-fixture';
import { mockRouter } from '../../../jest.setup';

/**
 * The Profile entry point into the restaurant surface (T-042).
 *
 * The rule: the row exists only for a user whose place claim was VERIFIED.
 * `is_restaurant_owner` is set by that approval (T-041), so gating on it is
 * gating on the same fact the API's OfferPolicy checks — a diner tapping
 * through would land on a screen where every action 403s.
 */

let qc: QueryClient;
let mock: AxiosMockAdapter;

function me(overrides: Partial<Me> = {}): Me {
  return makeMe({
    email_verified_at: '2026-01-01T00:00:00Z',
    created_at: '2026-01-01T00:00:00Z',
    ...overrides,
  });
}

function wrapper({ children }: { children: ReactNode }) {
  return <QueryClientProvider client={qc}>{children}</QueryClientProvider>;
}

beforeEach(() => {
  qc = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
  mock = new AxiosMockAdapter(api);
  // `pagination` is NOT optional padding: useNotifications' getNextPageParam
  // reads meta.pagination.next_cursor on every render, so a fixture without
  // it throws inside the screen the moment ANY other query re-renders it.
  mock
    .onGet('/notifications')
    .reply(200, { data: [], meta: { unread_count: 0, pagination: { next_cursor: null } } });
  mockRouter.push.mockClear();
});

afterEach(() => {
  mock.restore();
  qc.clear();
  useSessionStore.setState({ user: null, status: 'guest' });
});

it('hides the restaurant row from a user with no verified claim', () => {
  useSessionStore.setState({ user: me(), status: 'authed' });

  render(<ProfileScreen />, { wrapper });

  expect(screen.queryByTestId('profile-restaurant')).toBeNull();
});

it('shows it to a verified operator and routes to their offers', () => {
  useSessionStore.setState({ user: me({ is_restaurant_owner: true }), status: 'authed' });

  render(<ProfileScreen />, { wrapper });
  fireEvent.press(screen.getByTestId('profile-restaurant'));

  expect(mockRouter.push).toHaveBeenCalledWith('/restaurant/offers');
});

it('hides the suggested-changes row from a user with no venues (T-083)', () => {
  useSessionStore.setState({ user: me(), status: 'authed' });

  render(<ProfileScreen />, { wrapper });

  // Without a verified claim there are no venues, so the row would open a
  // screen that can only ever say "nothing here".
  expect(screen.queryByTestId('profile-suggestions')).toBeNull();
});

it('routes a verified operator to what people are proposing about their venues', () => {
  useSessionStore.setState({ user: me({ is_restaurant_owner: true }), status: 'authed' });

  render(<ProfileScreen />, { wrapper });
  fireEvent.press(screen.getByTestId('profile-suggestions'));

  expect(mockRouter.push).toHaveBeenCalledWith('/restaurant/suggestions');
});

it('shows a guest the way in and Settings, no account rows, and asks the API for nothing', async () => {
  useSessionStore.setState({ user: null, status: 'guest' });

  render(<ProfileScreen />, { wrapper });

  expect(screen.getByText('Create account')).toBeOnTheScreen();
  expect(screen.queryByText('Log out')).toBeNull();
  fireEvent.press(screen.getByTestId('profile-settings'));
  expect(mockRouter.push).toHaveBeenCalledWith('/settings');
  // `/notifications` would 401, and the client answers a 401 by leaving.
  await act(async () => {});
  expect(mock.history.get).toHaveLength(0);
});

it.each(['authed', 'guest'] as const)('leads to My cards, %s, since cards need no account', (status) => {
  useSessionStore.setState({ user: status === 'authed' ? me() : null, status });

  render(<ProfileScreen />, { wrapper });
  fireEvent.press(screen.getByTestId('profile-cards'));

  expect(mockRouter.push).toHaveBeenCalledWith('/cards');
});

it('takes someone who signs out to the welcome screen', async () => {
  mockRouter.replace.mockClear();
  mock.onPost('/auth/logout').reply(204);
  useSessionStore.setState({ user: me(), status: 'authed' });
  render(<ProfileScreen />, { wrapper });

  // The device takes a moment to forget the account, and the session ends first:
  // the screen with the button is gone by the time signing out is done.
  let forgotten = () => {};
  (SecureStore.deleteItemAsync as jest.Mock).mockImplementationOnce(() => new Promise<void>((done) => (forgotten = done)));

  fireEvent.press(screen.getByText('Log out'));
  await screen.findByTestId('guest-prompt');
  expect(mockRouter.replace).not.toHaveBeenCalled();
  await act(async () => forgotten());

  await waitFor(() => expect(mockRouter.replace).toHaveBeenCalledWith('/(auth)/welcome'));
});

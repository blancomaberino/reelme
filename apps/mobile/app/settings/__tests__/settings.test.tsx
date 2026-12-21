import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { fireEvent, render, screen } from '@testing-library/react-native';
import AxiosMockAdapter from 'axios-mock-adapter';
import * as SecureStore from 'expo-secure-store';
import type { ReactNode } from 'react';

import SettingsScreen from '../index';
import { api } from '@/api/client';
import { DEFAULT_LOCALE, useSettingsStore } from '@/stores/settings';
import { useSessionStore } from '@/stores/session';
import { makeMe } from '@/test/me-fixture';

// The two-step row reads the server, so the screen needs a QueryClient. These
// tests cover the DEVICE settings — language and currency — which stay local.
let qc: QueryClient;
let mock: AxiosMockAdapter;
function Providers({ children }: { children: ReactNode }) {
  return <QueryClientProvider client={qc}>{children}</QueryClientProvider>;
}

beforeEach(() => {
  mock = new AxiosMockAdapter(api);
  mock.onAny().reply(404);
  qc = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
  // Undo the global test override so we can prove the Spanish default.
  useSettingsStore.setState({ locale: DEFAULT_LOCALE });
  // A guest keeps the account rows (and their fetch) out of these cases.
  useSessionStore.setState({ user: null, status: 'guest' });
  (SecureStore.setItemAsync as jest.Mock).mockClear();
});

afterEach(() => mock.restore());

it('renders in Spanish by default', () => {
  render(<SettingsScreen />, { wrapper: Providers });
  expect(screen.getByText('Ajustes')).toBeOnTheScreen();
  expect(screen.getByText('Idioma')).toBeOnTheScreen();
});

it('offers a signed-in user no choice of AI model: an admin chooses it for everyone', () => {
  useSessionStore.setState({ user: makeMe(), status: 'authed' });
  render(<SettingsScreen />, { wrapper: Providers });

  expect(screen.getByText('Seguridad')).toBeOnTheScreen();
  expect(screen.queryByText(/modelo|claude|\bIA\b/i)).toBeNull();
});

it('flips to English, persists the choice, and re-renders live', () => {
  render(<SettingsScreen />, { wrapper: Providers });
  // Español is initially selected; tap English.
  fireEvent.press(screen.getByLabelText('English'));

  expect(useSettingsStore.getState().locale).toBe('en');
  expect(SecureStore.setItemAsync).toHaveBeenCalledWith('app_locale', 'en');
  // The header re-renders in English (same component, live locale switch).
  expect(screen.getByText('Settings')).toBeOnTheScreen();
});

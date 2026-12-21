import { onlineManager, QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, fireEvent, render, screen } from '@testing-library/react-native';
import AxiosMockAdapter from 'axios-mock-adapter';
import type { ReactNode } from 'react';

import MyCardsScreen from '../cards';
import { api } from '@/api/client';
import { useMapStore } from '@/stores/map';
import { useSessionStore } from '@/stores/session';
import { useSettingsStore } from '@/stores/settings';

import { mockRouter } from '../../jest.setup';

let qc: QueryClient;
let mock: AxiosMockAdapter;

function Providers({ children }: { children: ReactNode }) {
  return <QueryClientProvider client={qc}>{children}</QueryClientProvider>;
}

beforeEach(() => {
  qc = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
  mock = new AxiosMockAdapter(api);
  useSettingsStore.setState({ locale: 'en', myCards: [] });
});

afterEach(() => {
  mock.restore();
  qc.clear();
  useSettingsStore.setState({ myCards: [] });
});

it('checks a card on and off', async () => {
  mock.onGet('/places/payment-cards').reply(200, { data: [{ card: 'Santander', count: 5 }, { card: 'OCA', count: 1 }] });
  render(<MyCardsScreen />, { wrapper: Providers });

  const santander = await screen.findByLabelText('Santander, 5 places');
  expect(screen.getByText('5 places')).toBeOnTheScreen();
  expect(screen.getByText('1 place')).toBeOnTheScreen();
  expect(santander).not.toBeChecked();

  fireEvent.press(santander);
  expect(screen.getByLabelText('Santander, 5 places')).toBeChecked();
  expect(screen.getByLabelText('OCA, 1 place')).not.toBeChecked();

  fireEvent.press(screen.getByLabelText('Santander, 5 places'));
  expect(useSettingsStore.getState().myCards).toEqual([]);
});

it('keeps a chosen card no place carries any more, so it can be taken off', async () => {
  useSettingsStore.setState({ myCards: ['Creditel'] });
  mock.onGet('/places/payment-cards').reply(200, { data: [] });
  render(<MyCardsScreen />, { wrapper: Providers });

  fireEvent.press(await screen.findByLabelText('Creditel'));

  expect(useSettingsStore.getState().myCards).toEqual([]);
});

it('says when there are none, and when they could not load, and tries again', async () => {
  mock.onGet('/places/payment-cards').replyOnce(500).onGet('/places/payment-cards').reply(200, { data: [] });
  render(<MyCardsScreen />, { wrapper: Providers });

  expect(await screen.findByTestId('cards-error')).toBeOnTheScreen();
  expect(screen.queryByTestId('cards-empty')).toBeNull();

  fireEvent.press(screen.getByText('Try again'));
  expect(await screen.findByTestId('cards-empty')).toBeOnTheScreen();
});

it('says there is no connection instead of loading for ever, and asks by itself once there is', async () => {
  mock.onGet('/places/payment-cards').reply(200, { data: [{ card: 'OCA', count: 1 }] });
  onlineManager.setOnline(false);
  render(<MyCardsScreen />, { wrapper: Providers });

  expect(await screen.findByTestId('cards-offline')).toBeOnTheScreen();
  expect(screen.queryByTestId('cards-loading')).toBeNull();

  act(() => onlineManager.setOnline(true));
  expect(await screen.findByLabelText('OCA, 1 place')).toBeOnTheScreen();
});

it('shows on the map the places with a discount for the chosen cards, once there are any', async () => {
  mock.onGet('/places/payment-cards').reply(200, { data: [{ card: 'Santander', count: 5 }] });
  render(<MyCardsScreen />, { wrapper: Providers });
  const santander = await screen.findByLabelText('Santander, 5 places');
  expect(screen.queryByTestId('cards-show-on-map')).toBeNull();

  useMapStore.getState().setList({ id: '1', name: 'Viaje' });
  useMapStore.getState().togglePrice(4);
  fireEvent.press(santander);
  expect(screen.getByText('Show on the map')).toBeOnTheScreen();
  fireEvent.press(screen.getByTestId('cards-show-on-map'));

  expect(useMapStore.getState()).toMatchObject({ withMyCards: true, filters: { list: null, price_range: null } });
  expect(mockRouter.dismissTo).toHaveBeenCalledWith('/(main)/map');
  useMapStore.getState().clearFilters();
});

it('says it is their own map to somebody signed in', async () => {
  mock.onGet('/places/payment-cards').reply(200, { data: [] });
  useSettingsStore.setState({ myCards: ['Santander'] });
  useSessionStore.setState({ user: null, status: 'authed' });
  render(<MyCardsScreen />, { wrapper: Providers });

  expect(await screen.findByText('Show on my map')).toBeOnTheScreen();
  act(() => useSessionStore.setState({ status: 'guest' }));
});

it('says where the cards are kept', () => {
  mock.onGet('/places/payment-cards').reply(200, { data: [] });
  const { unmount } = render(<MyCardsScreen />, { wrapper: Providers });
  expect(screen.getByText(/Saved on this phone.*move to your account/)).toBeOnTheScreen();
  unmount();

  useSessionStore.setState({ status: 'authed' });
  render(<MyCardsScreen />, { wrapper: Providers });
  expect(screen.getByText(/Saved in your account/)).toBeOnTheScreen();
  expect(screen.queryByText(/on this phone/)).toBeNull();
  useSessionStore.setState({ status: 'guest' });
});

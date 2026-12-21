import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { fireEvent, render, screen } from '@testing-library/react-native';
import AxiosMockAdapter from 'axios-mock-adapter';
import type { ReactNode } from 'react';

import MyCardsScreen from '../cards';
import { api } from '@/api/client';
import { useSettingsStore } from '@/stores/settings';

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

  const santander = await screen.findByLabelText('Santander');
  expect(screen.getByText('5 places')).toBeOnTheScreen();
  expect(screen.getByText('1 place')).toBeOnTheScreen();
  expect(santander).not.toBeChecked();

  fireEvent.press(santander);
  expect(screen.getByLabelText('Santander')).toBeChecked();
  expect(screen.getByLabelText('OCA')).not.toBeChecked();

  fireEvent.press(screen.getByLabelText('Santander'));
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

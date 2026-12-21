import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import AxiosMockAdapter from 'axios-mock-adapter';
import type { ReactNode } from 'react';

import { api } from '@/api/client';
import { useSettingsStore } from '@/stores/settings';
import { FilterBar } from '@/components/map/filter-bar';
import { useMapStore } from '@/stores/map';
import { useSessionStore } from '@/stores/session';

import { mockRouter } from '../../../../jest.setup';

let mock: AxiosMockAdapter;
let qc: QueryClient;

function Providers({ children }: { children: ReactNode }) {
  return <QueryClientProvider client={qc}>{children}</QueryClientProvider>;
}

beforeEach(() => {
  qc = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
  mock = new AxiosMockAdapter(api);
  mock.onGet('/tags').reply(200, { data: [] });
  mock.onGet('/me/places/tags').reply(200, { data: [] });
  mock.onGet('/places/payment-cards').reply(200, { data: [] });
  useMapStore.getState().clearFilters();
});
afterEach(() => {
  mock.restore();
  qc.clear();
  useSessionStore.setState({ user: null, status: 'guest' });
});

it('keeps options behind the Filters button and toggles a price tier from the sheet', async () => {
  render(<FilterBar />, { wrapper: Providers });

  // The bar shows only the Filters button — no options until it is opened.
  expect(screen.queryByText('$$')).toBeNull();
  fireEvent.press(screen.getByLabelText('Filters'));

  // Price tier 2 renders as "$$" via the format helper.
  fireEvent.press(await screen.findByText('$$'));
  await waitFor(() => expect(useMapStore.getState().filters.price_range).toBe(2));
});

it('surfaces an applied filter as a removable chip without opening the sheet', async () => {
  useMapStore.getState().togglePrice(3); // pre-select "$$$"
  render(<FilterBar />, { wrapper: Providers });

  const chip = screen.getByLabelText('Remove $$$ filter');
  fireEvent.press(chip);
  await waitFor(() => expect(useMapStore.getState().filters.price_range).toBeNull());
});

it('toggles a payment-card filter from the sheet (T-079)', async () => {
  mock.onGet('/places/payment-cards').reply(200, {
    data: [
      { card: 'Santander', count: 5 },
      { card: 'Visa', count: 2 },
    ],
  });
  render(<FilterBar />, { wrapper: Providers });
  fireEvent.press(screen.getByLabelText('Filters'));

  fireEvent.press(await screen.findByText('💳 Santander'));
  await waitFor(() => expect(useMapStore.getState().filters.card).toBe('Santander'));

  // The selected card surfaces as an applied chip; removing it clears the card.
  fireEvent.press(await screen.findByLabelText('Remove 💳 Santander filter'));
  await waitFor(() => expect(useMapStore.getState().filters.card).toBeNull());
});

it("lists the person's own cards first", async () => {
  useSettingsStore.setState({ myCards: ['Visa'] });
  mock.onGet('/places/payment-cards').reply(200, {
    data: [
      { card: 'Santander', count: 5 },
      { card: 'Visa', count: 2 },
    ],
  });
  render(<FilterBar />, { wrapper: Providers });
  fireEvent.press(screen.getByLabelText('Filters'));

  const cards = (await screen.findAllByText(/^💳/)).map((pill) => pill.props.children);
  expect(cards).toEqual(['💳 Visa', '💳 Santander']);
  useSettingsStore.setState({ myCards: [] });
});

it('clear resets the facet filters but preserves an active list scope', async () => {
  useMapStore.getState().setList({ id: 'l1', name: 'Lisbon' });
  useMapStore.getState().togglePrice(2);
  render(<FilterBar />, { wrapper: Providers });
  fireEvent.press(screen.getByLabelText('Filters'));

  fireEvent.press(await screen.findByLabelText('Clear'));
  await waitFor(() => expect(useMapStore.getState().filters.price_range).toBeNull());
  // The saved-list scope (shown as the map banner) survives a facet clear.
  expect(useMapStore.getState().filters.list).toEqual({ id: 'l1', name: 'Lisbon' });
});

describe('with my cards', () => {
  beforeEach(() => {
    mock.onGet('/places/payment-cards').reply(200, { data: [{ card: 'Santander', count: 5 }] });
  });
  afterEach(() => useSettingsStore.setState({ myCards: [] }));

  it('is one tap in the sheet and one chip to take off', async () => {
    useSettingsStore.setState({ myCards: ['Visa', 'Santander'] });
    render(<FilterBar />, { wrapper: Providers });
    fireEvent.press(screen.getByLabelText('Filters'));

    fireEvent.press(await screen.findByText('With my cards'));
    expect(useMapStore.getState().withMyCards).toBe(true);

    fireEvent.press(await screen.findByLabelText('Remove With my cards filter'));
    expect(useMapStore.getState().withMyCards).toBe(false);
  });

  it('is there when the list of cards could not be loaded', async () => {
    mock.onGet('/places/payment-cards').reply(500);
    useSettingsStore.setState({ myCards: ['Visa'] });
    render(<FilterBar />, { wrapper: Providers });
    fireEvent.press(screen.getByLabelText('Filters'));

    expect(await screen.findByText('With my cards')).toBeOnTheScreen();
  });

  it('sends someone who has chosen none to choose them, and filters nothing', async () => {
    useSettingsStore.setState({ myCards: [] });
    useMapStore.getState().setWithMyCards(true);
    render(<FilterBar />, { wrapper: Providers });
    expect(screen.queryByLabelText('Remove With my cards filter')).toBeNull();
    fireEvent.press(screen.getByLabelText('Filters'));

    fireEvent.press(await screen.findByText('Choose my cards'));
    expect(mockRouter.push).toHaveBeenCalledWith('/cards');
  });
});

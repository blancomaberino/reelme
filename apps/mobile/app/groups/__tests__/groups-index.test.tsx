import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import AxiosMockAdapter from 'axios-mock-adapter';
import type { ReactNode } from 'react';

import ListsScreen from '../../lists/index';
import GroupsScreen from '../index';
import { api } from '@/api/client';
import type { PlaceListSummary } from '@/api/lists';

import { mockRouter } from '../../../jest.setup';

let mock: AxiosMockAdapter;
let qc: QueryClient;

function Providers({ children }: { children: ReactNode }) {
  return <QueryClientProvider client={qc}>{children}</QueryClientProvider>;
}

function summary(over: Partial<PlaceListSummary>): PlaceListSummary {
  return {
    id: '1', name: 'Mine', slug: 'mine', public_slug: null, is_public: false, is_group: false, role: 'owner',
    items_count: 2, created_at: null, updated_at: null, ...over,
  };
}

const GROUP = summary({ id: '2', name: 'Trip', is_group: true, role: 'member', members_count: 3 });

beforeEach(() => {
  qc = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
  mock = new AxiosMockAdapter(api);
  mockRouter.push.mockClear();
});
afterEach(() => {
  mock.restore();
  qc.clear();
});

it('shows groups under Groups and leaves the personal lists out', async () => {
  mock.onGet('/me/lists').reply(200, { data: [summary({}), GROUP] });

  render(<GroupsScreen />, { wrapper: Providers });

  expect(await screen.findByText('Trip')).toBeOnTheScreen();
  expect(screen.getByText(/3 people/)).toBeOnTheScreen();
  expect(screen.queryByText('Mine')).not.toBeOnTheScreen();
});

it('shows personal lists under Lists and leaves the groups out', async () => {
  // A row cached before groups existed has no `is_group`, and is a personal list.
  const { is_group: _dropped, ...old } = summary({ id: '3', name: 'Old one' });
  mock.onGet('/me/lists').reply(200, { data: [summary({}), GROUP, old] });

  render(<ListsScreen />, { wrapper: Providers });

  expect(await screen.findByText('Mine')).toBeOnTheScreen();
  expect(screen.getByText('Old one')).toBeOnTheScreen();
  expect(screen.queryByText('Trip')).not.toBeOnTheScreen();
});

it('creates a group from the empty screen and opens it', async () => {
  mock.onGet('/me/lists').reply(200, { data: [summary({})] });
  mock.onPost('/me/lists').reply(201, { data: summary({ id: '9', name: 'Friday', is_group: true }) });

  render(<GroupsScreen />, { wrapper: Providers });
  fireEvent.press(await screen.findByText('New group'));
  fireEvent.changeText(screen.getByPlaceholderText('Group name (e.g. Trip with friends)'), ' Friday ');
  fireEvent.press(screen.getByText('Create'));

  await waitFor(() =>
    expect(mockRouter.push).toHaveBeenCalledWith({ pathname: '/lists/[id]', params: { id: '9', name: 'Friday' } }),
  );
  expect(JSON.parse(mock.history.post[0].data)).toEqual({ name: 'Friday', is_group: true });
});

it('makes one group however many times it is asked while the first is on its way', async () => {
  mock.onGet('/me/lists').reply(200, { data: [] });
  mock.onPost('/me/lists').reply(201, { data: summary({ id: '9', name: 'Friday', is_group: true }) });

  render(<GroupsScreen />, { wrapper: Providers });
  fireEvent.press(await screen.findByText('New group'));
  const input = screen.getByPlaceholderText('Group name (e.g. Trip with friends)');
  fireEvent.changeText(input, 'Friday');
  fireEvent(input, 'submitEditing');
  fireEvent(input, 'submitEditing');

  await waitFor(() => expect(mockRouter.push).toHaveBeenCalledTimes(1));
  expect(mock.history.post).toHaveLength(1);
});

it('creates a plain list from Lists', async () => {
  mock.onGet('/me/lists').reply(200, { data: [] });
  mock.onPost('/me/lists').reply(201, { data: summary({ id: '9', name: 'Solo' }) });

  render(<ListsScreen />, { wrapper: Providers });
  fireEvent.press(await screen.findByLabelText('New list'));
  fireEvent.changeText(screen.getByPlaceholderText('List name (e.g. Portugal trip)'), 'Solo');
  fireEvent.press(screen.getByText('Create'));

  await waitFor(() => expect(mock.history.post).toHaveLength(1));
  expect(JSON.parse(mock.history.post[0].data)).toEqual({ name: 'Solo' });
});

it('says it could not load instead of claiming there are no groups', async () => {
  mock.onGet('/me/lists').reply(500);

  render(<GroupsScreen />, { wrapper: Providers });

  expect(await screen.findByText('Try again')).toBeOnTheScreen();
  expect(screen.queryByText(/Start a group/)).not.toBeOnTheScreen();
});

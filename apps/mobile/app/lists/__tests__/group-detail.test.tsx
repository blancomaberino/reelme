import { onlineManager, QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import AxiosMockAdapter from 'axios-mock-adapter';
import type { ReactNode } from 'react';
import { Alert, type AlertButton, RefreshControl, ScrollView, Share } from 'react-native';

import ListDetailScreen from '../[id]';
import { api } from '@/api/client';
import { queryKeys } from '@/api/keys';
import type { GroupMember, PlaceListDetail } from '@/api/lists';
import type { PlaceSummary } from '@/api/places';
import { useMapStore } from '@/stores/map';
import { useSessionStore } from '@/stores/session';

import { mockRouter } from '../../../jest.setup';

let mock: AxiosMockAdapter;
let qc: QueryClient;
let shareSpy: jest.SpyInstance;
let alertSpy: jest.SpyInstance;

const TOKEN = 'a'.repeat(40);

function Providers({ children }: { children: ReactNode }) {
  return <QueryClientProvider client={qc}>{children}</QueryClientProvider>;
}

const place: PlaceSummary = {
  id: '7', name: 'Clara', slug: 'clara', status: 'active', lat: -34.9, lng: -56.16,
  category: 'modern', price_range: 2, city: 'Montevideo', country_code: 'UY', source_count: 1,
  rating: { google: { value: null, count: 0 } }, distance_m: null, open_state: null, created_at: null,
};

const ana: GroupMember = { id: '10', username: 'ana', name: 'Ana', role: 'owner' };
const beto: GroupMember = { id: '11', username: 'beto', name: 'Beto', role: 'member' };

function group(over: Partial<PlaceListDetail> = {}): PlaceListDetail {
  return {
    id: '5', name: 'Trip', slug: 'trip', public_slug: null, is_public: false, is_group: true, role: 'owner',
    items_count: 1, members: [ana, beto],
    items: [{ note: null, position: 1, place, added_by: beto }],
    created_at: null, updated_at: null, ...over,
  };
}

function viewer(member: GroupMember) {
  useSessionStore.setState({ user: { id: member.id, username: member.username } as never, status: 'authed' });
}

/** Press a button of the last alert, by its label. */
function answer(label: string) {
  const buttons = alertSpy.mock.calls.at(-1)?.[2] as AlertButton[];
  const button = buttons.find((b) => b.text === label);
  expect(button).toBeDefined();
  button?.onPress?.();
}

beforeEach(() => {
  qc = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
  mock = new AxiosMockAdapter(api);
  mockRouter.params = { id: '5' };
  mockRouter.back.mockClear();
  shareSpy = jest.spyOn(Share, 'share').mockResolvedValue({ action: 'sharedAction' } as never);
  alertSpy = jest.spyOn(Alert, 'alert').mockImplementation(() => {});
  viewer(ana);
  useMapStore.setState({ filters: { ...useMapStore.getState().filters, list: null } });
});
afterEach(() => {
  onlineManager.setOnline(true);
  mock.restore();
  qc.clear();
  shareSpy.mockRestore();
  alertSpy.mockRestore();
});

/** No signal, with the group asked for again: the request waits. */
async function loseSignal() {
  onlineManager.setOnline(false);
  act(() => void qc.invalidateQueries({ queryKey: queryKeys.list('5') }));
  await waitFor(() => expect(qc.getQueryState(queryKeys.list('5'))?.fetchStatus).toBe('paused'));
}

it('invites with a link inside the message, the only part Android shares', async () => {
  mock.onGet('/me/lists/5').reply(200, { data: group() });
  mock.onPost('/me/lists/5/invite').reply(200, { data: { token: TOKEN } });

  render(<ListDetailScreen />, { wrapper: Providers });
  fireEvent.press(await screen.findByText('Invite'));

  await waitFor(() => expect(shareSpy).toHaveBeenCalledTimes(1));
  const { message } = shareSpy.mock.calls[0][0];
  expect(message).toContain('Trip');
  expect(message).toMatch(new RegExp(`(/g#|reelmap://group/)${TOKEN}$`));
});

it('never offers the public link on a group', async () => {
  mock.onGet('/me/lists/5').reply(200, { data: group() });

  render(<ListDetailScreen />, { wrapper: Providers });

  expect(await screen.findByLabelText('Delete group')).toBeOnTheScreen();
  expect(screen.queryByLabelText('Share list')).not.toBeOnTheScreen();
});

it('opens the shared map, told that it is a group’s', async () => {
  mock.onGet('/me/lists/5').reply(200, { data: group() });

  render(<ListDetailScreen />, { wrapper: Providers });
  fireEvent.press(await screen.findByLabelText('View on map'));

  expect(mockRouter.push).toHaveBeenCalledWith({
    pathname: '/(main)/map',
    params: expect.objectContaining({
      list: '5', listName: 'Trip', listKind: 'group', lat: '-34.9', lng: '-56.16', openedAt: expect.any(String),
    }),
  });
});

it('says who added each place', async () => {
  mock.onGet('/me/lists/5').reply(200, { data: group() });

  render(<ListDetailScreen />, { wrapper: Providers });

  expect(await screen.findByText('Added by @beto')).toBeOnTheScreen();
});

it('lets the owner put somebody out, but not themselves', async () => {
  mock.onGet('/me/lists/5').reply(200, { data: group() });
  mock.onDelete('/me/lists/5/members/11').reply(204);

  render(<ListDetailScreen />, { wrapper: Providers });
  fireEvent.press(await screen.findByTestId('group-people'));

  expect(screen.queryByLabelText('Remove @ana')).not.toBeOnTheScreen();
  fireEvent.press(screen.getByLabelText('Remove @beto'));
  expect(mock.history.delete).toHaveLength(0); // asked first
  answer('Remove');

  await waitFor(() => expect(mock.history.delete[0]?.url).toBe('/me/lists/5/members/11'));
});

it('takes somebody who had already left as removed', async () => {
  mock.onGet('/me/lists/5').replyOnce(200, { data: group() }).onGet('/me/lists/5').reply(200, { data: group({ members: [ana] }) });
  mock.onDelete('/me/lists/5/members/11').reply(404);

  render(<ListDetailScreen />, { wrapper: Providers });
  fireEvent.press(await screen.findByTestId('group-people'));
  fireEvent.press(screen.getByLabelText('Remove @beto'));
  answer('Remove');

  await waitFor(() => expect(screen.queryByLabelText('Remove @beto')).not.toBeOnTheScreen());
  expect(alertSpy).toHaveBeenCalledTimes(1); // the question, and no failure
});

it('lets a member report or block anybody else in the group, private profile or not', async () => {
  viewer(beto);
  mock.onGet('/me/lists/5').reply(200, { data: group({ role: 'member' }) });
  mock.onPost('/me/blocks/ana').reply(200, { data: {} });
  mock.onPost('/reports').reply(201, { data: {} });

  render(<ListDetailScreen />, { wrapper: Providers });
  fireEvent.press(await screen.findByTestId('group-people'));
  expect(screen.queryByLabelText('More about @beto')).not.toBeOnTheScreen(); // not on myself
  fireEvent.press(screen.getByLabelText('More about @ana'));
  // Android shows three buttons at most, and drops the rest without a word.
  expect((alertSpy.mock.calls.at(-1)?.[2] as AlertButton[]).length).toBeLessThanOrEqual(3);

  act(() => answer('Report'));
  expect(screen.getByTestId('report-reason-spam')).toBeOnTheScreen();

  fireEvent.press(screen.getByLabelText('More about @ana'));
  answer('Block');
  expect(mock.history.post).toHaveLength(0); // asked again first
  expect(alertSpy.mock.calls.at(-1)?.[1]).toContain('won’t put you back in the groups');
  answer('Block');
  await waitFor(() => expect(mock.history.post.map((r) => r.url)).toEqual(['/me/blocks/ana']));
});

it('cancels the invite link once the owner confirms', async () => {
  mock.onGet('/me/lists/5').reply(200, { data: group() });
  mock.onDelete('/me/lists/5/invite').reply(204);

  render(<ListDetailScreen />, { wrapper: Providers });
  fireEvent.press(await screen.findByTestId('group-people'));
  fireEvent.press(screen.getByText('Turn off the invite link'));
  expect(mock.history.delete).toHaveLength(0);
  answer('Turn off');

  await waitFor(() => expect(alertSpy).toHaveBeenLastCalledWith('The link no longer works.'));
  expect(mock.history.delete[0].url).toBe('/me/lists/5/invite');
});

it('lets the owner delete the group for everyone, once confirmed', async () => {
  mock.onGet('/me/lists/5').reply(200, { data: group() });
  mock.onDelete('/me/lists/5').reply(204);

  render(<ListDetailScreen />, { wrapper: Providers });
  fireEvent.press(await screen.findByLabelText('Delete group'));
  expect(alertSpy.mock.calls[0][1]).toContain('for everyone');
  expect(mock.history.delete).toHaveLength(0);
  answer('Delete');

  await waitFor(() => expect(mockRouter.back).toHaveBeenCalled());
  expect(mock.history.delete.map((r) => r.url)).toEqual(['/me/lists/5']);
});

it('gives a member no owner controls, and lets them leave', async () => {
  viewer(beto);
  useMapStore.getState().setList({ id: '5', name: 'Trip' });
  mock.onGet('/me/lists/5').reply(200, { data: group({ role: 'member' }) });
  mock.onDelete('/me/lists/5/members/11').reply(204);

  render(<ListDetailScreen />, { wrapper: Providers });
  fireEvent.press(await screen.findByTestId('group-people'));

  expect(screen.queryByText('Invite')).not.toBeOnTheScreen();
  expect(screen.queryByLabelText('Delete group')).not.toBeOnTheScreen();
  expect(screen.queryByLabelText('Remove @ana')).not.toBeOnTheScreen();
  expect(screen.queryByText('Turn off the invite link')).not.toBeOnTheScreen();

  fireEvent.press(screen.getByText('Leave group'));
  expect(mock.history.delete).toHaveLength(0);
  answer('Leave');

  await waitFor(() => expect(mockRouter.back).toHaveBeenCalled());
  expect(mock.history.delete[0].url).toBe('/me/lists/5/members/11');
  // The map was showing this group, and would keep asking for it.
  expect(useMapStore.getState().filters.list).toBeNull();
});

it('stays put and says so when leaving fails', async () => {
  viewer(beto);
  mock.onGet('/me/lists/5').reply(200, { data: group({ role: 'member' }) });
  mock.onDelete('/me/lists/5/members/11').reply(500);

  render(<ListDetailScreen />, { wrapper: Providers });
  fireEvent.press(await screen.findByTestId('group-people'));
  fireEvent.press(screen.getByText('Leave group'));
  answer('Leave');

  await waitFor(() => expect(alertSpy).toHaveBeenLastCalledWith('That didn’t work. Try again.'));
  expect(mockRouter.back).not.toHaveBeenCalled();
});

it('takes a group they are already out of as left', async () => {
  viewer(beto);
  mock.onGet('/me/lists/5').reply(200, { data: group({ role: 'member' }) });
  // The first answer got lost on the way.
  mock.onDelete('/me/lists/5/members/11').reply(404);

  render(<ListDetailScreen />, { wrapper: Providers });
  fireEvent.press(await screen.findByTestId('group-people'));
  fireEvent.press(screen.getByText('Leave group'));
  answer('Leave');

  await waitFor(() => expect(mockRouter.back).toHaveBeenCalled());
  expect(alertSpy).toHaveBeenCalledTimes(1); // only the question
});

it('shows the group as theirs when it became so before they could leave', async () => {
  viewer(beto);
  mock.onGet('/me/lists/5').replyOnce(200, { data: group({ role: 'member' }) })
    .onGet('/me/lists/5').reply(200, { data: group({ members: [{ ...beto, role: 'owner' }] }) });
  mock.onDelete('/me/lists/5/members/11').reply(422);

  render(<ListDetailScreen />, { wrapper: Providers });
  fireEvent.press(await screen.findByTestId('group-people'));
  fireEvent.press(screen.getByText('Leave group'));
  answer('Leave');

  expect(await screen.findByLabelText('Delete group')).toBeOnTheScreen();
  expect(screen.queryByText('Leave group')).not.toBeOnTheScreen();
  expect(mockRouter.back).not.toHaveBeenCalled();
});

const refreshControl = () =>
  screen.UNSAFE_getAllByType(ScrollView).map((s) => s.props.refreshControl).find(Boolean);

it('stops spinning when pulled with no signal, and still catches up afterwards', async () => {
  mock.onGet('/me/lists/5').replyOnce(200, { data: group() }).onGet('/me/lists/5').reply(200, { data: group({ name: 'Later' }) });

  render(<ListDetailScreen />, { wrapper: Providers });
  await screen.findByText('Added by @beto');
  onlineManager.setOnline(false);
  act(() => refreshControl().props.onRefresh());

  await waitFor(() => expect(qc.getQueryState(queryKeys.list('5'))?.fetchStatus).toBe('paused'));
  expect(refreshControl().props.refreshing).toBe(false);

  act(() => onlineManager.setOnline(true));
  expect(await screen.findByText('Later')).toBeOnTheScreen();
  await waitFor(() => expect(refreshControl().props.refreshing).toBe(false));
});

it('calls whoever is in charge the owner, not the one who started it', async () => {
  mock.onGet('/me/lists/5').reply(200, { data: group() });

  render(<ListDetailScreen />, { wrapper: Providers });
  fireEvent.press(await screen.findByTestId('group-people'));

  expect(screen.getByText('@ana · Group owner')).toBeOnTheScreen();
});

it('takes the group off the screen and the map once the viewer is out of it', async () => {
  viewer(beto);
  useMapStore.getState().setList({ id: '5', name: 'Trip' });
  mock.onGet('/me/lists/5').replyOnce(200, { data: group({ role: 'member' }) }).onGet('/me/lists/5').reply(404);

  render(<ListDetailScreen />, { wrapper: Providers });
  expect(await screen.findByText('Added by you')).toBeOnTheScreen();
  await waitFor(() => expect(qc.isFetching()).toBe(0));

  // Pulled to refresh after being put out: the last answer is still in the cache.
  refreshControl().props.onRefresh();

  await waitFor(() => expect(screen.queryByText('Added by you')).not.toBeOnTheScreen());
  expect(screen.queryByTestId('group-people')).not.toBeOnTheScreen();
  expect(useMapStore.getState().filters.list).toBeNull();
});

it('does not bring the group back when the signal goes after it was lost', async () => {
  viewer(beto);
  const row = { id: '5', name: 'Trip', is_group: true };
  const other = { id: '6', name: 'Work', is_group: true };
  qc.setQueryDefaults(queryKeys.lists(), { gcTime: Infinity });
  qc.setQueryData(queryKeys.lists(), [row, other]);
  qc.setQueryData(queryKeys.listsContaining('7'), [row, other]);
  mock.onGet('/me/lists/5').replyOnce(200, { data: group({ role: 'member' }) }).onGet('/me/lists/5').reply(404);

  render(<ListDetailScreen />, { wrapper: Providers });
  await screen.findByText('Added by you');
  await waitFor(() => expect(qc.isFetching()).toBe(0));
  await act(async () => refreshControl().props.onRefresh());
  await screen.findByText('No longer available');

  await loseSignal();

  expect(screen.getByText('No longer available')).toBeOnTheScreen();
  expect(screen.queryByText('Added by you')).not.toBeOnTheScreen();
  // Nor in the rows that are all there is to see offline; the other group stays.
  expect(qc.getQueryData(queryKeys.lists())).toEqual([other]);
  expect(qc.getQueryData(queryKeys.listsContaining('7'))).toEqual([other]);
});

it('keeps a group it still has on screen with no signal', async () => {
  mock.onGet('/me/lists/5').reply(200, { data: group() });

  render(<ListDetailScreen />, { wrapper: Providers });
  await screen.findByText('Added by @beto');
  await loseSignal();

  expect(screen.getByText('Added by @beto')).toBeOnTheScreen();
});

it('keeps showing the group when a refresh fails for any other reason', async () => {
  mock.onGet('/me/lists/5').replyOnce(200, { data: group() }).onGet('/me/lists/5').reply(500);

  render(<ListDetailScreen />, { wrapper: Providers });
  expect(await screen.findByText('Added by @beto')).toBeOnTheScreen();
  await act(async () => {
    await qc.refetchQueries();
  });
  expect(qc.getQueryState(queryKeys.list('5'))?.status).toBe('error');

  expect(screen.getByText('Added by @beto')).toBeOnTheScreen();
});

it('tints the pull-to-refresh spinner on both platforms', async () => {
  mock.onGet('/me/lists/5').reply(200, { data: group() });

  render(<ListDetailScreen />, { wrapper: Providers });
  await screen.findByText('Added by @beto');

  const control = refreshControl();
  expect(control.type).toBe(RefreshControl);
  // iOS reads one prop and Android the other; each ignores its counterpart.
  expect(control.props.tintColor).toBeTruthy();
  expect(control.props.colors).toEqual([control.props.tintColor]);
});

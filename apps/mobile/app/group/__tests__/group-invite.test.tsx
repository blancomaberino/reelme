import { onlineManager, QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import AxiosMockAdapter from 'axios-mock-adapter';
import type { ReactNode } from 'react';
import { Alert } from 'react-native';

import GroupInviteScreen from '../[token]';
import { api } from '@/api/client';
import { queryKeys } from '@/api/keys';
import type { GroupInvite } from '@/api/lists';
import { clearLocalSession } from '@/api/local-session';
import { postAuthRoute } from '@/lib/post-auth';
import { useSessionStore } from '@/stores/session';
import { useUiStore } from '@/stores/ui';

import { mockRouter } from '../../../jest.setup';

const TOKEN = 'b'.repeat(40);
let mock: AxiosMockAdapter;
let qc: QueryClient;
let alertSpy: jest.SpyInstance;

function Providers({ children }: { children: ReactNode }) {
  return <QueryClientProvider client={qc}>{children}</QueryClientProvider>;
}

const invite = (over: Partial<GroupInvite> = {}): GroupInvite => ({
  name: 'Trip', owner_username: 'ana', members_count: 2, items_count: 4, list_id: null, ...over,
});

const joined = { data: { id: '5', name: 'Trip', is_group: true } };

beforeEach(() => {
  qc = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
  mock = new AxiosMockAdapter(api);
  mockRouter.params = { token: TOKEN };
  mockRouter.replace.mockClear();
  alertSpy = jest.spyOn(Alert, 'alert').mockImplementation(() => {});
  useSessionStore.setState({ user: null, status: 'authed' });
  useUiStore.setState({ pendingShare: null, pendingGroupInvite: null });
});
afterEach(() => {
  mock.restore();
  qc.clear();
  alertSpy.mockRestore();
});

it('shows who is inviting and joins only when tapped', async () => {
  mock.onPost('/group-invites/preview').reply(200, { data: invite() });
  mock.onPost('/group-invites/accept').reply(200, joined);

  render(<GroupInviteScreen />, { wrapper: Providers });

  expect(await screen.findByText('@ana invited you to a group')).toBeOnTheScreen();
  expect(screen.getByText(/even if your profile is private/)).toBeOnTheScreen();
  // Opening the link asked what it is, and nothing else.
  expect(mock.history.post.map((r) => r.url)).toEqual(['/group-invites/preview']);

  fireEvent.press(screen.getByText('Join the group'));

  await waitFor(() =>
    expect(mockRouter.replace).toHaveBeenCalledWith({ pathname: '/lists/[id]', params: { id: '5', name: 'Trip' } }),
  );
  const accept = mock.history.post.at(-1);
  expect(accept?.url).toBe('/group-invites/accept');
  expect(JSON.parse(accept?.data)).toEqual({ token: TOKEN });
});

it('opens the group for somebody already in it, without joining again', async () => {
  mock.onPost('/group-invites/preview').reply(200, { data: invite({ list_id: '5' }) });

  render(<GroupInviteScreen />, { wrapper: Providers });
  fireEvent.press(await screen.findByText('You’re already in. Open it'));

  expect(mockRouter.replace).toHaveBeenCalledWith({ pathname: '/lists/[id]', params: { id: '5', name: 'Trip' } });
  expect(screen.queryByText('Join the group')).not.toBeOnTheScreen();
  expect(mock.history.post).toHaveLength(1);
});

it.each(['Create account', 'Log in'])('keeps the invite for a guest who taps %s, until signing in finishes', async (button) => {
  // A cold start: who they are is known only after the screen is up.
  useSessionStore.setState({ status: 'loading' });

  render(<GroupInviteScreen />, { wrapper: Providers });

  act(() => useSessionStore.setState({ status: 'guest' }));
  expect(await screen.findByText('You were invited to a group')).toBeOnTheScreen();
  expect(mock.history.post).toHaveLength(0);
  fireEvent.press(screen.getByText(button));

  // The sign-in is pushed ON TOP of this screen, which sees the new session first.
  mock.onPost('/group-invites/preview').reply(200, { data: invite() });
  act(() => useSessionStore.setState({ status: 'authed' }));
  expect(await screen.findByText('Join the group')).toBeOnTheScreen();

  expect(postAuthRoute()).toEqual({ pathname: '/group/[token]', params: { token: TOKEN } });
  // Used up: the next sign-in has nothing to resume.
  expect(postAuthRoute()).toBe('/(main)/map');
});

it('forgets the invite once a guest walks away from it, asked to sign in or not', async () => {
  useSessionStore.setState({ status: 'guest' });
  const first = render(<GroupInviteScreen />, { wrapper: Providers });
  await screen.findByText('Log in');
  expect(postAuthRoute()).toBe('/(main)/map');

  // To the sign-in, back here, and back again.
  fireEvent.press(screen.getByText('Log in'));
  expect(useUiStore.getState().pendingGroupInvite).toBe(TOKEN);
  first.unmount();

  expect(postAuthRoute()).toBe('/(main)/map');
});

it('leaves another invite alone when an older one closes', async () => {
  useSessionStore.setState({ status: 'guest' });
  const old = render(<GroupInviteScreen />, { wrapper: Providers });
  await screen.findByText('Log in');
  useUiStore.setState({ pendingGroupInvite: 'c'.repeat(40) });

  old.unmount();

  expect(useUiStore.getState().pendingGroupInvite).toBe('c'.repeat(40));
});

it('does not hold the invite for the next person when the session ends on this screen', async () => {
  mock.onPost('/group-invites/preview').reply(200, { data: invite() });
  render(<GroupInviteScreen />, { wrapper: Providers });
  await screen.findByText('Join the group');

  await act(() => clearLocalSession(qc));

  expect(await screen.findByText('You were invited to a group')).toBeOnTheScreen();
  expect(postAuthRoute()).toBe('/(main)/map');
});

it('says a dead invite is dead, with nothing to retry', async () => {
  mock.onPost('/group-invites/preview').reply(404);

  render(<GroupInviteScreen />, { wrapper: Providers });

  expect(await screen.findByText('This invitation no longer works')).toBeOnTheScreen();
  expect(screen.queryByText('Try again')).not.toBeOnTheScreen();
});

it('keeps a dead invite dead when the signal goes afterwards', async () => {
  mock.onPost('/group-invites/preview').replyOnce(200, { data: invite() });
  mock.onPost('/group-invites/preview').reply(404);
  render(<GroupInviteScreen />, { wrapper: Providers });
  await screen.findByText('Join the group');
  await act(async () => {
    await qc.refetchQueries();
  });
  await screen.findByText('This invitation no longer works');

  onlineManager.setOnline(false);
  act(() => void qc.invalidateQueries({ queryKey: queryKeys.groupInvite(TOKEN) }));
  await waitFor(() => expect(qc.getQueryState(queryKeys.groupInvite(TOKEN))?.fetchStatus).toBe('paused'));

  expect(screen.getByText('This invitation no longer works')).toBeOnTheScreen();
  expect(screen.queryByText('Join the group')).not.toBeOnTheScreen();
});

it('offers a retry when it simply could not load', async () => {
  mock.onPost('/group-invites/preview').replyOnce(500);
  mock.onPost('/group-invites/preview').reply(200, { data: invite() });

  render(<GroupInviteScreen />, { wrapper: Providers });
  fireEvent.press(await screen.findByText('Try again'));

  expect(await screen.findByText('Join the group')).toBeOnTheScreen();
});

it('keeps the invite on screen when asking again fails for lack of signal', async () => {
  mock.onPost('/group-invites/preview').replyOnce(200, { data: invite() });
  mock.onPost('/group-invites/preview').networkError();

  render(<GroupInviteScreen />, { wrapper: Providers });
  await screen.findByText('Join the group');
  await act(async () => {
    await qc.refetchQueries();
  });

  expect(qc.getQueryState(queryKeys.groupInvite(TOKEN))?.status).toBe('error');
  expect(screen.getByText('Join the group')).toBeOnTheScreen();
});

it('shows the invite as dead when it is cancelled before the tap, signal or not', async () => {
  mock.onPost('/group-invites/preview').replyOnce(200, { data: invite() });
  mock.onPost('/group-invites/preview').networkError();
  mock.onPost('/group-invites/accept').reply(404);

  render(<GroupInviteScreen />, { wrapper: Providers });
  fireEvent.press(await screen.findByText('Join the group'));

  expect(await screen.findByText('This invitation no longer works')).toBeOnTheScreen();
  expect(screen.queryByText('Join the group')).not.toBeOnTheScreen();
});

it.each([
  [422, 'This group is full.'],
  [500, 'We couldn’t add you. Try again.'],
])('explains a %i on joining', async (code, message) => {
  mock.onPost('/group-invites/preview').reply(200, { data: invite() });
  mock.onPost('/group-invites/accept').reply(code);

  render(<GroupInviteScreen />, { wrapper: Providers });
  fireEvent.press(await screen.findByText('Join the group'));

  await waitFor(() => expect(alertSpy).toHaveBeenCalledWith(message));
  // Only a 404 means the invite is dead.
  expect(await screen.findByText('Join the group')).toBeOnTheScreen();
  expect(mockRouter.replace).not.toHaveBeenCalled();
});

it('resumes a shared video before an invite, and the map when there is neither', () => {
  useUiStore.setState({ pendingShare: { url: 'https://instagram.com/reel/x', text: '' }, pendingGroupInvite: TOKEN });
  expect(postAuthRoute()).toBe('/(main)/share');

  useUiStore.setState({ pendingShare: null, pendingGroupInvite: null });
  expect(postAuthRoute()).toBe('/(main)/map');
});

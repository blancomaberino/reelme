import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import AxiosMockAdapter from 'axios-mock-adapter';
import { router, Stack } from 'expo-router';
import { act, fireEvent, renderRouter, screen, waitFor } from 'expo-router/testing-library';
import { Text } from 'react-native';

import AuthLayout from '../_layout';
import LoginScreen from '../login';
import RegisterScreen from '../register';
import WelcomeScreen from '../welcome';
import GroupInviteScreen from '../../group/[token]';
import Index from '../../index';
import { api } from '@/api/client';
import { safeBack } from '@/lib/nav';
import { useSessionStore } from '@/stores/session';
import { useUiStore } from '@/stores/ui';

// The real router: what is under test is the stack it keeps, which the suite's
// mock does not have.
jest.unmock('expo-router');
jest.unmock('react-native-safe-area-context');

const TOKEN = 'b'.repeat(40);
let mock: AxiosMockAdapter;
let qc: QueryClient;
let app: ReturnType<typeof renderRouter>;

function Root() {
  return (
    <QueryClientProvider client={qc}>
      <Stack screenOptions={{ headerShown: false }} />
    </QueryClientProvider>
  );
}

const stub = (label: string) =>
  function Stub() {
    return <Text>{label}</Text>;
  };

/** The names in the root stack, oldest first. */
const stack = () => {
  const root = app.getRouterState()?.routes[0].state as { routes: { name: string }[] };
  return root.routes.map((r) => r.name);
};

function open(initialUrl = '/') {
  app = renderRouter(
    {
      _layout: Root,
      index: Index,
      '(auth)/_layout': AuthLayout,
      '(auth)/welcome': WelcomeScreen,
      '(auth)/login': LoginScreen,
      '(auth)/register': RegisterScreen,
      '(auth)/verify-email': stub('Verify'),
      '(main)/map': stub('The map'),
      'group/[token]': GroupInviteScreen,
      'lists/[id]': stub('The group'),
      'place/[slug]': stub('A place'),
    },
    { initialUrl },
  );
}

async function logIn() {
  fireEvent.changeText(screen.getByLabelText('Email'), 'a@example.com');
  fireEvent.changeText(screen.getByLabelText('Password'), 'secret123!');
  fireEvent.press(screen.getByText('Log in'));
  await waitFor(() => expect(useSessionStore.getState().status).toBe('authed'));
}

beforeEach(() => {
  qc = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
  mock = new AxiosMockAdapter(api);
  mock.onPost('/auth/login').reply(200, {
    data: { token: 'tok_1', user: { id: '1', name: 'Ada', username: 'ada', email: 'a@example.com' } },
  });
  mock.onPost('/group-invites/preview').reply(200, {
    data: { name: 'Trip', owner_username: 'ana', members_count: 2, items_count: 4, list_id: null },
  });
  mock.onPost('/group-invites/accept').reply(200, { data: { id: '5', name: 'Trip', is_group: true } });
  useSessionStore.setState({ user: null, status: 'guest' });
  useUiStore.setState({ pendingShare: null, pendingGroupInvite: null });
});
afterEach(() => {
  mock.restore();
  qc.clear();
});

it('goes back to the map, not to Welcome, after joining from an invite opened over it', async () => {
  open();
  expect(await screen.findByText('Create account')).toBeOnTheScreen();
  act(() => router.push(`/group/${TOKEN}`));
  fireEvent.press(await screen.findByText('Log in'));
  await screen.findByLabelText('Email');
  // Three deep: the one at the bottom is what Back used to reach.
  expect(stack()).toEqual(['(auth)', 'group/[token]', '(auth)']);

  await logIn();
  fireEvent.press(await screen.findByText('Join the group'));
  expect(await screen.findByText('The group')).toBeOnTheScreen();
  expect(stack()).toEqual(['lists/[id]']);

  act(() => safeBack());
  expect(await screen.findByText('The map')).toBeOnTheScreen();
  expect(screen.queryByText('Create account')).not.toBeOnTheScreen();
});

it('leaves no sign-in behind a place opened over it either', async () => {
  open();
  act(() => router.push('/(auth)/login'));
  act(() => router.push('/place/clara'));
  act(() => router.push('/(auth)/login'));
  await screen.findByLabelText('Email');

  await logIn();

  expect(await screen.findByText('The map')).toBeOnTheScreen();
  expect(stack()).not.toContain('(auth)');
});

it('clears it for a session that did not come from a sign-in screen', async () => {
  open();
  act(() => router.push('/place/clara'));
  expect(stack()).toEqual(['(auth)', 'place/[slug]']);

  act(() => useSessionStore.setState({ status: 'authed' }));

  expect(await screen.findByText('A place')).toBeOnTheScreen();
  expect(stack()).toEqual(['place/[slug]']);
});

it('still takes a guest back to Welcome', async () => {
  open();
  act(() => router.push(`/group/${TOKEN}`));
  await screen.findByText('You were invited to a group');

  act(() => router.back());

  expect(await screen.findByTestId('welcome-explore')).toBeOnTheScreen();
});

it('lets somebody signed in confirm their email, and go back from it', async () => {
  useSessionStore.setState({ status: 'authed' });
  open();
  await screen.findByText('The map');
  act(() => router.push({ pathname: '/(auth)/verify-email', params: { email: 'a@example.com' } }));

  expect(await screen.findByText('Verify')).toBeOnTheScreen();
  act(() => router.back());
  expect(await screen.findByText('The map')).toBeOnTheScreen();
});

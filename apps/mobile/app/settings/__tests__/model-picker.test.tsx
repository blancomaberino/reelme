import { onlineManager, QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import AxiosMockAdapter from 'axios-mock-adapter';
import type { ReactNode } from 'react';
import { Alert } from 'react-native';

import SettingsScreen from '../index';
import { api } from '@/api/client';
import type { AnalysisModel } from '@/api/influencers';
import { queryKeys } from '@/api/keys';
import type { Me } from '@/api/types';
import { useSessionStore } from '@/stores/session';
import { makeMe } from '@/test/me-fixture';

/**
 * The analysis-model picker in Settings (T-020 API, T-039 UI).
 *
 * Unlike language and currency — which are device state in a zustand store —
 * this is *account* state on the server, so it is authed-only and a tap is a
 * network write.
 *
 * MODELS is typed from `@reelmap/contracts`, and ModelCatalogApiTest validates
 * the live response against the same schema. An earlier version of this file
 * invented its own payload (`label`, `provider`, `available`) and stayed green
 * while every real row was unlabeled and disabled.
 */

let mock: AxiosMockAdapter;
let qc: QueryClient;

const MODELS: AnalysisModel[] = [
  { id: 'auto', display_name: 'Auto (recommended)', engine: 'auto', cost_class: 'cheap', default: true },
  { id: 'qwen2.5-vl:7b', display_name: 'qwen2.5-vl:7b', engine: 'local', cost_class: 'free', default: false },
  {
    id: 'claude-opus-5-5',
    display_name: 'Claude Opus 5.5',
    engine: 'anthropic',
    cost_class: 'premium',
    price_prompt_per_mtok: 4,
    price_completion_per_mtok: 20,
    default: false,
  },
  {
    id: 'claude-sonnet-5-5',
    display_name: 'Claude Sonnet 5.5',
    engine: 'anthropic',
    cost_class: 'standard',
    price_prompt_per_mtok: 2,
    price_completion_per_mtok: 10,
    default: false,
  },
];

const row = (id: string) => screen.findByTestId(`settings-model-${id}`);

function me(over: Partial<Me> = {}): Me {
  return makeMe({ name: 'Ada', username: 'ada', email: 'ada@example.com', ...over });
}

function Providers({ children }: { children: ReactNode }) {
  return <QueryClientProvider client={qc}>{children}</QueryClientProvider>;
}

beforeEach(() => {
  qc = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 }, mutations: { retry: 0 } } });
  mock = new AxiosMockAdapter(api);
  mock.onGet('/analysis/models').reply(200, { data: { models: MODELS } });
  useSessionStore.setState({ user: me(), status: 'authed' });
});

afterEach(() => {
  onlineManager.setOnline(true);
  jest.restoreAllMocks();
  mock.restore();
  qc.clear();
});

it('names every model, says where it runs and what it costs', async () => {
  render(<SettingsScreen />, { wrapper: Providers });

  // The whole label at once: a row that lost any part of it reads as broken.
  expect((await row('auto')).props.accessibilityLabel).toBe(
    'Automatic, Starts with a low-cost model and moves up only if needed, Low cost',
  );
  expect((await row('qwen2.5-vl:7b')).props.accessibilityLabel).toBe(
    'qwen2.5-vl:7b, Reelmap’s own server; uses a hosted model if it can’t answer, Free',
  );
  expect((await row('claude-sonnet-5-5')).props.accessibilityLabel).toBe('Claude Sonnet 5.5, Anthropic, Medium cost');
  expect((await row('claude-opus-5-5')).props.accessibilityLabel).toBe('Claude Opus 5.5, Anthropic, High cost');

  // …and on screen, not only for a screen reader.
  expect(screen.getByText('Claude Opus 5.5')).toBeTruthy();
  expect(screen.getByText('High cost')).toBeTruthy();
});

it('offers every listed model as selectable', async () => {
  render(<SettingsScreen />, { wrapper: Providers });
  await row('auto');

  for (const m of MODELS) {
    expect((await row(m.id)).props.accessibilityState).toMatchObject({ disabled: false });
  }
  expect(screen.queryByText('Unavailable right now')).toBeNull();
});

it('defaults the selection to auto when nothing is stored', async () => {
  render(<SettingsScreen />, { wrapper: Providers });

  // `preferred_analysis_model: null` means auto — the picker must show that as
  // a positive choice, not as "nothing selected".
  expect((await row('auto')).props.accessibilityState).toMatchObject({ selected: true });
  expect((await row('claude-opus-5-5')).props.accessibilityState).toMatchObject({ selected: false });
});

it('marks the stored model as selected', async () => {
  useSessionStore.setState({ user: me({ preferred_analysis_model: 'claude-sonnet-5-5' }), status: 'authed' });

  render(<SettingsScreen />, { wrapper: Providers });

  expect((await row('claude-sonnet-5-5')).props.accessibilityState).toMatchObject({ selected: true });
  expect((await row('auto')).props.accessibilityState).toMatchObject({ selected: false });
  expect(screen.queryByTestId('settings-model-missing')).toBeNull();
});

it('keeps a stored model that left the catalog on screen, unselectable', async () => {
  useSessionStore.setState({ user: me({ preferred_analysis_model: 'llava:13b' }), status: 'authed' });

  render(<SettingsScreen />, { wrapper: Providers });

  const missing = await screen.findByTestId('settings-model-missing');
  expect(missing.props.accessibilityLabel).toBe('llava:13b, Unavailable right now');
  expect(missing.props.accessibilityState).toMatchObject({ selected: true, disabled: true });

  fireEvent.press(missing);
  expect(mock.history.put).toHaveLength(0);
});

it('keeps the loaded list when a later refresh fails', async () => {
  render(<SettingsScreen />, { wrapper: Providers });
  await row('auto');
  mock.onGet('/analysis/models').reply(500);

  await act(() => qc.refetchQueries({ queryKey: queryKeys.analysisModels() }));

  expect(qc.getQueryState(queryKeys.analysisModels())?.status).toBe('error');
  expect(screen.getByTestId('settings-model-auto')).toBeTruthy();
  expect(screen.queryByText('Something went wrong. Please try again.')).toBeNull();
});

it('says so when it is offline with nothing loaded yet', async () => {
  onlineManager.setOnline(false);

  render(<SettingsScreen />, { wrapper: Providers });

  expect(await screen.findByText('No connection. Check your network and try again.')).toBeTruthy();
});

it('loads the list again on retry', async () => {
  mock.onGet('/analysis/models').reply(500);
  render(<SettingsScreen />, { wrapper: Providers });
  const retry = await screen.findByText('Try again');

  mock.onGet('/analysis/models').reply(200, { data: { models: MODELS } });
  fireEvent.press(retry);

  expect(await row('auto')).toBeTruthy();
});

it('tells the user when a pick is refused, and re-reads the list', async () => {
  const alert = jest.spyOn(Alert, 'alert').mockImplementation(() => {});
  mock.onPut('/me/analysis-preference').reply(422);

  render(<SettingsScreen />, { wrapper: Providers });
  fireEvent.press(await row('qwen2.5-vl:7b'));

  await waitFor(() => expect(alert).toHaveBeenCalledWith('Something went wrong. Please try again.'));
  await waitFor(() => expect(mock.history.get.filter((r) => r.url === '/analysis/models')).toHaveLength(2));
  expect((await row('auto')).props.accessibilityState).toMatchObject({ selected: true, checked: true });
});

it('says the catalog failed to load, and does not call the stored model unavailable', async () => {
  useSessionStore.setState({ user: me({ preferred_analysis_model: 'claude-sonnet-5-5' }), status: 'authed' });
  mock.onGet('/analysis/models').reply(500);

  render(<SettingsScreen />, { wrapper: Providers });

  expect(await screen.findByText('Something went wrong. Please try again.')).toBeTruthy();
  expect(screen.queryByTestId('settings-model-missing')).toBeNull();
});

it('persists a pick and updates the session so the checkmark moves', async () => {
  mock
    .onPut('/me/analysis-preference')
    .reply(200, { data: { user: me({ preferred_analysis_model: 'claude-sonnet-5-5' }) } });

  render(<SettingsScreen />, { wrapper: Providers });
  fireEvent.press(await row('claude-sonnet-5-5'));

  await waitFor(() => expect(mock.history.put).toHaveLength(1));
  expect(JSON.parse(mock.history.put[0].data)).toEqual({ model: 'claude-sonnet-5-5' });
  await waitFor(async () =>
    expect((await row('claude-sonnet-5-5')).props.accessibilityState).toMatchObject({ selected: true }),
  );
  expect((await row('auto')).props.accessibilityState).toMatchObject({ selected: false });
});

it('is hidden from a guest, and does not fetch the catalog', async () => {
  useSessionStore.setState({ user: null, status: 'guest' });

  render(<SettingsScreen />, { wrapper: Providers });

  // Language and currency still render — they are device settings.
  expect(await screen.findByText('Español')).toBeTruthy();
  expect(screen.queryByText('Analysis model')).toBeNull();
  expect(mock.history.get.filter((r) => r.url === '/analysis/models')).toHaveLength(0);
});

it('still lets a signed-in user change language and currency', async () => {
  // The picker is additive — it must not have displaced the device settings.
  render(<SettingsScreen />, { wrapper: Providers });

  expect(await screen.findByText('English')).toBeTruthy();
  expect(screen.getByText('$$$')).toBeTruthy();
});

it('says a pick failed for lack of connection, not just that something went wrong', async () => {
  const alert = jest.spyOn(Alert, 'alert').mockImplementation(() => {});
  mock.onPut('/me/analysis-preference').networkError();

  render(<SettingsScreen />, { wrapper: Providers });
  fireEvent.press(await row('qwen2.5-vl:7b'));

  await waitFor(() => expect(alert).toHaveBeenCalledWith('No connection. Check your network and try again.'));
});

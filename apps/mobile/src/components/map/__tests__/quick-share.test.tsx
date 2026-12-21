import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { fireEvent, render, screen, waitFor } from '@testing-library/react-native';
import AxiosMockAdapter from 'axios-mock-adapter';
import type { ReactNode } from 'react';

import { api } from '@/api/client';
import type { SharePlace } from '@/api/shares';
import { QuickShareModal } from '@/components/map/quick-share';

import { mockRouter } from '../../../../jest.setup';

let mock: AxiosMockAdapter;
let qc: QueryClient;

function Providers({ children }: { children: ReactNode }) {
  return <QueryClientProvider client={qc}>{children}</QueryClientProvider>;
}

beforeEach(() => {
  qc = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
  mock = new AxiosMockAdapter(api);
});
afterEach(() => {
  mock.restore();
  qc.clear();
});

it('submits a pasted link and hands back the published place', async () => {
  const place: SharePlace = { id: 'p1', name: 'Time Out Market', lat: 38.7, lng: -9.1 };
  let sentBody: Record<string, unknown> | null = null;
  mock.onPost('/shares').reply((cfg) => {
    sentBody = JSON.parse(cfg.data);
    return [202, { data: { id: 's1', status: 'pending' } }];
  });
  mock.onGet('/shares/s1').reply(200, {
    data: { id: 's1', status: 'published', status_history: [], source_post: {}, analysis: null, failure: null, place },
  });

  const invalidated = jest.spyOn(qc, 'invalidateQueries');
  const onPublished = jest.fn();
  const onClose = jest.fn();
  render(<QuickShareModal visible onClose={onClose} onPublished={onPublished} />, { wrapper: Providers });

  fireEvent.changeText(screen.getByPlaceholderText(/Paste a link/), 'https://instagram.com/reel/abc');
  fireEvent.press(screen.getByLabelText('Add'));

  // A URL-looking input is sent as `url`, not `caption`.
  await waitFor(() => expect(sentBody).toEqual(expect.objectContaining({ url: 'https://instagram.com/reel/abc' })));
  // On publish, the place is handed back and the popup closes.
  await waitFor(() => expect(onPublished).toHaveBeenCalledWith(place));
  await waitFor(() => expect(onClose).toHaveBeenCalled());
  expect(invalidated).toHaveBeenCalledWith({ queryKey: ['places', 'map'] });
});

it('sends free text as a caption, not a url', async () => {
  let sentBody: Record<string, unknown> | null = null;
  mock.onPost('/shares').reply((cfg) => {
    sentBody = JSON.parse(cfg.data);
    return [202, { data: { id: 's2', status: 'pending' } }];
  });
  mock.onGet('/shares/s2').reply(200, {
    data: { id: 's2', status: 'review', status_history: [], source_post: {}, analysis: null, failure: null, place: null },
  });

  const onPublished = jest.fn();
  render(<QuickShareModal visible onClose={() => {}} onPublished={onPublished} />, { wrapper: Providers });

  fireEvent.changeText(screen.getByPlaceholderText(/Paste a link/), 'Best tacos in Lisbon');
  fireEvent.press(screen.getByLabelText('Add'));

  await waitFor(() => expect(sentBody).toEqual(expect.objectContaining({ caption: 'Best tacos in Lisbon' })));
  // A non-published terminal state surfaces a message + retry instead of closing.
  expect(await screen.findByText('Share another')).toBeOnTheScreen();
  expect(onPublished).not.toHaveBeenCalled();

  // "Share another" drops the mutation and returns to the empty input.
  fireEvent.press(screen.getByText('Share another'));
  expect(await screen.findByPlaceholderText(/Paste a link/)).toBeOnTheScreen();
});

/** Submit a link and land on the given stopped share. */
async function submitInto(share: Record<string, unknown>, onClose = jest.fn()) {
  mock.onPost('/shares').reply(202, { data: { id: 's3', status: 'pending' } });
  mock.onGet('/shares/s3').reply(200, {
    data: { id: 's3', status_history: [], source_post: {}, analysis: null, failure: null, place: null, ...share },
  });
  render(<QuickShareModal visible onClose={onClose} onPublished={jest.fn()} />, { wrapper: Providers });
  fireEvent.changeText(screen.getByPlaceholderText(/Paste a link/), 'https://instagram.com/reel/abc');
  fireEvent.press(screen.getByLabelText('Add'));
  await screen.findByText('Share another');
  return onClose;
}

it('sends a share that needs review to the review form, closing itself first', async () => {
  const onClose = await submitInto({
    status: 'review',
    analysis: { extraction: { places: [{ name: 'La Pasiva' }] } },
  });

  mockRouter.push.mockClear();
  fireEvent.press(screen.getByText('Review & publish'));

  expect(onClose.mock.invocationCallOrder[0]).toBeLessThan(mockRouter.push.mock.invocationCallOrder[0]);
  expect(mockRouter.push).toHaveBeenCalledWith({ pathname: '/shares/[id]/review', params: { id: 's3' } });
});

it('publishes the best guess without leaving the map', async () => {
  const onClose = await submitInto({ status: 'review', can_publish_best_guess: true });
  mockRouter.push.mockClear();
  mock.onPost('/shares/s3/publish-best-guess').reply(200, {
    data: { id: 's3', status: 'analyzing', status_history: [], source_post: {} },
  });

  fireEvent.press(screen.getByText('Publish anyway'));

  await waitFor(() => expect(mock.history.post.map((r) => r.url)).toContain('/shares/s3/publish-best-guess'));
  expect(onClose).not.toHaveBeenCalled();
  expect(mockRouter.push).not.toHaveBeenCalled();
});

it('offers a retry, and no review form, when nothing was extracted', async () => {
  await submitInto({ status: 'review', failure: { code: 'fetch_unavailable', message: 'x' } });

  expect(screen.getByText('Try again')).toBeOnTheScreen();
  expect(screen.queryByText('Review & publish')).toBeNull();
  expect(screen.queryByText('Publish anyway')).toBeNull();

  mock.onPost('/shares/s3/retry').reply(500);
  fireEvent.press(screen.getByText('Try again'));
  expect(await screen.findByRole('alert')).toHaveTextContent('Something went wrong. Please try again.');
});

it('gives a private post a way out: adding it by hand', async () => {
  const onClose = await submitInto({ status: 'review', failure: { code: 'fetch_auth_required', message: 'x' } });
  expect(screen.queryByText('Try again')).toBeNull();

  fireEvent.press(screen.getByText('Add by hand'));

  expect(onClose).toHaveBeenCalled();
  expect(mockRouter.push).toHaveBeenCalledWith('/(main)/share');
});

it('sends someone out of analyses to the settings that change it', async () => {
  const onClose = await submitInto({ status: 'review', failure: { code: 'quota_exhausted', message: 'x' } });

  fireEvent.press(screen.getByText('AI model settings'));

  expect(onClose).toHaveBeenCalled();
  expect(mockRouter.push).toHaveBeenCalledWith('/settings');
});

it('names the stage and says closing is safe while the share is processing', async () => {
  mock.onPost('/shares').reply(202, { data: { id: 's4', status: 'pending' } });
  mock.onGet('/shares/s4').reply(200, { data: { id: 's4', status: 'analyzing', status_history: [], source_post: {} } });
  render(<QuickShareModal visible onClose={jest.fn()} onPublished={jest.fn()} />, { wrapper: Providers });
  fireEvent.changeText(screen.getByPlaceholderText(/Paste a link/), 'https://instagram.com/reel/abc');
  fireEvent.press(screen.getByLabelText('Add'));

  expect(await screen.findByText('Finding the place')).toBeOnTheScreen();
  expect(screen.getByText(/You can close this/)).toBeOnTheScreen();
});

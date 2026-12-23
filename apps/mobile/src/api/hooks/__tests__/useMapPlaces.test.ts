import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { renderHook, waitFor } from '@testing-library/react-native';
import AxiosMockAdapter from 'axios-mock-adapter';
import { createElement, type ReactNode } from 'react';
import { Alert } from 'react-native';

import { api } from '@/api/client';
import type { Region } from '@/lib/geo';
import { fitRegion } from '@/lib/map-region';

import { type MapFilters, queryKeys } from '@/api/keys';

import { useMapStore } from '@/stores/map';

import { useList } from '../useLists';
import { useMapPlaces } from '../useMapPlaces';

let mock: AxiosMockAdapter;
let qc: QueryClient;

const REGION: Region = { latitude: -34.9, longitude: -56.16, latitudeDelta: 0.15, longitudeDelta: 0.15 };

const RESPONSE = {
  data: { pins: [], clusters: [] },
  meta: { zoom: 11, total_in_bbox: 0, clustered: true },
};

function wrapper({ children }: { children: ReactNode }) {
  return createElement(QueryClientProvider, { client: qc }, children);
}

beforeEach(() => {
  qc = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
  mock = new AxiosMockAdapter(api);
  mock.onGet('/map/places').reply(200, RESPONSE);
});

afterEach(() => {
  mock.restore();
  qc.clear();
});

it('requests /map/places with bbox + integer zoom', async () => {
  const { result } = renderHook(() => useMapPlaces(REGION, {}), { wrapper });
  await waitFor(() => expect(result.current.isSuccess).toBe(true));

  const req = mock.history.get[0];
  expect(req.params.bbox).toMatch(/^-?\d+\.\d+,-?\d+\.\d+,-?\d+\.\d+,-?\d+\.\d+$/);
  expect(Number.isInteger(req.params.zoom)).toBe(true);
});

describe('a frame wider than the API answers', () => {
  const madrid = { lat: 40.4168, lng: -3.7038 };
  const montevideo = { lat: -34.9011, lng: -56.1645 };
  const wide = fitRegion([montevideo, madrid])!;

  const boxFor = async (filters: MapFilters, region = wide): Promise<number[]> => {
    const { result } = renderHook(() => useMapPlaces(region, filters), { wrapper });
    await waitFor(() => expect(result.current.isSuccess).toBe(true));
    return mock.history.get[0].params.bbox.split(',').map(Number);
  };

  it('asks for all of it for a list, whose own places bound the answer', async () => {
    const [minLng, minLat, maxLng, maxLat] = await boxFor({ list: { id: '5', name: 'Lejos', isGroup: true } });
    for (const { lat, lng } of [montevideo, madrid]) {
      expect(lat > minLat && lat < maxLat && lng > minLng && lng < maxLng).toBe(true);
    }
    expect(maxLat - minLat).toBeGreaterThan(90);
  });

  // The API takes no box across the 180° meridian, and cutting it there loses
  // whatever is on the other side.
  it('asks all the way round for a list seen across the 180° meridian', async () => {
    const pacific = { latitude: -16, longitude: -177, latitudeDelta: 6, longitudeDelta: 14 };
    const [minLng, minLat, maxLng, maxLat] = await boxFor({ list: { id: '5', name: 'Islas', isGroup: true } }, pacific);
    expect([minLng, maxLng]).toEqual([-180, 180]);
    expect(maxLat - minLat).toBeLessThan(12);
  });

  // Where the map is left when the list's filter is taken off.
  it('asks for the middle of it otherwise, not for a box that is refused', async () => {
    const [minLng, minLat, maxLng, maxLat] = await boxFor({ filter: 'mine' });
    expect(maxLng - minLng).toBeLessThanOrEqual(90);
    expect(maxLat - minLat).toBeLessThanOrEqual(90);
    expect((minLng + maxLng) / 2).toBeCloseTo(wide.longitude, 3);
    expect((minLat + maxLat) / 2).toBeCloseTo(wide.latitude, 3);
  });
});

// What is on screen against what was asked about: the difference is what the map
// must not call empty.
it.each([
  ['Montevideo and Stockholm, no list', { latitude: 12.2, longitude: -19, latitudeDelta: 132, longitudeDelta: 98 }, {}, true],
  ['wide only from side to side', { latitude: 0, longitude: 0, latitudeDelta: 60, longitudeDelta: 95 }, {}, true],
  ['across the 180° meridian, no list', { latitude: -16, longitude: -176.7, latitudeDelta: 6, longitudeDelta: 13.7 }, {}, true],
  ['as wide as one request takes', { latitude: 0, longitude: 0, latitudeDelta: 89, longitudeDelta: 89 }, {}, false],
  ['a city', REGION, {}, false],
  ['a list, however wide', { latitude: 12.2, longitude: -170, latitudeDelta: 170, longitudeDelta: 98 }, { list: { id: '5', name: 'Lejos' } }, false],
])('says whether the answer covers the screen: %s', async (_name, region, filters, partial) => {
  const { result } = renderHook(() => useMapPlaces(region, filters), { wrapper });
  await waitFor(() => expect(result.current.isSuccess).toBe(true));
  expect(result.current.partial).toBe(partial);
});

it('reuses the cache for a tiny pan (same quantized key → no new request)', async () => {
  const { result, rerender } = renderHook<ReturnType<typeof useMapPlaces>, { r: Region }>(
    ({ r }) => useMapPlaces(r, {}),
    { wrapper, initialProps: { r: REGION } },
  );
  await waitFor(() => expect(result.current.isSuccess).toBe(true));
  const first = mock.history.get.length;

  // Nudge the center by a hair — within one grid cell.
  rerender({ r: { ...REGION, latitude: REGION.latitude + 0.00005 } });
  await waitFor(() => expect(result.current.isSuccess).toBe(true));
  expect(mock.history.get.length).toBe(first);
});

it('refetches when a filter changes', async () => {
  const { result, rerender } = renderHook<ReturnType<typeof useMapPlaces>, { f: { price_range?: number } }>(
    ({ f }) => useMapPlaces(REGION, f),
    { wrapper, initialProps: { f: {} } },
  );
  await waitFor(() => expect(result.current.isSuccess).toBe(true));
  const first = mock.history.get.length;

  rerender({ f: { price_range: 3 } });
  await waitFor(() => expect(mock.history.get.length).toBe(first + 1));
  expect(mock.history.get[first].params.price_range).toBe(3);
});

it('asks again for places with any of my cards, and only then sends them', async () => {
  const { result, rerender } = renderHook<ReturnType<typeof useMapPlaces>, { f: { cards?: string[] } }>(
    ({ f }) => useMapPlaces(REGION, f),
    { wrapper, initialProps: { f: {} } },
  );
  await waitFor(() => expect(result.current.isSuccess).toBe(true));
  expect(mock.history.get[0].params).not.toHaveProperty(['cards[]']);

  rerender({ f: { cards: ['Santander', 'Itaú'] } });
  await waitFor(() => expect(mock.history.get).toHaveLength(2));
  expect(mock.history.get[1].params['cards[]']).toEqual(['Santander', 'Itaú']);
});

it('does not fetch when region is null', async () => {
  const { result } = renderHook(() => useMapPlaces(null, {}), { wrapper });
  // Give react-query a tick; it must stay disabled (no request).
  await waitFor(() => expect(result.current.fetchStatus).toBe('idle'));
  expect(mock.history.get.length).toBe(0);
});

// --- T-156: the viewer point, and the loop it has to survive ---

// Deliberately NOT on a 4-decimal rounding boundary: the drift case below is
// about the quantization step, not about which way `toFixed` breaks a tie.
const VIEWER = { latitude: -34.90112, longitude: -56.16452 };

it('sends near=lat,lng when the viewer shared a position, and omits it otherwise', async () => {
  const { result } = renderHook(() => useMapPlaces(REGION, {}, VIEWER), { wrapper });
  await waitFor(() => expect(result.current.isSuccess).toBe(true));
  // Quantized to ~11 m — asserted as the exact string, because a change in
  // precision changes the cache key and therefore how often the map refetches.
  expect(mock.history.get[0].params.near).toBe('-34.9011,-56.1645');

  // A DIFFERENT viewport, deliberately: `near` is no longer part of the cache
  // key, so asking the same one again would be served from cache and issue no
  // request at all — a green test that measured nothing.
  const elsewhere = { ...REGION, latitude: REGION.latitude + 0.5 };
  const without = renderHook(() => useMapPlaces(elsewhere, {}, null), { wrapper });
  await waitFor(() => expect(without.result.current.isSuccess).toBe(true));
  // ABSENT, not empty: the API 422s a malformed `near` rather than ignoring it,
  // so an empty string would fail the whole request.
  expect('near' in mock.history.get[1].params).toBe(false);
});

it('keeps the viewer point OUT of the cache key, so an offline cold start still hits', async () => {
  // The regression this pins (T-103 × T-156): the personal map is persisted to
  // disk under this key. With `near` in it, a cold start asks with null and then
  // with a fresh fix ~11 m off yesterday's — two misses, and airplane mode
  // renders an empty map. The key must be addressable by a device that does not
  // know where it is yet.
  const withPoint = queryKeys.mapPlaces('bbox', 12, {});
  expect(withPoint).toEqual(['places', 'map', 'bbox', 12, {}]);
  expect(JSON.stringify(withPoint)).not.toContain('-34.9');
});

it('does not refetch when the fix drifts within the quantization step', async () => {
  const { result, rerender } = renderHook<ReturnType<typeof useMapPlaces>, { v: typeof VIEWER }>(
    ({ v }) => useMapPlaces(REGION, {}, v),
    { wrapper, initialProps: { v: VIEWER } },
  );
  await waitFor(() => expect(result.current.isSuccess).toBe(true));
  const first = mock.history.get.length;

  // A phone sitting still on a table: the fix wanders a couple of metres.
  rerender({ v: { latitude: VIEWER.latitude + 0.000004, longitude: VIEWER.longitude } });
  await waitFor(() => expect(result.current.isSuccess).toBe(true));
  expect(mock.history.get.length).toBe(first);
});

it('refetches WITH the viewer point when the map is panned (the loop, not the first paint)', async () => {
  // The regression this guards: `near` left out of the query key. The first
  // paint looks perfect — distances render — and then every pan replays a
  // cached, distance-less page for the new cell, or (worse) serves the OLD
  // cell's distances under the new pins. A first-paint assertion cannot see it.
  const { result, rerender } = renderHook<ReturnType<typeof useMapPlaces>, { r: Region }>(
    ({ r }) => useMapPlaces(r, {}, VIEWER),
    { wrapper, initialProps: { r: REGION } },
  );
  await waitFor(() => expect(result.current.isSuccess).toBe(true));
  const first = mock.history.get.length;

  // A real pan — far enough to leave the quantization cell.
  rerender({ r: { ...REGION, latitude: REGION.latitude + 0.2 } });
  await waitFor(() => expect(mock.history.get.length).toBe(first + 1));

  const panned = mock.history.get[first];
  expect(panned.params.near).toBe('-34.9011,-56.1645');
  expect(panned.params.bbox).not.toBe(mock.history.get[0].params.bbox);
});

it('re-asks the same viewport when the fix arrives, instead of serving the distance-less page', async () => {
  // The other half of taking `near` out of the key: a map that opened before the
  // GPS answered has a cached page with no distances in it, and react-query
  // would serve that forever. Freshness moves to an explicit refetch — same
  // outcome, without breaking the persisted cache.
  const { result, rerender } = renderHook<
    ReturnType<typeof useMapPlaces>,
    { v: typeof VIEWER | null }
  >(({ v }) => useMapPlaces(REGION, {}, v), { wrapper, initialProps: { v: null } });
  await waitFor(() => expect(result.current.isSuccess).toBe(true));
  const first = mock.history.get.length;

  rerender({ v: VIEWER });
  await waitFor(() => expect(mock.history.get.length).toBe(first + 1));
  expect(mock.history.get[first].params.near).toBe('-34.9011,-56.1645');
});

it('does not double-fetch on mount just because the point was there from the start', async () => {
  // The refetch effect has to skip its first run: the query is already fetching,
  // and re-asking immediately would double every map open — on the app's most
  // expensive endpoint.
  const { result } = renderHook(() => useMapPlaces(REGION, {}, VIEWER), { wrapper });
  await waitFor(() => expect(result.current.isSuccess).toBe(true));
  await new Promise((r) => setTimeout(r, 50));

  expect(mock.history.get.length).toBe(1);
});

it('reports the age of the rows ON SCREEN, not 0, while a new viewport loads', async () => {
  // With keepPreviousData the previous key's rows are what the user is looking
  // at, but react-query reports `dataUpdatedAt: 0` for a key that has never
  // resolved. Handing 0 to the sheet reads as "the epoch", so the open/closed
  // cue silently disappears for the length of every pan.
  const { result, rerender } = renderHook<ReturnType<typeof useMapPlaces>, { r: Region }>(
    ({ r }) => useMapPlaces(r, {}, null),
    { wrapper, initialProps: { r: REGION } },
  );
  await waitFor(() => expect(result.current.isSuccess).toBe(true));
  const settled = result.current.fetchedAt;
  expect(settled).toBeGreaterThan(0);

  // Never-resolved key: the placeholder rows are on screen, and their age is
  // the one the cue must be judged against.
  mock.onGet('/map/places').reply(() => new Promise(() => {}));
  rerender({ r: { ...REGION, latitude: REGION.latitude + 0.5 } });

  expect(result.current.fetchedAt).toBe(settled);
});

it('lets go of a list that is gone, and keeps one that merely failed to load', async () => {
  const list = { id: '5', name: 'Trip', isGroup: true };
  const alertSpy = jest.spyOn(Alert, 'alert').mockImplementation(() => {});
  useMapStore.getState().setList(list);
  mock.onGet('/map/places').reply(500);
  const failed = renderHook(() => useMapPlaces(REGION, { list }), { wrapper });
  await waitFor(() => expect(failed.result.current.isError).toBe(true));
  expect(useMapStore.getState().filters.list).toEqual(list);
  failed.unmount();

  // Its own screen, underneath the map, and still showing it.
  mock.onGet('/me/lists/5').replyOnce(200, { data: { id: '5', name: 'Trip' } }).onGet('/me/lists/5').reply(404);
  const below = renderHook(() => useList('5'), { wrapper });
  await waitFor(() => expect(below.result.current.isSuccess).toBe(true));

  mock.onGet('/map/places').reply(404);
  renderHook(() => useMapPlaces({ ...REGION, latitude: 10 }, { list }), { wrapper });
  await waitFor(() => expect(useMapStore.getState().filters.list).toBeNull());
  await waitFor(() => expect(below.result.current.isError).toBe(true));
  // Said once: the pins are about to change under the person looking at them.
  expect(alertSpy.mock.calls.map((c) => c[0])).toEqual(['No longer available']);
  alertSpy.mockRestore();
});

import { act, fireEvent, render, screen } from '@testing-library/react-native';

import type { MapData } from '@/api/hooks/useMapPlaces';
import type { MapPin } from '@/api/places';
import { DEFAULT_REGION } from '@/lib/initial-region';
import { useMapStore } from '@/stores/map';
import { useSessionStore } from '@/stores/session';
import { useViewportStore } from '@/stores/viewport';

import MapScreen from '../map';

import { mockRouter } from '../../../jest.setup';

const { __animateToRegion: animateToRegion } = jest.requireMock('react-native-maps') as { __animateToRegion: jest.Mock };

/**
 * An empty map has three causes and looks identical in all three (T-103). The
 * app-wide ConnectionBanner owns "offline"; the map itself has to own "the
 * request failed", because otherwise a 500 is indistinguishable from "you have
 * no saved places" — and one of those is the user's fault to fix.
 */

// The viewer point (T-156) lives in the query cache, and this file renders the
// screen without a QueryClientProvider — the same reason every other hook here
// is mocked. Its own contract (never prompts; null unless already granted) is
// pinned in src/lib/__tests__/use-viewer-position.test.ts.
jest.mock('@/lib/use-viewer-position', () => ({
  useViewerPosition: () => null,
  useRefreshViewerPosition: () => () => {},
}));
const mockQuery: { current: { data: MapData | undefined; isError: boolean; isFetching?: boolean; isPlaceholderData?: boolean; partial?: boolean } } = {
  current: { data: { pins: [], clusters: [], truncated: false, fetchedAt: Date.now() }, isError: false },
};
const mockRefetch = jest.fn();
jest.mock('@/api/hooks/useMapPlaces', () => ({
  useMapPlaces: () => ({
    data: mockQuery.current.data,
    isError: mockQuery.current.isError,
    isFetching: mockQuery.current.isFetching ?? false,
    isPlaceholderData: mockQuery.current.isPlaceholderData ?? false,
    partial: mockQuery.current.partial ?? false,
    refetch: mockRefetch,
  }),
}));
jest.mock('@/api/hooks/useTags', () => ({
  useTagCatalog: () => ({ data: [] }),
  useMyPlacesTags: () => ({ data: [] }),
  useMapTagCatalog: () => [],
}));
jest.mock('@/api/hooks/usePaymentCards', () => ({ usePaymentCards: () => ({ data: [] }) }));
jest.mock('@/api/hooks/useLists', () => ({
  useListMembership: () => ({ remove: { mutate: jest.fn() }, add: { mutate: jest.fn() } }),
}));
jest.mock('@/components/map/quick-share', () => ({
  QuickShareModal: () => {
    const { Text } = jest.requireActual('react-native');
    return <Text>quick-share-open</Text>;
  },
}));
// What "Mis lugares" would list — undefined while it is still loading.
const mockMine: { current: { pages: { data: { id: string }[] }[] } | undefined } = { current: undefined };
jest.mock('@/api/hooks/useMyPlaces', () => ({ useMyPlaces: () => ({ data: mockMine.current }) }));

function pin(id: string): MapPin {
  return {
    type: 'place',
    id,
    name: `Place ${id}`,
    lat: -34.9,
    lng: -56.16,
    category: null,
    city: 'Montevideo',
    price_range: 2,
    status: 'pending',
    tags: [],
    source_count: 1,
    has_active_offer: false,
    thumbnail_url: null,
    top_influencer: null,
  };
}

beforeEach(() => {
  mockRefetch.mockClear();
  mockMine.current = { pages: [{ data: [] }] };
  mockQuery.current = { data: { pins: [], clusters: [], truncated: false, fetchedAt: Date.now() }, isError: false };
  useMapStore.setState({
    selected: null,
    filters: { cuisine: null, price_range: null, tags: [], list: null, filter: null },
  });
  useSessionStore.setState({ user: null, status: 'authed' });
  useViewportStore.setState({ saved: DEFAULT_REGION, hydrated: true });
});

it('does not call an empty map a failure', () => {
  render(<MapScreen />);

  expect(screen.queryByTestId('map-error-chip')).toBeNull();
});

it('says the fetch failed, with a retry, when the map has no pins to show', () => {
  mockQuery.current = { data: { pins: [], clusters: [], truncated: false, fetchedAt: Date.now() }, isError: true };

  render(<MapScreen />);

  expect(screen.getByText('Couldn’t load places')).toBeTruthy();
  fireEvent.press(screen.getByTestId('map-error-chip'));
  expect(mockRefetch).toHaveBeenCalled();
});

it('stays quiet when a failed refetch still has cached pins on screen', () => {
  // The offline/stale case: showing the pins beats shouting about the request.
  mockQuery.current = { data: { pins: [pin('1')], clusters: [], truncated: false, fetchedAt: Date.now() }, isError: true };

  render(<MapScreen />);

  expect(screen.queryByTestId('map-error-chip')).toBeNull();
});

describe('why the personal map has no pins', () => {
  it('invites a first place when the collection is empty, and opens the quick add', () => {
    render(<MapScreen />);

    expect(screen.getByText('Your map is still empty')).toBeTruthy();
    expect(screen.queryByText('quick-share-open')).toBeNull();
    fireEvent.press(screen.getByTestId('map-empty-add'));
    expect(screen.getByText('quick-share-open')).toBeTruthy();
  });

  it('says the places are elsewhere when the collection is not empty', () => {
    mockMine.current = { pages: [{ data: [{ id: '1' }] }] };

    render(<MapScreen />);

    expect(screen.queryByTestId('map-empty')).toBeNull();
    fireEvent.press(screen.getByTestId('map-empty-elsewhere'));
    expect(mockRouter.push).toHaveBeenCalledWith('/(main)/places');
  });

  // Two places too far apart for one request are both on screen, and neither was asked for.
  it.each(['authed', 'guest'] as const)('does not call a map empty that was only asked about in part (%s)', (status) => {
    useSessionStore.setState({ status });
    mockMine.current = { pages: [{ data: [{ id: '1' }] }] };
    mockQuery.current = { ...mockQuery.current, partial: true };

    render(<MapScreen />);

    expect(screen.getByText('Zoom in for more places')).toBeOnTheScreen();
    expect(screen.queryByTestId('map-empty-elsewhere')).toBeNull();
    expect(screen.queryByTestId('map-empty-guest')).toBeNull();
  });

  it('claims nothing until it knows whether the collection is empty', () => {
    mockMine.current = undefined;

    render(<MapScreen />);

    expect(screen.queryByTestId('map-empty')).toBeNull();
    expect(screen.queryByTestId('map-empty-elsewhere')).toBeNull();
  });

  it.each([
    ['a guest, whose map is the public one', () => useSessionStore.setState({ user: null, status: 'guest' })],
    [
      'a filtered map, where the filter is the reason',
      () => useMapStore.setState((s) => ({ filters: { ...s.filters, price_range: 4 } })),
    ],
    [
      'a list scope',
      () => useMapStore.setState((s) => ({ filters: { ...s.filters, list: { id: '1', name: 'Viaje' } } })),
    ],
    [
      'a map with pins',
      () => {
        mockQuery.current = {
          data: { pins: [pin('1')], clusters: [], truncated: false, fetchedAt: Date.now() },
          isError: false,
        };
      },
    ],
  ])('stays out of the way of %s', (_name, arrange) => {
    arrange();

    render(<MapScreen />);

    expect(screen.queryByTestId('map-empty')).toBeNull();
  });
});

describe('why a filtered map has no pins', () => {
  beforeEach(() => {
    mockQuery.current = { data: { pins: [], clusters: [], truncated: false, fetchedAt: Date.now() }, isError: false };
    useSessionStore.setState({ user: null, status: 'guest' });
    useMapStore.setState((s) => ({ filters: { ...s.filters, card: 'Itaú' } }));
  });
  afterEach(() => useMapStore.getState().clearFilters());

  it('says the filters are the reason, to a guest too, and takes them off', () => {
    render(<MapScreen />);

    fireEvent.press(screen.getByTestId('map-empty-filtered'));

    expect(useMapStore.getState().filters.card).toBeNull();
    expect(screen.queryByTestId('map-empty-filtered')).toBeNull();
  });

  it('stays in the list whose filters it takes off', () => {
    useMapStore.setState((s) => ({ filters: { ...s.filters, list: { id: '1', name: 'Viaje' } } }));
    render(<MapScreen />);

    fireEvent.press(screen.getByTestId('map-empty-filtered'));

    expect(useMapStore.getState().filters).toMatchObject({ card: null, list: { id: '1' } });
  });

  it.each([
    ['is still being asked about', { isFetching: true }],
    ['could not be asked about, offline, with the last one on screen', { isPlaceholderData: true }],
  ])('claims nothing about an area that %s', (_name, state) => {
    mockQuery.current = { ...mockQuery.current, ...state };
    render(<MapScreen />);
    expect(screen.queryByTestId('map-empty-filtered')).toBeNull();

    act(() => useMapStore.getState().clearFacets());
    expect(screen.queryByTestId('map-empty-guest')).toBeNull();
  });

  it('tells a guest with no filters that the area is empty', () => {
    act(() => useMapStore.getState().clearFacets());
    render(<MapScreen />);

    expect(screen.queryByTestId('map-empty')).toBeNull();
    fireEvent.press(screen.getByTestId('map-empty-guest'));
    expect(animateToRegion.mock.lastCall[0].latitudeDelta).toBeGreaterThan(DEFAULT_REGION.latitudeDelta);
  });

  it('offers a way out of a list with nothing in this area', () => {
    act(() => useMapStore.getState().clearFacets());
    useSessionStore.setState({ status: 'authed' });
    useMapStore.getState().setList({ id: '1', name: 'Viaje' });
    render(<MapScreen />);

    expect(screen.getByTestId('map-empty-guest')).toBeOnTheScreen();
    expect(screen.queryByTestId('map-empty')).toBeNull();
  });

  it('stays quiet while the filtered map has pins', () => {
    mockQuery.current = { data: { pins: [pin('1')], clusters: [], truncated: false, fetchedAt: Date.now() }, isError: false };
    render(<MapScreen />);

    expect(screen.queryByTestId('map-empty-filtered')).toBeNull();
  });
});

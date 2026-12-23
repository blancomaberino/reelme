/* eslint-disable @typescript-eslint/no-require-imports */
import { act, fireEvent, render, screen } from '@testing-library/react-native';
import { Alert } from 'react-native';

import type { MapData } from '@/api/hooks/useMapPlaces';
import type { MapFilters } from '@/api/keys';
import type { MapPin } from '@/api/places';
import { DEFAULT_REGION } from '@/lib/initial-region';
import { OPEN_STATE_MAX_AGE_MS } from '@/lib/opening-hours';
import { useMapStore } from '@/stores/map';
import { useSessionStore } from '@/stores/session';
import { useSettingsStore } from '@/stores/settings';
import { useViewportStore } from '@/stores/viewport';
import { fakeBackButton } from '@/test/back-button';

import MapScreen from '../map';

import { mockRouter } from '../../../jest.setup';

// The react-native-maps mock (jest.setup) exposes a persistent animateToRegion
// spy so imperative map moves (reset view, fly-to) are assertable.
const { __animateToRegion: animateToRegion } = jest.requireMock('react-native-maps') as {
  __animateToRegion: jest.Mock;
};

// --- Mocks: feed the screen fixture data, and count PlaceMarker renders. ---
const mockMapData: { current: MapData } = { current: { pins: [], clusters: [], truncated: false, fetchedAt: Date.now() } };
// Captures the (derived) filters the screen hands the fetch — for the T-071
// personal-scope derivation tests. `mock`-prefixed so jest allows it in the
// hoisted factory.
const mockFiltersSeen: { current: MapFilters | undefined } = { current: undefined };
// Return fresh array references each render, as react-query does with
// keepPreviousData — so tests exercise the marker-memoization invariant under
// real reference churn (the handlers must stay stable across "refetches").
jest.mock('@/api/hooks/useMapPlaces', () => ({
  useMapPlaces: (_region: unknown, filters: MapFilters, viewer: unknown) => {
    mockFiltersSeen.current = filters;
    mockViewerSeen.current = viewer;
    return {
      data: {
        pins: [...mockMapData.current.pins],
        clusters: [...mockMapData.current.clusters],
        truncated: mockMapData.current.truncated,
      },
      // The age of the rows on screen. Controllable, because "the cue is dropped
      // once the payload is stale" is a SCREEN-level claim: place-sheet.test.tsx
      // passes `fetchedAt` in by hand, so only this seam proves the map actually
      // hands the sheet the payload's own timestamp rather than `Date.now()`.
      fetchedAt: mockFetchedAt.current,
      isFetching: false,
      isSuccess: true,
    };
  },
}));
// The viewer point the screen hands the fetch (T-156) — the seam a screen-level
// test can check and a hook-level one cannot: the hook sends whatever it is
// given, and the bug worth catching is the screen never giving it anything.
const mockViewerSeen: { current: unknown } = { current: undefined };
const mockFetchedAt = { current: 0 };
const mockViewer: { current: { latitude: number; longitude: number } | null } = { current: null };
jest.mock('@/lib/use-viewer-position', () => ({
  useViewerPosition: () => mockViewer.current,
  useRefreshViewerPosition: () => () => {},
}));
jest.mock('@/api/hooks/useTags', () => ({
  useTagCatalog: () => ({ data: [] }),
  useMyPlacesTags: () => ({ data: [] }),
  useMapTagCatalog: () => [],
}));
jest.mock('@/api/hooks/usePaymentCards', () => ({ usePaymentCards: () => ({ data: [] }) }));
// The empty-map hint asks this; its own behaviour is pinned in map-offline.test.
jest.mock('@/api/hooks/useMyPlaces', () => ({ useMyPlaces: () => ({ data: undefined }) }));
// The map screen removes a list-scoped pin via useListMembership().remove; the
// map test has no QueryClientProvider, so stub the hook and capture the mutate.
const mockRemoveMutate = jest.fn();
jest.mock('@/api/hooks/useLists', () => ({
  useListMembership: () => ({ remove: { mutate: mockRemoveMutate }, add: { mutate: jest.fn() } }),
}));
// The quick-share popup drives its own react-query hooks (create + poll) that
// need a QueryClientProvider the map test doesn't set up — it has its own test.
// Here, a light stub that just reflects `visible`, so the "+" button is testable.
jest.mock('@/components/map/quick-share', () => {
  const React = require('react');
  const { Pressable, Text } = require('react-native');
  // Stub reflects `visible` and exposes a button that fires onPublished with a
  // fixture place, so the screen's post-publish wiring (fly + open) is testable.
  return {
    QuickShareModal: ({ visible, onPublished }: { visible: boolean; onPublished: (p: unknown) => void }) =>
      visible
        ? React.createElement(
            Pressable,
            {
              accessibilityLabel: 'stub-publish',
              onPress: () => onPublished({ id: 'p9', name: 'New Place', lat: -34.9, lng: -56.1 }),
            },
            React.createElement(Text, null, 'quick-share-open'),
          )
        : null,
  };
});

const markerRenders: string[] = [];
// Mock PlaceMarker with the SAME memo comparator as the real component, so the
// render counter reflects whether the SCREEN passes stable props (the thing
// under test): unrelated markers must not re-render when one pin is selected.
jest.mock('@/components/map/place-marker', () => {
  const React = require('react');
  const { Pressable, Text } = require('react-native');
  const Base = ({ pin, onPress }: { pin: { id: string; name: string }; onPress: (id: string) => void }) => {
    markerRenders.push(pin.id);
    return React.createElement(
      Pressable,
      { accessibilityLabel: pin.name, onPress: () => onPress(pin.id) },
      React.createElement(Text, null, pin.name),
    );
  };
  return {
    PlaceMarker: React.memo(
      Base,
      (
        prev: { pin: { id: string }; selected: boolean; onPress: unknown },
        next: { pin: { id: string }; selected: boolean; onPress: unknown },
      ) => prev.pin.id === next.pin.id && prev.selected === next.selected && prev.onPress === next.onPress,
    ),
  };
});

function pin(id: string, over: Partial<MapPin> = {}): MapPin {
  return {
    type: 'place',
    id,
    name: `Place ${id}`,
    lat: -34.9 + Number(id) * 0.001,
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
    ...over,
  };
}

beforeEach(() => {
  markerRenders.length = 0;
  mockFiltersSeen.current = undefined;
  mockViewerSeen.current = undefined;
  mockViewer.current = null;
  mockFetchedAt.current = Date.now();
  mockRemoveMutate.mockClear();
  mockMapData.current = { pins: [pin('1'), pin('2'), pin('3')], clusters: [], truncated: false, fetchedAt: Date.now() };
  useMapStore.setState({ selected: null, filters: { cuisine: null, price_range: null, tags: [], list: null, filter: null } });
  useSessionStore.setState({ user: null, status: 'guest' });
  useSettingsStore.setState({ locale: 'en' }); // match jest.setup's default
  // A remembered viewport (T-100) — the returning-user path, which resolves
  // synchronously so these tests need no async gate. The first-launch /
  // permission paths are covered in map-location.test.tsx.
  useViewportStore.setState({ saved: DEFAULT_REGION, hydrated: true });
  mockRouter.push.mockClear();
  mockRouter.params = {};
  animateToRegion.mockClear();
});

// T-071: the home map is the viewer's OWN places — authed → filter=mine, guests
// browse the public map, and an active saved list overrides the personal scope.
it('scopes the map to filter=mine for an authed viewer', () => {
  useSessionStore.setState({ user: null, status: 'authed' });
  render(<MapScreen />);
  expect(mockFiltersSeen.current?.filter).toBe('mine');
});

it('sends no scope for a guest (the public map, no 401)', () => {
  useSessionStore.setState({ user: null, status: 'guest' });
  render(<MapScreen />);
  expect(mockFiltersSeen.current?.filter).toBeNull();
});

it('drops the personal scope while a saved list is the active view', () => {
  useSessionStore.setState({ user: null, status: 'authed' });
  useMapStore.getState().setList({ id: '7', name: 'Trip' });
  render(<MapScreen />);
  expect(mockFiltersSeen.current?.filter).toBeNull();
  expect(mockFiltersSeen.current?.list?.id).toBe('7');
});

it('asks for the cards chosen today, and closes a pin they may have left out', () => {
  useSettingsStore.setState({ myCards: ['Santander'] });
  useMapStore.getState().setWithMyCards(true);
  render(<MapScreen />);
  expect(mockFiltersSeen.current?.cards).toEqual(['Santander']);

  act(() => {
    useMapStore.getState().select(pin('1'));
    useSettingsStore.getState().toggleMyCard('Visa');
  });
  expect(mockFiltersSeen.current?.cards).toEqual(['Santander', 'Visa']);
  expect(useMapStore.getState().selected).toBeNull();

  act(() => {
    useSettingsStore.getState().toggleMyCard('Visa');
    useSettingsStore.getState().toggleMyCard('Santander');
  });
  expect(mockFiltersSeen.current?.cards).toBeUndefined();
  // Off, not waiting for the next card to be chosen.
  expect(useMapStore.getState().withMyCards).toBe(false);
});

it('renders a marker per pin', () => {
  render(<MapScreen />);
  expect(screen.getByLabelText('Place 1')).toBeOnTheScreen();
  expect(screen.getByLabelText('Place 3')).toBeOnTheScreen();
});

it('does not re-render unrelated markers when one pin is selected (memoization)', () => {
  render(<MapScreen />);
  expect(markerRenders.length).toBe(3); // one render per pin

  // Select pin 2 → the screen re-renders, but only pin 2's `selected` flips.
  // With a stable onPress and immutable pin data, memo skips pins 1 and 3 —
  // exactly one additional render (pin 2). If the screen churned props (inline
  // closures / new region state) all three would re-render and this would fail.
  fireEvent.press(screen.getByLabelText('Place 2'));

  expect(useMapStore.getState().selected?.id).toBe('2');
  const rerendered = markerRenders.slice(3);
  expect(rerendered).toEqual(['2']);
});

it('does not re-render markers across a refetch (stable onPress despite new data ref)', () => {
  const view = render(<MapScreen />);
  expect(markerRenders.length).toBe(3);

  // Force a re-render — the mock hands back a NEW pins array (as react-query
  // does each fetch). With handlers held in refs (stable identity) and equal
  // pin ids, the memo must skip every marker: zero additional renders.
  act(() => {
    view.rerender(<MapScreen />);
  });
  expect(markerRenders.length).toBe(3);
});

it('opens the preview sheet with the tapped place and navigates to detail', () => {
  render(<MapScreen />);
  fireEvent.press(screen.getByLabelText('Place 2'));

  // The sheet renders the place name + "View place" CTA.
  expect(screen.getByText('View place')).toBeOnTheScreen();
  fireEvent.press(screen.getByText('View place'));
  expect(mockRouter.push).toHaveBeenCalledWith({ pathname: '/place/[slug]', params: { slug: '2' } });
});

// --- T-156: the viewer point, from the screen to the sheet ---

it('hands the viewer point to the fetch, and nothing when there is none', () => {
  render(<MapScreen />);
  // No permission / no fix: the request goes out WITHOUT a point, and every
  // viewer-relative field is then absent rather than faked.
  expect(mockViewerSeen.current).toBeNull();

  mockViewer.current = { latitude: -34.9011, longitude: -56.1645 };
  render(<MapScreen />);
  expect(mockViewerSeen.current).toEqual({ latitude: -34.9011, longitude: -56.1645 });
});

it('shows distance and the open cue on a tapped pin — reached by pressing the marker', () => {
  // The seam: a pin the API answered with, a press on the marker, and the sheet
  // it opens. Rendering PlaceSheet directly (as its own test file does) proves
  // the component; only this proves the payload reaches it.
  //
  // The mock presses by the SAME label the real marker exposes
  // (`accessibilityLabel={pin.name}`, place-marker.tsx). It used to invent
  // `marker-2`, which made the real component's press surface untested by
  // construction — a mock inventing an identity the real thing lacks is how a
  // screen gets proven reachable through a door that does not exist.
  //
  // Still not an end-to-end proof: `PlaceMarker` is mocked, so react-native-maps
  // and the native annotation are out of the picture. What this covers is the
  // screen→sheet wiring and the payload reaching it.
  mockMapData.current = {
    pins: [pin('2', { distance_m: 450, open_state: { open_now: true, closes_at: '23:30', opens_at: null } })],
    clusters: [],
    truncated: false, fetchedAt: Date.now(),
  };
  render(<MapScreen />);
  fireEvent.press(screen.getByLabelText('Place 2'));

  expect(screen.getByText('450 m')).toBeOnTheScreen();
  expect(screen.getByText('Open · closes 23:30')).toBeOnTheScreen();
});

it('drops BOTH the open cue and the distance when the map data is stale', () => {
  // The seam a component test cannot reach: `place-sheet.test.tsx` is handed
  // `fetchedAt` directly, so it proves the sheet obeys an age it is given. Only
  // here can the SCREEN be caught handing over a fabricated freshness — mutate
  // `fetchedAt={fetchedAt}` to `Date.now()` in map.tsx and last night's
  // "Abierto" comes back on a cold start with every other test still green.
  mockFetchedAt.current = Date.now() - (OPEN_STATE_MAX_AGE_MS + 60_000);
  mockMapData.current = {
    pins: [pin('2', { distance_m: 450, open_state: { open_now: true, closes_at: '23:30', opens_at: null } })],
    clusters: [],
    truncated: false, fetchedAt: Date.now(),
  };
  render(<MapScreen />);
  fireEvent.press(screen.getByLabelText('Place 2'));

  expect(screen.queryByText('Open · closes 23:30')).toBeNull();
  // The distance goes with it. The place has not moved; the VIEWER has, and
  // they are the other end of the measurement — see place-sheet.tsx.
  expect(screen.queryByText('450 m')).toBeNull();
});

it('shows neither on a pin the API answered without a viewer point', () => {
  render(<MapScreen />);
  fireEvent.press(screen.getByLabelText('Place 2'));

  expect(screen.queryByTestId('place-sheet-status')).toBeNull();
  // The sheet is otherwise intact — this is an omission, not a broken card.
  expect(screen.getByText('View place')).toBeOnTheScreen();
});

it('shows the "zoom in for more" chip when the response is truncated', () => {
  mockMapData.current = { pins: [pin('1')], clusters: [], truncated: true, fetchedAt: Date.now() };
  render(<MapScreen />);
  expect(screen.getByText(/Zoom in for more/)).toBeOnTheScreen();
});

it('has one way to search (the tab) and one way back to me, not two of each', () => {
  render(<MapScreen />);
  expect(screen.queryByLabelText('Search')).toBeNull();
  expect(screen.queryByTestId('map-reset')).toBeNull();
  expect(screen.getByTestId('map-locate')).toBeOnTheScreen();
});

it('says "Add" on the add button, and asks a guest to sign in instead of opening a form that would fail', () => {
  render(<MapScreen />); // guest, per beforeEach
  expect(screen.getByText('Add')).toBeOnTheScreen();

  fireEvent.press(screen.getByTestId('map-quick-add'));

  expect(mockRouter.push).toHaveBeenCalledWith('/(auth)/login');
  expect(screen.queryByText('quick-share-open')).toBeNull();
});

it('opens the quick-add popup from the header "+" button', () => {
  useSessionStore.setState({ user: null, status: 'authed' });
  render(<MapScreen />);
  expect(screen.queryByText('quick-share-open')).toBeNull();
  fireEvent.press(screen.getByLabelText('Add from a link'));
  expect(screen.getByText('quick-share-open')).toBeOnTheScreen();
});

// T-076: publishing from the map quick-add opens the new place's detail.
it('opens the new place detail after a quick-add publish', () => {
  useSessionStore.setState({ user: null, status: 'authed' });
  render(<MapScreen />);
  fireEvent.press(screen.getByLabelText('Add from a link'));
  fireEvent.press(screen.getByLabelText('stub-publish'));
  expect(mockRouter.push).toHaveBeenCalledWith({ pathname: '/place/[slug]', params: { slug: 'p9' } });
});

it('leaves a group’s map after publishing, where the new place would not be', () => {
  useSessionStore.setState({ user: null, status: 'authed' });
  useMapStore.getState().setList({ id: '7', name: 'Trip', isGroup: true });
  render(<MapScreen />);
  fireEvent.press(screen.getByLabelText('Add from a link'));
  fireEvent.press(screen.getByLabelText('stub-publish'));
  expect(useMapStore.getState().filters.list).toBeNull();
});

it('frames a list’s places each time it is opened from the list, without saving that viewport', () => {
  useSessionStore.setState({ user: null, status: 'authed' });
  const lisbon = { list: '7', listName: 'Lisboa', listKind: 'group', lat: '38.7', lng: '-9.1', latDelta: '1', lngDelta: '2' };
  mockRouter.params = { ...lisbon, openedAt: '1' };
  const view = render(<MapScreen />);
  const framed = { latitude: 38.7, longitude: -9.1, latitudeDelta: 1, longitudeDelta: 2 };
  expect(animateToRegion).toHaveBeenLastCalledWith(framed, expect.any(Number));
  expect(useMapStore.getState().filters.list).toEqual({ id: '7', name: 'Lisboa', isGroup: true });

  // The tab stays mounted: the chip was cleared, and the same list opened again.
  act(() => useMapStore.getState().setList(null));
  animateToRegion.mockClear();
  mockRouter.params = { ...lisbon, openedAt: '2' };
  view.rerender(<MapScreen />);
  expect(animateToRegion).toHaveBeenCalledTimes(1);
  expect(useMapStore.getState().filters.list?.id).toBe('7');
});

// T-073 follow-up: with a saved list as the active scope, a tapped pin is
// already in that list, so the sheet's action removes it from THAT list.
it('removes a list-scoped pin from that list via the membership mutation', () => {
  useSessionStore.setState({ user: null, status: 'authed' });
  useMapStore.getState().setList({ id: '7', name: 'Trip' });
  const alertSpy = jest.spyOn(Alert, 'alert').mockImplementation(() => {});

  render(<MapScreen />);
  fireEvent.press(screen.getByLabelText('Place 1'));

  // The sheet offers remove-from-list (not save) while a list is active.
  expect(screen.queryByLabelText('Save to a list')).toBeNull();
  fireEvent.press(screen.getByLabelText('Remove from list'));

  // The confirm dialog names the list (interpolated title) and guards removal.
  expect(alertSpy.mock.calls[0]?.[0]).toContain('Trip');
  const buttons = alertSpy.mock.calls[0]?.[2] as { style?: string; onPress?: () => void }[];

  // Cancelling does NOT mutate…
  act(() => buttons.find((b) => b.style === 'cancel')?.onPress?.());
  expect(mockRemoveMutate).not.toHaveBeenCalled();

  // …only the destructive action removes from the list.
  act(() => buttons.find((b) => b.style === 'destructive')?.onPress?.());
  expect(mockRemoveMutate).toHaveBeenCalledTimes(1);
  expect(mockRemoveMutate).toHaveBeenCalledWith({ listId: '7', placeId: '1' });
  alertSpy.mockRestore();
});

it('warns that a place taken off a group goes for everybody', () => {
  useSessionStore.setState({ user: null, status: 'authed' });
  useMapStore.getState().setList({ id: '7', name: 'Trip', isGroup: true });
  const alertSpy = jest.spyOn(Alert, 'alert').mockImplementation(() => {});

  render(<MapScreen />);
  fireEvent.press(screen.getByLabelText('Place 1'));
  fireEvent.press(screen.getByLabelText('Remove from list'));

  expect(alertSpy.mock.calls[0]?.[1]).toBe('It leaves the group’s map for everyone.');
  alertSpy.mockRestore();
});

it('offers save (not remove-from-list) on the personal map with no active list', () => {
  useSessionStore.setState({ user: null, status: 'authed' });
  render(<MapScreen />);
  fireEvent.press(screen.getByLabelText('Place 1'));

  expect(screen.getByLabelText('Save to a list')).toBeOnTheScreen();
  expect(screen.queryByLabelText('Remove from list')).toBeNull();
});

// Android's back button. The sheet is not a Modal, so nothing closes it for us.
it('closes the pin preview on back before it leaves the map', () => {
  const back = fakeBackButton();
  render(<MapScreen />);
  expect(back.press()).toBe(false); // nothing open: the OS keeps the press

  fireEvent.press(screen.getByLabelText('Place 1'));
  expect(back.press()).toBe(true);
  expect(useMapStore.getState().selected).toBeNull();
  expect(back.press()).toBe(false);
});

it('asks a guest to sign in to save a pin', () => {
  useSessionStore.setState({ user: null, status: 'guest' });
  render(<MapScreen />);
  fireEvent.press(screen.getByLabelText('Place 1'));
  mockRouter.push.mockClear();

  fireEvent.press(screen.getByLabelText('Save to a list'));

  expect(mockRouter.push).toHaveBeenCalledWith('/(auth)/login');
});

/*
 * The offers browse ships as a screen but is only worth anything if a diner can
 * reach it. It was deep-link-only when T-047 first went up — the screen worked
 * and nothing in the app pointed at it.
 */
describe('the offers entry point', () => {
  it('opens the nearby-offers browse from the map header', () => {
    render(<MapScreen />);

    fireEvent.press(screen.getByTestId('map-offers'));

    expect(mockRouter.push).toHaveBeenCalledWith('/offers');
  });
});

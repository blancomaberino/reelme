import { create } from 'zustand';

import type { MapFilters } from '@/api/keys';
import type { MapPin } from '@/api/places';
import { useSettingsStore } from '@/stores/settings';

// Map-screen transient state (T-032). Kept out of React state so the MapView
// subtree never re-renders on selection/sheet changes; components subscribe
// with scoped selectors (e.g. `useMapStore((s) => s.filters)`).
type MapState = {
  filters: MapFilters;
  /** Only places with a discount for the cards in "Mis tarjetas"; read through `useMapFilters`. */
  withMyCards: boolean;
  /** The pin backing the open bottom sheet, or null when dismissed. */
  selected: MapPin | null;
  toggleCuisine: (cuisine: string) => void;
  togglePrice: (price: number) => void;
  toggleCard: (card: string) => void;
  setWithMyCards: (on: boolean) => void;
  toggleTag: (tag: string) => void;
  /** Restrict the map to a list (or null to clear); keeps other filters. */
  setList: (list: NonNullable<MapFilters['list']> | null) => void;
  clearFilters: () => void;
  /** Take off what narrows the map, and stay in the list it is showing. */
  clearFacets: () => void;
  select: (pin: MapPin | null) => void;
};

const EMPTY: MapFilters = { cuisine: null, price_range: null, card: null, tags: [], list: null, filter: null };

export const useMapStore = create<MapState>((set) => ({
  filters: EMPTY,
  withMyCards: false,
  selected: null,
  // Changing a filter refetches; clear the selection so the open sheet can't
  // show a place that's been filtered out of the new results.
  toggleCuisine: (cuisine) =>
    set((s) => ({
      filters: { ...s.filters, cuisine: s.filters.cuisine === cuisine ? null : cuisine },
      selected: null,
    })),
  togglePrice: (price) =>
    set((s) => ({
      filters: { ...s.filters, price_range: s.filters.price_range === price ? null : price },
      selected: null,
    })),
  toggleCard: (card) =>
    set((s) => ({
      filters: { ...s.filters, card: s.filters.card === card ? null : card },
      withMyCards: false,
      selected: null,
    })),
  // One card or all of mine, never both: together they would ask for a place with each.
  setWithMyCards: (withMyCards) =>
    set((s) => ({ withMyCards, filters: { ...s.filters, card: null }, selected: null })),
  toggleTag: (tag) =>
    set((s) => {
      const tags = s.filters.tags ?? [];
      return {
        filters: { ...s.filters, tags: tags.includes(tag) ? tags.filter((t) => t !== tag) : [...tags, tag] },
        selected: null,
      };
    }),
  // A list scope overrides the personal scope while it's active: a group's places
  // need not be on my own map, so ANDing the two would hide them. Clearing the
  // list restores the personal default (map.tsx).
  setList: (list) => set((s) => ({ filters: { ...s.filters, list, filter: list ? null : s.filters.filter }, selected: null })),
  clearFilters: () => set({ filters: EMPTY, withMyCards: false, selected: null }),
  clearFacets: () =>
    set((s) => ({ filters: { ...EMPTY, list: s.filters.list, filter: s.filters.filter }, withMyCards: false, selected: null })),
  select: (selected) => set({ selected }),
}));

// Changing the cards changes this filter too: the open pin may no longer match, and
// taking the last one off turns it off rather than leaving it to come back.
useSettingsStore.subscribe(({ myCards }, previous) => {
  if (myCards !== previous.myCards && useMapStore.getState().withMyCards) {
    useMapStore.setState({ withMyCards: myCards.length > 0, selected: null });
  }
});

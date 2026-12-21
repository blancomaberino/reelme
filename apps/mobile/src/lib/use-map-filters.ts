import { useMemo } from 'react';

import type { MapFilters } from '@/api/keys';
import { useMapStore } from '@/stores/map';
import { useSettingsStore } from '@/stores/settings';

/**
 * The map's filters with "with my cards" turned into the cards chosen today, so
 * changing them in "Mis tarjetas" changes the map, and having none turns it off.
 */
export function useMapFilters(): MapFilters {
  const filters = useMapStore((s) => s.filters);
  const withMyCards = useMapStore((s) => s.withMyCards);
  const myCards = useSettingsStore((s) => s.myCards);

  return useMemo(
    () => (withMyCards && myCards.length > 0 ? { ...filters, cards: myCards } : filters),
    [filters, withMyCards, myCards],
  );
}

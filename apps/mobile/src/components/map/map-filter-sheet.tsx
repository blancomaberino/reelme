import { useMemo } from 'react';

import { usePaymentCards } from '@/api/hooks/usePaymentCards';
import { useMapTagCatalog } from '@/api/hooks/useTags';
import type { MapFilters } from '@/api/keys';
import { FilterGroup, FilterSheet } from '@/components/filters/filter-sheet';
import { MyCardsPill } from '@/components/filters/my-cards-pill';
import { OptionPill } from '@/components/filters/option-pill';
import { TagAutocomplete } from '@/components/filters/tag-autocomplete';
import { useT } from '@/i18n';
import { splitByMyCards } from '@/lib/my-cards';
import { useFormat } from '@/lib/use-format';
import { useMapFilters } from '@/lib/use-map-filters';
import { useMapStore } from '@/stores/map';
import { useSettingsStore } from '@/stores/settings';

/** Active map filters that surface as chips/badge (price + card + tags). */
export function mapFilterCount(f: MapFilters): number {
  return (f.price_range ? 1 : 0) + (f.card ? 1 : 0) + (f.cards?.length ? 1 : 0) + (f.tags?.length ?? 0);
}

/**
 * The map's filter sheet (T-032 §7): price tiers, payment cards with a discount
 * (T-079), and top tags. Toggling writes straight to the map store, so the map
 * refetches live behind the sheet. "Clear" resets only these facets — an active
 * saved-list scope (shown as the map banner) is preserved.
 */
export function MapFilterSheet({ visible, onClose }: { visible: boolean; onClose: () => void }) {
  const fmt = useFormat();
  const t = useT();
  const filters = useMapFilters();
  const togglePrice = useMapStore((s) => s.togglePrice);
  const toggleCard = useMapStore((s) => s.toggleCard);
  const setWithMyCards = useMapStore((s) => s.setWithMyCards);
  const toggleTag = useMapStore((s) => s.toggleTag);
  const clearFacets = useMapStore((s) => s.clearFacets);
  const { data: cards } = usePaymentCards();
  const myCards = useSettingsStore((s) => s.myCards);
  const orderedCards = useMemo(() => {
    const { mine, others } = splitByMyCards(cards ?? [], myCards);
    return [...mine, ...others];
  }, [cards, myCards]);
  const tagCatalog = useMapTagCatalog();

  const activeTags = useMemo(() => filters.tags ?? [], [filters.tags]);

  return (
    <FilterSheet visible={visible} onClose={onClose} activeCount={mapFilterCount(filters)} onClear={clearFacets}>
      <FilterGroup label={t('filters.price')}>
        {[1, 2, 3, 4].map((tier) => (
          <OptionPill
            key={`price-${tier}`}
            label={fmt.price(tier)}
            selected={filters.price_range === tier}
            onPress={() => togglePrice(tier)}
          />
        ))}
      </FilterGroup>

      {orderedCards.length > 0 || myCards.length > 0 ? (
        <FilterGroup label={t('filters.cards')}>
          <MyCardsPill selected={!!filters.cards} onChange={setWithMyCards} onLeave={onClose} />
          {orderedCards.map((card) => (
            <OptionPill
              key={`card-${card.card}`}
              label={`💳 ${card.card}`}
              selected={filters.card === card.card}
              onPress={() => toggleCard(card.card)}
            />
          ))}
        </FilterGroup>
      ) : null}

      <TagAutocomplete catalog={tagCatalog} selected={activeTags} onToggle={toggleTag} />
    </FilterSheet>
  );
}

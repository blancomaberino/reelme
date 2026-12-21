import { memo } from 'react';

import type { PlaceSummary } from '@/api/places';
import { MyPlaceCard } from '@/components/place/my-place-card';
import { usePlaceStatus } from '@/lib/use-place-status';

type Props = {
  place: PlaceSummary;
  onPress: (slug: string) => void;
  /** When the row was fetched — see {@link usePlaceStatus}. */
  fetchedAt: number;
};

/**
 * A place card that also answers "can I go there, now". A wrapper rather than a
 * flag on the card, so the lists that do not ask the question do not each run a
 * clock to age an answer they never show.
 */
export const NearbyPlaceCard = memo(function NearbyPlaceCard({ place, onPress, fetchedAt }: Props) {
  const status = usePlaceStatus(place, fetchedAt);
  return <MyPlaceCard place={place} onPress={onPress} status={status} />;
});

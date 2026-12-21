import type { OpenState } from '@/api/places';
import { useT } from '@/i18n';
import { OPEN_STATE_MAX_AGE_MS, openStateLabel } from '@/lib/opening-hours';
import { useAgeOf } from '@/lib/use-age-of';
import { useFormat } from '@/lib/use-format';

export type PlaceStatus = {
  /** "Abierto · cierra 23:00", or null when nobody knows. */
  openText: string | null;
  open: boolean;
  /** "450 m", or '' when unmeasured or stale. */
  distance: string;
  /** Both halves as one spoken phrase; '' when there is nothing to say. */
  spoken: string;
};

/**
 * "Can I go there, now": how far, and whether it is open. One hook for the map
 * sheet and the Tonight cards, because the hard part is not the text but when to
 * withhold it.
 *
 * Both are rendered only when the SERVER sent them, and each independently.
 * `distance_m` is absent unless the request carried the viewer's position, and
 * `open_state` is additionally null whenever the answer is not knowable — no
 * structured periods, or no timezone for the venue. A null must render as NO
 * CUE. Never "Cerrado": telling someone a place is shut when nobody knows
 * sends them away from a restaurant that is open and wanted them, and that is
 * exactly the wrong answer T-128 deleted and T-155 refused to reinstate.
 *
 * The age is the payload's, not the app's: past five minutes BOTH halves drop
 * themselves, because the map query is persisted for a day and a cold start
 * would otherwise repaint last night's answers.
 *
 * The distance ages out for the same reason the cue does. "A place does not
 * move" is true and beside the point: a distance has TWO endpoints, and the
 * viewer is the one that moves. Pins fetched in Montevideo last night, opened
 * this morning in Buenos Aires with no signal, would say "450 m" for a
 * restaurant 200 km away — with no refetch coming to correct it, since `near` is
 * deliberately not in the map's cache key. `VIEWER_FIX_MAX_AGE_MS` refuses a
 * two-minute-old fix for exactly this reason; a rehydrated one must not walk in
 * through the back door.
 */
export function usePlaceStatus(
  place: { open_state?: OpenState | null; distance_m?: number | null },
  /** When these rows were fetched. Zero means unknown, which shows nothing. */
  fetchedAt: number,
): PlaceStatus {
  const t = useT();
  const fmt = useFormat();
  const age = useAgeOf(fetchedAt);
  const openState = openStateLabel(place.open_state, age);
  const openText = openState ? t(openState.key, openState.vars) : null;
  const distance = age > OPEN_STATE_MAX_AGE_MS ? '' : fmt.distance(place.distance_m);

  return {
    openText,
    open: openState?.open ?? false,
    distance,
    // VoiceOver reads `·` aloud as "middle dot", so the spoken form uses a comma.
    spoken: [openText?.replace(' · ', ', '), distance].filter(Boolean).join(', '),
  };
}

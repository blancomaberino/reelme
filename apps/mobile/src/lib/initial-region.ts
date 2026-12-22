// Where the map opens (T-100). One ordered fallback chain, in one place, so the
// "which viewport wins?" question has a single answer that tests can pin.
import { distanceM, type Region } from './geo';
import {
  getLocationPermission,
  getUserRegion,
  lastKnownRegion,
  type RefusalReason,
  requestLocationPermission,
  VIEWER_FIX_BOUNDS,
  VIEWER_FIX_MAX_AGE_MS,
} from './location';

/**
 * Last resort only. Montevideo is where the seed/demo data lives, so it is the
 * least-bad frame for a user we know nothing about — but reaching this means
 * every better option failed, NOT that it is the app's home city.
 */
export const DEFAULT_REGION: Region = {
  latitude: -34.9,
  longitude: -56.16,
  latitudeDelta: 0.15,
  longitudeDelta: 0.15,
};

/** Which rung of the chain produced the region — drives what the UI does next. */
export type RegionSource = 'param' | 'saved' | 'user' | 'default';

export type InitialRegion = {
  region: Region;
  source: RegionSource;
  /**
   * True when we asked the OS for permission during this resolve (first launch
   * only) and it came back denied-and-unaskable — the screen surfaces the
   * one-time "enable it in Settings" hint off this.
   */
  permissionBlocked: boolean;
};

/**
 * A deep-linked `?lat=&lng=` pair as a region, or null when absent/unusable.
 *
 * Both params must be present AND finite: `Number('')` is 0, which would
 * otherwise centre a lat-only push on longitude 0 (the Gulf of Guinea).
 */
export function regionFromParams(
  lat: string | undefined,
  lng: string | undefined,
  latDelta?: string,
  lngDelta?: string,
): Region | null {
  if ((lat ?? '') === '' || (lng ?? '') === '') return null;
  const latitude = Number(lat);
  const longitude = Number(lng);
  if (!Number.isFinite(latitude) || !Number.isFinite(longitude)) return null;
  if (latitude < -90 || latitude > 90 || longitude < -180 || longitude > 180) return null;
  return { latitude, longitude, latitudeDelta: delta(latDelta, 180), longitudeDelta: delta(lngDelta, 360) };
}

/** A span from a param; the close-up of one place when absent or unusable. */
function delta(value: string | undefined, max: number): number {
  const n = Number(value ?? '');
  return Number.isFinite(n) && n > 0 && n <= max ? n : 0.02;
}

/** The other way round, for a screen that opens the map on a region. */
export function regionToParams(region: Region) {
  return {
    lat: String(region.latitude),
    lng: String(region.longitude),
    latDelta: String(region.latitudeDelta),
    lngDelta: String(region.longitudeDelta),
  };
}

/**
 * The rungs that need no I/O, or null when none applies. Kept separate from
 * {@link resolveInitialRegion} so the map screen can take them on its FIRST
 * render — a returning user's map paints immediately, with no loading state.
 */
export function syncInitialRegion(input: {
  lat?: string;
  lng?: string;
  latDelta?: string;
  lngDelta?: string;
  saved: Region | null;
  hydrated: boolean;
}): InitialRegion | null {
  const fromParams = regionFromParams(input.lat, input.lng, input.latDelta, input.lngDelta);
  if (fromParams) return { region: fromParams, source: 'param', permissionBlocked: false };

  // Only trust `saved` once hydration has actually run — before that, null means
  // "haven't looked yet", not "nothing saved".
  if (input.hydrated && input.saved) {
    return { region: input.saved, source: 'saved', permissionBlocked: false };
  }

  return null;
}

/**
 * Resolve the map's opening viewport, in priority order:
 *
 *  1. **`?lat=&lng=` params** — an explicit "show me *this*" push (place detail
 *     → map, a notification deep link). Always wins; never blocks on I/O.
 *  2. **The last viewport the user settled on** — returning users expect the
 *     map where they left it, and we must not yank them to their GPS position
 *     just because they moved since. Read from the hydrated viewport store.
 *  3. **The device's location** — first launch only. This is the natural moment
 *     to ask: the user just opened a map. Permission is requested when still
 *     `undetermined`; an already-denied permission is never re-prompted here.
 *  4. **{@link DEFAULT_REGION}** — denied, no fix, or the fix timed out.
 *
 * Never throws and never hangs: `getUserRegion` self-limits, and every failure
 * degrades to the next rung.
 */
export async function resolveInitialRegion(input: {
  lat?: string;
  lng?: string;
  saved: Region | null;
}): Promise<InitialRegion> {
  const sync = syncInitialRegion({ ...input, hydrated: true });
  if (sync) return sync;

  // First launch. Ask only if the OS has not already been answered — a user who
  // said no once must not be re-prompted every cold start.
  const current = await getLocationPermission();
  const outcome = current.state === 'undetermined' ? await requestLocationPermission() : current;

  if (outcome.state === 'granted') {
    const user = await getUserRegion();
    if (user) return { region: user, source: 'user', permissionBlocked: false };
  }

  return {
    region: DEFAULT_REGION,
    source: 'default',
    permissionBlocked: outcome.state === 'denied' && !outcome.canAskAgain,
  };
}

/**
 * The user's position for an explicit "locate me" tap — here the prompt IS the
 * point, so an `undetermined` permission is always requested. Returns the
 * region, or the reason we can't provide one so the caller can explain itself.
 *
 * BOUNDED, unlike {@link resolveInitialRegion} above, and the split is the whole
 * reason both exist. `getUserRegion` says it in its own docblock: "callers that
 * measure distances must pass it". `resolveInitialRegion` only has to frame a
 * viewport, where a cached fix from another city an hour ago is free and
 * harmless. Every caller of THIS function measures: the map's locate-me button
 * yanks the camera to the answer, and the offers browse and Tonight render it
 * as "a menos de 2 km" and sort by it. An unbounded cached fix there is the
 * fabricated precision T-156 removed from the pin sheet, re-entering through
 * the one position path that had no bound on it.
 *
 * `askToTurnOn` is for the callers behind a button: with the device's location
 * off, "try again" cannot work until somebody offers to switch it on.
 */
export async function locateUser(options?: { askToTurnOn?: boolean }): Promise<
  { ok: true; region: Region } | { ok: false; reason: RefusalReason }
> {
  const current = await getLocationPermission();
  const outcome = current.state === 'granted' ? current : await requestLocationPermission();

  if (outcome.state !== 'granted') {
    // "blocked" = the OS will not prompt again, so the only fix is Settings.
    return { ok: false, reason: outcome.canAskAgain ? 'denied' : 'blocked' };
  }

  const region = await getUserRegion(undefined, VIEWER_FIX_BOUNDS, options?.askToTurnOn);
  if (region) return { ok: true, region };

  // Nothing usable. Now separate "no fix at all" from "a fix we refused",
  // because the screens give opposite advice and only one of them can work: a
  // timeout is a retry, and iOS with Precise Location off is a Settings trip
  // that a retry can never substitute for. Without this branch those users got
  // a "try again" button that was guaranteed to fail, forever, at 5 s a tap.
  //
  // Which BOUND failed, not "is there a fix at all". `VIEWER_FIX_BOUNDS` carries
  // two, and the first version of this probe was unbounded — so it could not
  // tell a coarse fix from a stale one and called both `imprecise`. Review found
  // the case: a good fix from ten minutes ago, refused on AGE, with the fresh
  // read timing out indoors. The unbounded probe handed back that same precise
  // reading and the screen told a user whose Precise Location is already on to
  // go and turn it on, hiding the retry that would have worked.
  //
  // Keeping `maxAge` and dropping only `requiredAccuracy` asks the exact
  // question: is there a CURRENT fix that we refused for its precision? Yes is
  // `imprecise` — Settings, because no retry can improve it. No means there is
  // no usable current fix at all, which is `unavailable` and a retry that can
  // genuinely succeed once the user steps outside.
  //
  // Its result CLASSIFIES and is never returned: a fix refused as too coarse
  // must not reach a caller that is about to render metres from it.
  const currentFix = await lastKnownRegion({ maxAge: VIEWER_FIX_MAX_AGE_MS });

  return { ok: false, reason: currentFix ? 'imprecise' : 'unavailable' };
}

/**
 * How far from their own places a viewer may be and still have the map open on
 * THEM rather than on where they left it (T-156).
 *
 * 30 km is "the same city, or the next town over" — someone who moved across
 * Montevideo since last night wants the map on where they are standing, because
 * the whole point of distance and open-now is deciding where to walk. Someone
 * who is in Buenos Aires does not: their pins are all 200 km away, so centring
 * on them shows an empty map, and the viewport they left is the more useful
 * answer.
 */
export const CENTER_ON_VIEWER_RADIUS_M = 30_000;

/**
 * Whether the map should re-frame onto the viewer's own position after opening.
 *
 * This runs AFTER the first paint, on purpose. The opening viewport must be
 * known synchronously ({@link syncInitialRegion}) or a returning user stares at
 * a spinner while the GPS thinks; a fix that lands a moment later can still
 * improve the frame, and by construction the move is small — it only happens
 * when the viewer is already inside {@link CENTER_ON_VIEWER_RADIUS_M} of the
 * frame they left.
 *
 * `anchor` is the LAST SETTLED VIEWPORT, used as the stand-in for "where the
 * viewer's own pins are". It is a proxy and worth naming as one: the pins
 * themselves are not known until the first query answers, and re-framing after
 * that would move the map out from under a user who had already started reading
 * it. The proxy is a good one because the home map is scoped to the viewer's own
 * places (`filter=mine`), so the frame they left IS the frame their pins are in.
 *
 * False in every case where the app already has a better answer than the fix:
 *
 *  - **no fix** — nothing to centre on;
 *  - **`param`** — an explicit "show me *this*" push, which always wins;
 *  - **`user`** — the resolve chain already centred on them;
 *  - **`default`** — no saved frame and no fix, so there is no anchor to be
 *    near; the fallback city is not evidence of anything.
 */
export function shouldCenterOnViewer(input: {
  viewer: { latitude: number; longitude: number } | null;
  anchor: Region | null;
  source: RegionSource;
}): boolean {
  if (!input.viewer || input.source !== 'saved' || !input.anchor) return false;

  return distanceM(input.viewer, input.anchor) <= CENTER_ON_VIEWER_RADIUS_M;
}

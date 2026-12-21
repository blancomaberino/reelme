// Device-location access for the map (T-100). Everything the app knows about
// expo-location lives here so the screens deal in plain `Region`s and a tiny
// three-state permission enum — and so the whole surface is mockable in one
// place. No react-native-maps import (same rule as `geo.ts`).
import { Linking } from 'react-native';

import type { Region } from './geo';

type LocationModule = typeof import('expo-location');

let cachedModule: LocationModule | null | undefined;

/**
 * `expo-location` resolves its native module AT IMPORT TIME, so a top-level
 * `import` throws outright — killing the whole screen — whenever the binary
 * lacks it: a dev client built before the dependency was added, Expo Go, or web.
 * Requiring it lazily turns that into a null we can fall back from, which is the
 * degradation every function below already documents. Resolved once and cached
 * (including the failure, as `null`) so a miss costs one try/catch, not one per
 * call.
 */
function locationModule(): LocationModule | null {
  if (cachedModule !== undefined) return cachedModule;
  try {
    // eslint-disable-next-line @typescript-eslint/no-require-imports
    cachedModule = require('expo-location') as LocationModule;
  } catch {
    cachedModule = null;
  }
  return cachedModule;
}

/** Test seam: drop the memoized module so a suite can re-exercise the miss. */
export function __resetLocationModule(): void {
  cachedModule = undefined;
}

/**
 * How tight a viewport we open at when centring on the user. ~2km across —
 * close enough to read street context, wide enough that a handful of nearby
 * pins are already in frame.
 */
export const USER_REGION_DELTA = 0.02;

/**
 * A GPS fix can take a long time (cold start, indoors, tunnel). We are only
 * ever using it to *frame the map*, so cap the wait and fall back rather than
 * leave the user staring at a spinner. Callers that already have something to
 * show should pass a shorter budget.
 */
const FIX_TIMEOUT_MS = 5_000;

/**
 * How old and how coarse a fix may be. Optional on both ends: omitting a bound
 * means "any", which is what the viewport path wants.
 */
export type FixBounds = { maxAge?: number; requiredAccuracy?: number };

export type PermissionState = 'granted' | 'denied' | 'undetermined';

/**
 * Whether the OS will still show a prompt. `denied` + `canAskAgain: false` is
 * the "you must go to Settings" state — the only case where deep-linking to the
 * OS settings page is the honest next step.
 */
export type PermissionOutcome = { state: PermissionState; canAskAgain: boolean };

/**
 * No native module → denied AND permanently unaskable, so callers take their
 * fallback path silently instead of offering a prompt that can never appear.
 */
const UNAVAILABLE: PermissionOutcome = { state: 'denied', canAskAgain: false };

/**
 * Compared as strings rather than against `Location.PermissionStatus`: the enum
 * lives in the module we may not have, and these are its literal values.
 */
function toOutcome(response: { status: string; canAskAgain: boolean }): PermissionOutcome {
  const state: PermissionState =
    response.status === 'granted'
      ? 'granted'
      : response.status === 'denied'
        ? 'denied'
        : 'undetermined';
  return { state, canAskAgain: response.canAskAgain };
}

/** Current permission WITHOUT prompting — safe to call on mount. */
export async function getLocationPermission(): Promise<PermissionOutcome> {
  const m = locationModule();
  if (!m) return UNAVAILABLE;
  try {
    return toOutcome(await m.getForegroundPermissionsAsync());
  } catch {
    return UNAVAILABLE;
  }
}

/** Prompt for when-in-use permission. A no-op re-prompt if already decided. */
export async function requestLocationPermission(): Promise<PermissionOutcome> {
  const m = locationModule();
  if (!m) return UNAVAILABLE;
  try {
    return toOutcome(await m.requestForegroundPermissionsAsync());
  } catch {
    return UNAVAILABLE;
  }
}

/**
 * The user's position as a map region, or null if unavailable. Tries the OS's
 * cached last-known fix first (returns instantly, usually good enough to frame
 * a city-level viewport) before paying for a fresh one, and gives up after
 * `timeoutMs` so a hanging GPS never blocks the map.
 *
 * Assumes permission is already granted — callers own the prompt.
 *
 * `askToTurnOn` lets Android offer to switch the device's location on. Pass it
 * only for a press that asks for a position, never for a read on mount.
 */
export async function getUserRegion(
  timeoutMs: number = FIX_TIMEOUT_MS,
  bounds?: FixBounds,
  askToTurnOn = false,
): Promise<Region | null> {
  const m = locationModule();
  if (!m) return null;

  // `bounds` constrains the CACHED fix, and callers that measure distances must
  // pass it. Unbounded, `getLastKnownPositionAsync` will happily hand back a
  // reading from another city hours ago — free when the answer only has to frame
  // a viewport (what this function was written for), and wrong once the answer
  // is rendered as "713 m" (T-156). Default stays unbounded so the viewport path
  // keeps its instant, good-enough answer.
  //
  // Only a USABLE cached region short-circuits. A bogus one (`toRegion` → null)
  // and a throwing bridge both fall through to the fresh fix rather than
  // becoming "no location" — which is why `lastKnownRegion` returns null for
  // both, and why this is an `if` rather than a `return`.
  const cached = await lastKnownRegion(bounds);
  if (cached) return cached;

  try {
    // `requiredAccuracy` has to be applied HERE too, not only to the cached
    // read. Expo enforces it on `getLastKnownPositionAsync` and nowhere else, so
    // on iOS with Precise Location off — the exact case the constant exists for
    // — the coarse cached fix was refused, a fresh, equally coarse one was
    // fetched at radio cost, and the sheet rendered "713 m" off a ±2 km reading
    // anyway. The guard cost battery and prevented nothing.
    return await firstFixWithin(m, timeoutMs, bounds?.requiredAccuracy, askToTurnOn);
  } catch {
    return null;
  }
}

/**
 * The device's LAST KNOWN position, or null — never a fresh acquisition.
 *
 * Split out so a caller can ask "is there a position at all?" without paying for
 * a GPS watch. `getUserRegion` falls through to a fresh fix when the cached read
 * is unusable, which is right for someone who wants a position and wrong for
 * someone who only wants to know why the bounded read failed: asking it twice
 * turned one 5 s budget into two, and the map's "couldn't get your location"
 * alert arrived ten seconds after the tap.
 *
 * Bounds are honoured, so passing none means "anything the OS still remembers".
 */
export async function lastKnownRegion(bounds?: FixBounds): Promise<Region | null> {
  const m = locationModule();
  if (!m) return null;

  try {
    const last = await m.getLastKnownPositionAsync(bounds);
    return last ? toRegion(last.coords) : null;
  } catch {
    return null;
  }
}

/** A backstop for a "turn on location" dialog that is never answered. */
const DIALOG_TIMEOUT_MS = 60_000;

/**
 * The first usable fix within `timeoutMs`, or null.
 *
 * Watches rather than calling `getCurrentPositionAsync` because a watch is the
 * only CANCELLABLE one-shot in this API. `getCurrentPositionAsync` accepts no
 * signal, so racing it against a timer abandons the native call — it keeps
 * running for the life of the process, and it is trivially reachable: any user
 * indoors, in a tunnel, or on a simulator with no location set never gets a fix.
 * Beyond the leak, a still-pending Expo async call is destroyed against a dead
 * JS runtime on teardown, which is a native crash rather than an exception.
 */
function firstFixWithin(
  m: LocationModule,
  timeoutMs: number,
  requiredAccuracy: number | undefined,
  askToTurnOn: boolean,
): Promise<Region | null> {
  return new Promise((resolve) => {
    let subscription: { remove: () => void } | null = null;
    let settled = false;

    const finish = (region: Region | null) => {
      if (settled) return;
      settled = true;
      clearTimeout(timer);
      subscription?.remove();
      resolve(region);
    };

    // Android's watch does not resolve until its dialog is answered, and nobody reads
    // a dialog against the clock: the time for a fix starts after that.
    let timer = setTimeout(() => finish(null), askToTurnOn ? DIALOG_TIMEOUT_MS : timeoutMs);

    m.watchPositionAsync(
      // Android only: by default every watch may open Google's "turn on location"
      // dialog, and it came back after each "No thanks", because several callers
      // here read a position on mount. Only a tap that ASKS for a position opens it.
      { accuracy: m.Accuracy.Balanced, mayShowUserSettingsDialog: askToTurnOn },
      (location) => {
        // One bogus reading does not end the watch — keep listening for a good
        // fix until the timeout, rather than reporting "no location" because a
        // flaky provider emitted a single NaN. A reading COARSER than the caller
        // asked for is the same kind of unusable: keep watching, because a watch
        // typically narrows as it runs, and report null if it never does. Null
        // is the honest answer — the caller renders no distance rather than one
        // measured from a ±2 km guess.
        //
        // An UNREPORTED accuracy passes. `LocationObjectCoords.accuracy` is
        // `number | null` and some Android providers genuinely leave it null;
        // refusing those would deny distances to real devices in order to guard
        // against a hypothetical. The case this bound exists for — iOS with
        // Precise Location off — reports a number, a large one.
        // No `typeof`/`isFinite` guard: `NaN > 500` is false, so the comparison
        // alone already lets an unusable reading through. Spelling the checks out
        // looked more careful and was dead code — a test written to cover it
        // would have been asserting JS coercion rather than this function.
        //
        // The `?? 0` is NOT redundant with that, though: `accuracy` is typed
        // `number | null`, so it is there for the type checker, and deleting it
        // on the reasoning above fails `tsc`.
        if (requiredAccuracy !== undefined && (location.coords.accuracy ?? 0) > requiredAccuracy) {
          return;
        }
        const region = toRegion(location.coords);
        if (region) finish(region);
      },
      // Watch-level failure (permission pulled mid-watch, provider died): give
      // up now instead of holding the caller until the timeout expires.
      () => finish(null),
    )
      .then((sub) => {
        subscription = sub;
        // Already finished before the subscription landed — remove it here or
        // it watches forever with nobody listening, which is the exact leak
        // this function exists to avoid.
        if (settled) {
          sub.remove();
        } else if (askToTurnOn) {
          clearTimeout(timer);
          timer = setTimeout(() => finish(null), timeoutMs);
        }
      })
      .catch(() => finish(null));
  });
}

function toRegion(coords: { latitude: number; longitude: number }): Region | null {
  // A bogus fix (NaN from a flaky provider) would centre the map on nowhere —
  // treat it as "no fix" rather than propagating it into the viewport.
  if (!Number.isFinite(coords.latitude) || !Number.isFinite(coords.longitude)) return null;
  return {
    latitude: coords.latitude,
    longitude: coords.longitude,
    latitudeDelta: USER_REGION_DELTA,
    longitudeDelta: USER_REGION_DELTA,
  };
}

/**
 * Open this app's OS settings page, where a permanently-denied permission can
 * be re-granted. `openSettings()` is cross-platform, so this is just the
 * swallow-the-rejection wrapper (same shape as `openExternal` in `linking.ts`)
 * — the hint text still tells the user where to go if the jump fails.
 */
export async function openLocationSettings(): Promise<void> {
  try {
    await Linking.openSettings();
  } catch {
    // Nothing actionable for the user beyond the tap doing nothing.
  }
}

/** Why a screen has no position to work from. */
export type RefusalReason = 'blocked' | 'denied' | 'unavailable' | 'imprecise';

/**
 * How a screen should present a refusal, given which one it is.
 *
 * The outcomes are not interchangeable, and collapsing them is a real bug
 * rather than a rough edge:
 *
 *  - `unavailable` — permission GRANTED and the fix timed out: indoors, in a
 *    tunnel, a simulator with no location set. Sending that person to Settings
 *    points them at a switch that is already on, with no way forward.
 *  - `imprecise` — a fix arrived, but coarser than a distance may be measured
 *    from (iOS with Precise Location off returns ~1–3 km). This one was added
 *    after review: bounding the fix by `VIEWER_FIX_MAX_ACCURACY_M` is right —
 *    "a 400 m away" printed off a ±2 km reading is invented — but it turned
 *    those users' screens into a permanent "try again" that could never
 *    succeed, each tap paying for another 5 s GPS watch. The setting is in
 *    Settings, so the CTA goes there; the copy has to name Precise Location,
 *    because "location is off" is false and the user would go looking for a
 *    switch that is already on.
 *  - `blocked` — the OS will not prompt again; Settings is the only fix.
 *  - `denied` — dismissed but re-askable, so it gets a retry that works.
 *
 * `tone` rather than a boolean, because the screens pick their own strings from
 * it and there are now three messages, not two. The decision lives HERE, beside
 * {@link PermissionState}, rather than in the screens: both of them need it,
 * their chrome differs legitimately, and duplicating this choice is what put
 * the wrong answer on the newer screen once already.
 */
export type RefusalPresentation = {
  tone: 'noFix' | 'imprecise' | 'needsPermission';
  openSettings: boolean;
};

const REFUSAL_PRESENTATION = {
  // Settings is the only way forward for a permanently blocked permission and
  // for Precise Location; `denied` can still be re-requested in-app and
  // `unavailable` is a genuine retry, so neither goes there.
  blocked: { tone: 'needsPermission', openSettings: true },
  denied: { tone: 'needsPermission', openSettings: false },
  unavailable: { tone: 'noFix', openSettings: false },
  imprecise: { tone: 'imprecise', openSettings: true },
  // A table rather than the chain of ternaries this started as: `satisfies`
  // makes a fifth reason a COMPILE error here, where the old default arm would
  // have swallowed it into "needs permission, no Settings" — silently, which is
  // the failure this whole function exists to stop.
} as const satisfies Record<RefusalReason, RefusalPresentation>;

export function presentRefusal(reason: RefusalReason): RefusalPresentation {
  return REFUSAL_PRESENTATION[reason];
}

/**
 * How stale a cached fix may be before a DISTANCE is measured from it. Two
 * minutes: long enough that reopening the map is instant, short enough that a
 * walk across town cannot be reported as "50 m".
 */
export const VIEWER_FIX_MAX_AGE_MS = 2 * 60 * 1000;

/**
 * How coarse a cached fix may be, in metres, for the same purpose. iOS with
 * Precise Location OFF returns a ~1–3 km reading, and rendering "713 m" from
 * one is a fabricated precision — the same class of wrong as a fabricated
 * "Closed". Past this, wait for a fresh fix instead.
 */
export const VIEWER_FIX_MAX_ACCURACY_M = 500;

/**
 * The two bounds together — the rule for "a fix someone is about to measure a
 * DISTANCE from", as opposed to one that only has to frame a viewport.
 *
 * One object rather than two constants re-paired at each call site, for the
 * reason {@link positionIfGranted} already gives about itself: a third bound
 * added to the rule must not be able to land in one caller and not the other.
 * It had already happened once — `locateUser` was written with the pair spelled
 * out and `positionIfGranted` with its own copy.
 */
export const VIEWER_FIX_BOUNDS: FixBounds = {
  maxAge: VIEWER_FIX_MAX_AGE_MS,
  requiredAccuracy: VIEWER_FIX_MAX_ACCURACY_M,
};

/**
 * The viewer's position WITHOUT ever prompting, or null.
 *
 * Extracted because it existed twice: the redemption screen reads the fix this
 * way so that a customer at the counter is never blocked by a permission
 * dialog, and the map needs the identical rule so that a distance label never
 * costs the app its one location prompt. Two copies of "the position, if we may
 * already have it" is two places for the next change — coarse location, a
 * cached-fix fallback — to land in only one of.
 */
export async function positionIfGranted(timeoutMs: number = FIX_TIMEOUT_MS): Promise<Region | null> {
  if ((await getLocationPermission()).state !== 'granted') return null;

  return getUserRegion(timeoutMs, VIEWER_FIX_BOUNDS);
}

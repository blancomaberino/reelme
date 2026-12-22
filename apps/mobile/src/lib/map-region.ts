import type { Region } from 'react-native-maps';

type Point = { lat: number; lng: number };

/** Widest frame worth asking for: a phone held upright shows about 100° across,
 *  however far out it zooms, and nothing taller than the map itself. */
const MAX_DELTA = { lat: 170, lng: 98 };
/** Points further apart than this cannot share that frame with room around them. */
const MAX_APART = 80;

/** Padded, and never closer than a few streets. */
function span(distance: number, max: number): number {
  return Math.min(max, Math.max(0.02, distance * 1.4));
}

/** Degrees east from one longitude to another, the 180° meridian included. */
function eastward(from: number, to: number): number {
  return (to - from + 360) % 360;
}

/** The most points one frame can hold, and the westernmost of them. */
function mostTogether(points: Point[]): { west: number; together: Point[] } {
  let best = { west: 0, together: [] as Point[] };
  // From the west, so that the usual case, all of them, is the first one tried.
  for (const { lng: west } of [...points].sort((a, b) => a.lng - b.lng)) {
    const together = points.filter((p) => eastward(west, p.lng) <= MAX_APART);
    if (together.length > best.together.length) best = { west, together };
    if (together.length === points.length) break;
  }
  return best;
}

/**
 * A map region that fits all given points (with padding), or null if none. When they
 * are too far apart to be seen at once it fits as many as it can: the middle of all
 * of them would be a sea with nothing in it.
 */
export function fitRegion(points: Point[]): Region | null {
  const pts = points.filter((p) => Number.isFinite(p.lat) && Number.isFinite(p.lng));
  if (pts.length === 0) return null;
  const { west, together } = mostTogether(pts);
  const lats = together.map((p) => p.lat);
  const minLat = Math.min(...lats);
  const maxLat = Math.max(...lats);
  const width = Math.max(...together.map((p) => eastward(west, p.lng)));
  const middle = west + width / 2;
  return {
    latitude: (minLat + maxLat) / 2,
    longitude: middle > 180 ? middle - 360 : middle,
    latitudeDelta: span(maxLat - minLat, MAX_DELTA.lat),
    longitudeDelta: span(width, MAX_DELTA.lng),
  };
}

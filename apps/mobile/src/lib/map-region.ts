import type { Region } from 'react-native-maps';

/** Padded, never closer than a few streets, and short of the whole globe: Android
 *  works out the frame's edges from it, and past that they meet on the far side. */
function span(distance: number, max: number): number {
  return Math.min(max, Math.max(0.02, distance * 1.4));
}

/** A map region that fits all given points (with padding), or null if none. */
export function fitRegion(points: { lat: number; lng: number }[]): Region | null {
  const pts = points.filter((p) => Number.isFinite(p.lat) && Number.isFinite(p.lng));
  if (pts.length === 0) return null;
  const lats = pts.map((p) => p.lat);
  const lngs = pts.map((p) => p.lng);
  const minLat = Math.min(...lats);
  const maxLat = Math.max(...lats);
  const minLng = Math.min(...lngs);
  const maxLng = Math.max(...lngs);
  return {
    latitude: (minLat + maxLat) / 2,
    longitude: (minLng + maxLng) / 2,
    latitudeDelta: span(maxLat - minLat, 170),
    longitudeDelta: span(maxLng - minLng, 350),
  };
}

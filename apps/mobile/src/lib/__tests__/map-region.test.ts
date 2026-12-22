import { regionFromParams, regionToParams } from '../initial-region';
import { fitRegion } from '../map-region';

const montevideo = { lat: -34.9, lng: -56.16 };
const tokyo = { lat: 35.68, lng: 139.69 };
const osaka = { lat: 34.69, lng: 135.5 };
const suva = { lat: -18.14, lng: 178.44 };
const apia = { lat: -13.83, lng: -171.77 };

describe('fitRegion', () => {
  it('frames every point with some padding', () => {
    const r = fitRegion([{ lat: -34, lng: -56 }, { lat: -35, lng: -58 }]);
    expect(r).toMatchObject({ latitude: -34.5, longitude: -57 });
    expect(r?.latitudeDelta).toBeCloseTo(1.4);
    expect(r?.longitudeDelta).toBeCloseTo(2.8);
  });

  it('has nothing to frame without a usable point', () => {
    expect(fitRegion([])).toBeNull();
    expect(fitRegion([{ lat: NaN, lng: 1 }])).toBeNull();
  });

  it('goes the short way round, and reaches the map as it is', () => {
    const r = fitRegion([suva, apia])!;
    expect(r.longitude).toBeCloseTo(-176.66, 1);
    expect(r.longitudeDelta).toBeCloseTo(9.79 * 1.4, 1);
    const p = regionToParams(r);
    expect(regionFromParams(p.lat, p.lng, p.latDelta, p.lngDelta)).toEqual(r);
  });

  // A phone held upright shows about 100° across, however far out it zooms.
  it('frames the most it can show at once when they are too far apart', () => {
    const r = fitRegion([montevideo, tokyo, osaka])!;
    expect(r.latitude).toBeCloseTo((tokyo.lat + osaka.lat) / 2);
    expect(r.longitude).toBeCloseTo((tokyo.lng + osaka.lng) / 2);

    const one = fitRegion([montevideo, tokyo])!;
    expect(one).toMatchObject({ latitude: montevideo.lat, longitude: montevideo.lng });
  });

  it('never asks for more than fits across the screen', () => {
    const r = fitRegion([montevideo, { lat: 30.04, lng: 20 }])!;
    expect(r.longitude).toBeCloseTo((montevideo.lng + 20) / 2);
    expect(r.longitudeDelta).toBeGreaterThan(20 - montevideo.lng);
    expect(r.longitudeDelta).toBeLessThanOrEqual(98);
  });
});

import { regionFromParams, regionToParams } from '../initial-region';
import { fitRegion } from '../map-region';

const tokyo = { lat: 35.68, lng: 139.69 };
const losAngeles = { lat: 34.05, lng: -118.24 };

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

  it('stays short of the whole globe, and reaches the map as it is', () => {
    const r = fitRegion([tokyo, losAngeles]);
    expect(r?.longitudeDelta).toBe(350);
    const p = regionToParams(r!);
    expect(regionFromParams(p.lat, p.lng, p.latDelta, p.lngDelta)).toEqual(r);
  });
});

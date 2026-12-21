import type { ConfigContext, ExpoConfig } from 'expo/config';

import appConfig from '../app.config';

const build = (): ExpoConfig => appConfig({ config: {} } as ConfigContext);

const pluginOptions = (name: string) =>
  build().plugins?.find((p): p is [string, Record<string, unknown>] => Array.isArray(p) && p[0] === name)?.[1];

afterEach(() => {
  delete process.env.GOOGLE_SERVICES_JSON;
  delete process.env.GOOGLE_MAPS_ANDROID_KEY;
});

it('leaves push out of an Android build that has no Firebase file', () => {
  delete process.env.GOOGLE_SERVICES_JSON;
  expect(build().android).not.toHaveProperty('googleServicesFile');
});

it('hands the Firebase file to the Android build when EAS provides one', () => {
  process.env.GOOGLE_SERVICES_JSON = '/eas/google-services.json';
  expect(build().android?.googleServicesFile).toBe('/eas/google-services.json');
});

it('offers Reelmap for shared text only, not for every text file', () => {
  expect(pluginOptions('expo-share-intent')?.androidIntentFilters).toEqual(['text/plain']);
});

// The Maps SDK throws when the manifest has no key at all, which closes the app on
// its first screen. A rejected key only leaves the map blank.
it.each([
  ['unset', undefined],
  ['empty', ''],
])('still puts a Maps key in the manifest when ours is %s', (_name, value) => {
  if (value === undefined) delete process.env.GOOGLE_MAPS_ANDROID_KEY;
  else process.env.GOOGLE_MAPS_ANDROID_KEY = value;

  expect(build().android?.config?.googleMaps?.apiKey).toBeTruthy();
});

it('uses the real Maps key when there is one', () => {
  process.env.GOOGLE_MAPS_ANDROID_KEY = 'the-real-one';
  expect(build().android?.config?.googleMaps?.apiKey).toBe('the-real-one');
});

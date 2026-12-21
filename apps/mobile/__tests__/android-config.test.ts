import type { ConfigContext, ExpoConfig } from 'expo/config';

import appConfig from '../app.config';

const build = (): ExpoConfig => appConfig({ config: {} } as ConfigContext);

const pluginOptions = (name: string) =>
  build().plugins?.find((p): p is [string, Record<string, unknown>] => Array.isArray(p) && p[0] === name)?.[1];

afterEach(() => {
  delete process.env.GOOGLE_SERVICES_JSON;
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

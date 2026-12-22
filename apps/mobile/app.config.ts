import type { ConfigContext, ExpoConfig } from 'expo/config';

// Dev/prod variants share a codebase but install side-by-side (distinct bundle IDs).
const IS_DEV = process.env.APP_VARIANT === 'development';

/**
 * react-native-maps on Android is Google Maps and needs an API key (iOS uses
 * Apple Maps, no key). With NO key in the manifest the SDK throws as the map
 * mounts, and the map is the first screen, so the app cannot be opened. A key
 * Google rejects only leaves the map blank, so builds without the real one carry
 * a stand-in and everything else still works.
 *
 * Except the build that reaches people: there a blank map would hide behind a
 * green build, so it fails instead. EAS sets both variables on its builders.
 */
function googleMapsKey(): string {
  const key = process.env.GOOGLE_MAPS_ANDROID_KEY;
  if (!key && process.env.EAS_BUILD_PROFILE === 'production' && process.env.EAS_BUILD_PLATFORM === 'android') {
    throw new Error('GOOGLE_MAPS_ANDROID_KEY is not set: this production build would ship a blank map.');
  }
  return key || 'no-google-maps-key';
}

export default ({ config }: ConfigContext): ExpoConfig => ({
  ...config,
  name: IS_DEV ? 'Reelmap (Dev)' : 'Reelmap',
  slug: 'reelmap',
  scheme: 'reelmap',
  owner: 'mindastic',
  version: '1.0.0',
  orientation: 'portrait',
  icon: './assets/images/icon.png',
  userInterfaceStyle: 'automatic',
  ios: {
    bundleIdentifier: IS_DEV ? 'pet.one.reelmap.dev' : 'pet.one.reelmap',
    icon: './assets/expo.icon',
    supportsTablet: true,
    config: { usesNonExemptEncryption: false },
    // Required companion to `locales` below (Expo's localization guide): lets
    // iOS serve a per-language InfoPlist.strings override and fall back to the
    // base Info.plist value for any language we don't ship. Expo does not set
    // it for you — @expo/config-plugins only leaves a "possibly validate
    // CFBundleAllowMixedLocalizations is enabled" TODO. Applies at prebuild.
    infoPlist: { CFBundleAllowMixedLocalizations: true },
  },
  android: {
    package: IS_DEV ? 'pet.one.reelmap.dev' : 'pet.one.reelmap',
    config: { googleMaps: { apiKey: googleMapsKey() } },
    adaptiveIcon: {
      backgroundColor: '#E6F4FE',
      foregroundImage: './assets/images/android-icon-foreground.png',
      backgroundImage: './assets/images/android-icon-background.png',
      monochromeImage: './assets/images/android-icon-monochrome.png',
    },
    predictiveBackGestureEnabled: false,
    // FCM v1: the Firebase client config Android needs before it can mint a push
    // token. The file is an EAS file secret, never committed; EAS puts its path
    // in this variable. Unset, the build still works and push stays off.
    ...(process.env.GOOGLE_SERVICES_JSON
      ? { googleServicesFile: process.env.GOOGLE_SERVICES_JSON }
      : {}),
    // Permissions the libraries and the template declare and the app never uses.
    // Both are "special access" in Play review. Brightness is changed for our own
    // window only (redeem.tsx), which needs no permission; the overlay one is for
    // the dev menu, and the debug manifest declares it for itself.
    blockedPermissions: ['android.permission.WRITE_SETTINGS', 'android.permission.SYSTEM_ALERT_WINDOW'],
  },
  web: { output: 'static', favicon: './assets/images/favicon.png' },
  // Localized permission prompts. The base strings below are Spanish (the app's
  // default locale, 05-mobile-app §1); an English-locale device gets these
  // overrides instead. Expo writes them to `en.lproj/InfoPlist.strings`.
  //
  // Given inline rather than as a file path: @expo/config-plugins' locale
  // resolver takes either ("in the off chance that someone defined the locales
  // json in the config, pass it directly"), and one prompt does not warrant a
  // second file. Nested under `ios` because the resolver hands every TOP-LEVEL
  // key to both platforms — a flat `NSLocation…` would land in Android's
  // `values-b+en/strings.xml` as a string resource nothing reads.
  locales: {
    en: {
      ios: {
        NSLocationWhenInUseUsageDescription:
          'Reelmap uses your location to open the map where you are and show places nearby.',
      },
    },
  },
  extra: {
    apiUrl: process.env.EXPO_PUBLIC_API_URL,
    // EAS project @mindastic/reelmap. Set manually because eas-cli 20.5's config
    // writer can't modify a TS config under TypeScript 6.0 (it reads fine).
    eas: { projectId: process.env.EAS_PROJECT_ID ?? '4d05e4d7-cfac-45d0-afbd-22ae34f69e32' },
  },
  updates: { url: 'https://u.expo.dev/4d05e4d7-cfac-45d0-afbd-22ae34f69e32' },
  runtimeVersion: { policy: 'appVersion' },
  plugins: [
    'expo-router',
    /*
     * Crash reporting (T-052). The plugin is what wires the NATIVE crash
     * handler — a JS-only Sentry catches a render error and misses exactly the
     * class of failure you most need a tracker for (a native module crashing
     * the process leaves nothing behind at all).
     *
     * Included only when SENTRY_ORG/SENTRY_PROJECT are set: the plugin's job at
     * build time is uploading source maps, and without an org it fails the
     * prebuild rather than degrading — which would break every build for
     * anybody who has not been given Sentry credentials. Same conditional
     * idiom as GOOGLE_SERVICES_JSON above.
     *
     * Runtime activation is separate and independent: EXPO_PUBLIC_SENTRY_DSN,
     * read by src/lib/crash-reporting.ts.
     */
    ...(process.env.SENTRY_ORG && process.env.SENTRY_PROJECT
      ? [
          [
            '@sentry/react-native/expo',
            {
              organization: process.env.SENTRY_ORG,
              project: process.env.SENTRY_PROJECT,
              // The auth token is an EAS secret, never committed and never read
              // from app.config.ts — the plugin picks up SENTRY_AUTH_TOKEN from
              // the build environment itself.
            },
          ] as [string, Record<string, string>],
        ]
      : []),
    [
      'expo-splash-screen',
      { backgroundColor: '#208AEF', image: './assets/images/splash-icon.png', imageWidth: 76 },
    ],
    'expo-secure-store',
    [
      'expo-notifications',
      {
        // Android draws the status-bar icon from its alpha channel only: the
        // full-colour app icon would show up as a solid square.
        icon: './assets/images/notification-icon.png',
        color: '#208AEF',
        // The channel src/notifications/push.ts creates and the API targets.
        defaultChannel: 'default',
      },
    ],
    /*
     * Stripe Connect onboarding (T-046, 05 screen #22).
     *
     * A system auth-session browser rather than an in-app WebView, and that is a
     * deliberate call: this flow asks for ID documents and bank details, so the
     * user should see a real URL bar saying `stripe.com`. An app that renders
     * KYC inside its own chrome is indistinguishable from one that is
     * harvesting it. `openAuthSessionAsync` also closes itself on the return
     * redirect, so there is no navigation to intercept by hand.
     */
    'expo-web-browser',
    /*
     * Redemption scanning (T-047, 05 screen #20).
     *
     * Camera is requested ONLY for reading a diner's redemption QR at the till.
     * The purpose string says exactly that: a vague one is what makes people
     * decline, and a declined camera here is recoverable (manual code entry is
     * always available) whereas a rejected App Store review is not.
     */
    [
      'expo-camera',
      {
        cameraPermission: 'Reelmap usa la cámara para escanear el código QR de un cliente al canjear una oferta.',
        // No microphone and no photo library: this scans a barcode, nothing
        // more. `false` DELETES the key rather than writing a default (see the
        // expo-location block above), so the declared surface stays exactly
        // what we use.
        microphonePermission: false,
        recordAudioAndroid: false,
      },
    ],
    /*
     * Brightness (T-047, screen #18): the diner's QR is raised to full while it
     * is on screen and restored on blur. A dim phone in a dim restaurant is the
     * difference between a scan that works and one the staff give up on.
     */
    'expo-brightness',
    // Foreground location (T-100): centres the map on the user on first launch
    // and powers the "locate me" control. WHEN-IN-USE only — Reelmap never
    // tracks in the background, so both background flags stay off (they also
    // trigger extra App Store review questions we have no reason to answer).
    // The plugin writes NSLocationWhenInUseUsageDescription plus the Android
    // ACCESS_COARSE/FINE_LOCATION permissions; `locales.en` above localizes it.
    [
      'expo-location',
      {
        locationWhenInUsePermission:
          'Reelmap usa tu ubicación para abrir el mapa donde estás y mostrarte lugares cerca.',
        isIosBackgroundLocationEnabled: false,
        isAndroidBackgroundLocationEnabled: false,
        // `false` DELETES the key (see @expo/config-plugins applyPermissions) —
        // without this the plugin writes its generic defaults for all four
        // permissions, declaring always/background location and motion that we
        // never request. Keep the declared surface to exactly what we use, so
        // App Store review has nothing extra to ask about.
        locationAlwaysAndWhenInUsePermission: false,
        locationAlwaysPermission: false,
        motionUsagePermission: false,
      },
    ],
    // Share extension (T-025): receive links/text shared from other apps (e.g.
    // Instagram) into Reelmap. iOS app group defaults to group.<bundleId>.
    [
      'expo-share-intent',
      {
        iosActivationRules: {
          NSExtensionActivationSupportsWebURLWithMaxCount: 1,
          NSExtensionActivationSupportsWebPageWithMaxCount: 1,
          NSExtensionActivationSupportsText: true,
        },
        // Android 12+ needs an explicit intent filter to appear in the share
        // sheet; `text/plain` is what Instagram, TikTok, Chrome and WhatsApp
        // send a link or caption as. Not `text/*`: the native module reads only
        // `text/plain` as text and treats a .csv or .vcf as a file, so Reelmap
        // would be offered for those and then open on nothing. (A .txt FILE is
        // `text/plain` too and still does that: it carries no text.) No image/video
        // rules in M1 — screen recordings go through the in-app picker, and
        // media rules would put Reelmap in every photo share sheet.
        androidIntentFilters: ['text/plain'],
      },
    ],
  ],
  experiments: { typedRoutes: true, reactCompiler: true },
});

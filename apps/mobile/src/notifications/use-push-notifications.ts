import { useQueryClient } from '@tanstack/react-query';
import * as Notifications from 'expo-notifications';
import { type Href, router, usePathname, useSegments } from 'expo-router';
import { useEffect } from 'react';

import { queryKeys } from '@/api/keys';
import { useEntrySettled } from '@/lib/use-entry-settled';
import { useSessionStore } from '@/stores/session';
import { useUiStore } from '@/stores/ui';

import {
  configureForegroundHandler,
  registerForPush,
  setCurrentPath,
  setupAndroidChannel,
} from './push';
import { dataFromNotification, dataFromResponse, shareIdFromData, urlFromData } from './routing';

// The deep-link is a validated in-app path (urlFromData enforces a leading `/`)
// resolved at runtime, so it can't be a compile-time typed-route literal.
//
// UNTRUSTED on Android: MainActivity is exported, and any app can start it with
// extras that look like a tapped push. That buys no more than a `reelmap://` link
// does, and it has to stay so: no route may write on mount because of its params.
function pushUrl(url: string): void {
  router.push(url as Href);
}

/**
 * Wires the push-notification leg (T-027) into the app tree. Mounted once in the
 * root layout:
 *  - configures the foreground banner handler + Android channel,
 *  - handles a cold-start tap (stage the deep-link until auth resolves),
 *  - navigates on a warm tap and live-updates an open share screen,
 *  - registers/refreshes the Expo token whenever the session is authed.
 */
export function usePushNotifications(): void {
  const qc = useQueryClient();
  const status = useSessionStore((s) => s.status);
  const pathname = usePathname();
  const settled = useEntrySettled();
  // The auth screens finish with a `dismissTo` of their own, which would replace
  // whatever was pushed the moment the session appeared.
  const signingIn = (useSegments() as string[])[0] === '(auth)';
  const pendingUrl = useUiStore((s) => s.pendingNotificationUrl);

  // Mirror the current route so the foreground handler can suppress a banner for
  // the screen the user is already on.
  useEffect(() => {
    setCurrentPath(pathname);
  }, [pathname]);

  // One-time setup + cold-start tap. `getLastNotificationResponseAsync` returns
  // the tap that launched the app; stage it, and the effect at the end pushes it
  // once there is a session and the entry redirect is out of the way.
  useEffect(() => {
    configureForegroundHandler();
    void setupAndroidChannel();

    let active = true;
    void (async () => {
      try {
        const response = await Notifications.getLastNotificationResponseAsync();
        if (!active) return;
        const url = urlFromData(dataFromResponse(response));
        if (url) useUiStore.getState().setPendingNotificationUrl(url);
      } catch {
        // best-effort: a failed cold-start read must not crash startup
      }
    })();

    return () => {
      active = false;
    };
  }, []);

  // Foreground arrival: refresh the target share so an open status/review screen
  // updates instantly (the banner itself is handled by the handler above).
  useEffect(() => {
    const sub = Notifications.addNotificationReceivedListener((notification) => {
      // The id rides in `data` for every share push (incl. `published`, whose url
      // is /place/… and has no id to parse) so an open share screen live-updates.
      const id = shareIdFromData(dataFromNotification(notification));
      if (id) {
        void qc.invalidateQueries({ queryKey: queryKeys.share(id) });
        // Whoever closed the quick add while it worked is looking at a map without it.
        void qc.invalidateQueries({ queryKey: queryKeys.mapAll() });
        void qc.invalidateQueries({ queryKey: queryKeys.myPlacesAll() });
      }
      // Every push now has a database twin (T-040), so the center and its badge
      // must reflect an arrival that happened while the app was open.
      void qc.invalidateQueries({ queryKey: queryKeys.notifications() });
    });
    return () => sub.remove();
  }, [qc]);

  // Warm tap: staged like a cold one, because the app may be mid-entry or on the
  // login screen. With a session and neither of those, the last effect opens it at once.
  useEffect(() => {
    const sub = Notifications.addNotificationResponseReceivedListener((response) => {
      const url = urlFromData(dataFromResponse(response));
      if (url) useUiStore.getState().setPendingNotificationUrl(url);
    });
    return () => sub.remove();
  }, []);

  // Register on every authed session (first authed launch and after login).
  useEffect(() => {
    if (status === 'authed') void registerForPush();
  }, [status]);

  // Open the deep-link staged above.
  useEffect(() => {
    if (status !== 'authed' || !settled || signingIn || !pendingUrl) return;
    useUiStore.getState().setPendingNotificationUrl(null);
    pushUrl(pendingUrl);
  }, [status, settled, signingIn, pendingUrl]);
}

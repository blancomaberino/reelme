import type { QueryClient } from '@tanstack/react-query';

import { clearPersistedQueryCache } from '@/lib/query-persist';
import { useMapStore } from '@/stores/map';
import { useSessionStore } from '@/stores/session';
import { useSettingsStore } from '@/stores/settings';
import { useUiStore } from '@/stores/ui';
import { useViewportStore } from '@/stores/viewport';

import { clearToken } from './token';

/**
 * Wipe every trace of the signed-in account from this device.
 *
 * Shared by sign-out, account deletion (T-039 privacy screen) and a session the
 * API ended (the 401 interceptor, the cold start) rather than copied: the list below is not obvious — it grew one incident at a time (push
 * token, map scope, remembered viewport, on-disk query cache) — and a second
 * copy would inherit today's list and none of tomorrow's additions. Deletion in
 * particular must clear strictly MORE than sign-out, never less.
 */
export async function clearLocalSession(qc: QueryClient): Promise<void> {
  // In-memory and infallible, so they go FIRST: if one of the persistent wipes
  // below throws, the app must still stop presenting itself as signed in.
  useSessionStore.getState().clear();
  // Drop any authed-only map scope (following/mine) so the now-guest map
  // doesn't send a filter that 401s (T-039).
  useMapStore.getState().clearFilters();
  // An invite this account opened is not the next one's to answer.
  useUiStore.getState().setPendingGroupInvite(null);
  qc.clear();

  // Each remaining step reaches a DIFFERENT persistent store (Keychain,
  // AsyncStorage), and one being unreachable must not strand the others. This
  // used to be a straight `await` chain, so a throwing `clearToken()` skipped
  // everything after it — leaving both the token in the Keychain (the next
  // launch reads it back and signs you in again) and the on-disk query cache,
  // which is this account's private collection in plaintext, for whoever picks
  // up the device next.
  //
  // Sequential rather than Promise.allSettled: the persisted-cache wipe has to
  // stay AFTER `qc.clear()` so it cannot race a persist write scheduled by it.
  const wipes: (() => Promise<void>)[] = [
    clearToken,
    // Forget the remembered viewport (T-100) — it is coarse location data, so
    // the next person to sign in on this device must not open on the previous
    // user's last map position.
    () => useViewportStore.getState().clear(),
    // Which banks somebody uses is theirs too.
    () => useSettingsStore.getState().clearMyCards(),
    // …and the on-disk copy of the cache (T-103).
    clearPersistedQueryCache,
  ];

  for (const wipe of wipes) {
    try {
      await wipe();
    } catch {
      // Best-effort per store: a wipe we cannot perform must not cancel the
      // wipes we can.
    }
  }
}

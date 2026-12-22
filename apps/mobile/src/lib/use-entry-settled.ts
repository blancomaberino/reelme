import { usePathname } from 'expo-router';

import { useSessionStore } from '@/stores/session';

/**
 * True once the entry Redirect (`app/index.tsx`) has moved the app off `/`.
 *
 * Anything that navigates on a cold start (a shared link, a tapped notification)
 * has to wait for this and not merely for the session to resolve: the redirect
 * fires on that same change, the later of the two wins, and on an Android cold
 * start that was the redirect. The share opened the map and its link was gone.
 */
export function useEntrySettled(): boolean {
  const resolved = useSessionStore((s) => s.status !== 'loading');
  return usePathname() !== '/' && resolved;
}

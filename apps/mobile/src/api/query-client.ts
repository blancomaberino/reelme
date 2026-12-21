import { QueryClient } from '@tanstack/react-query';

/**
 * The app's one QueryClient.
 *
 * It lives here rather than in `app/_layout.tsx` because non-React code needs
 * it too — the axios interceptor has to tear the cache down on a 401, and it
 * cannot import a route file to get at it.
 */
/** How long an answer counts as fresh, unless a query says otherwise. */
export const DEFAULT_STALE_MS = 60_000;

export const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      staleTime: DEFAULT_STALE_MS,
      retry: 2,
      // Default `networkMode: 'online'`: with onlineManager wired to NetInfo
      // (lib/network.ts), a query with no cached data PARKS
      // (`fetchStatus: 'paused'`) while offline instead of burning its retries.
      // Screens read `isPaused` to tell "offline" apart from "failed" and from
      // "genuinely empty" (T-103).
    },
    mutations: {
      retry: 0,
      // Writes deliberately opt OUT of pausing. The default would hold an
      // offline mutation pending and replay it whenever the network returns —
      // possibly minutes later, on a screen the user has long left, against
      // state they've since changed. Failing immediately with a NetworkError
      // lets the screen say so and lets the user decide to retry.
      networkMode: 'always',
    },
  },
});

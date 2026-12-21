import { isAxiosError } from 'axios';

import { NetworkError } from '@/api/types';

/**
 * Why a detail screen has nothing to show. Three facts that need three
 * sentences: "it is gone" tells you to stop looking, "you are offline" and "we
 * failed" tell you to try again. Saying "not found" for all of them made a
 * tunnel look like a deleted restaurant.
 */
export type LoadFailure = 'notFound' | 'offline' | 'error';

/**
 * @param isPaused React Query parked the request because the device is offline —
 *   it never ran, so there is no error to inspect.
 */
export function loadFailure(error: unknown, isPaused: boolean): LoadFailure {
  if (isPaused || error instanceof NetworkError) return 'offline';
  // No error and no data: the request was never enabled (a link with no id).
  if (error == null) return 'notFound';
  const status = isAxiosError(error) ? error.response?.status : undefined;
  return status === 404 || status === 410 ? 'notFound' : 'error';
}

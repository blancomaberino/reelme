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
 *   it never ran, so any error is from the one before.
 */
export function loadFailure(error: unknown, isPaused: boolean): LoadFailure {
  // First: it was answered. Losing signal afterwards parks the next request, and
  // does not bring the thing back.
  const status = isAxiosError(error) ? error.response?.status : undefined;
  if (status === 404 || status === 410) return 'notFound';
  if (isPaused || error instanceof NetworkError) return 'offline';
  // No error and no data: the request was never enabled (a link with no id).
  return error == null ? 'notFound' : 'error';
}

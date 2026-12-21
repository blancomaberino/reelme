import type { Href } from 'expo-router';

import { useUiStore } from '@/stores/ui';

/**
 * Where signing in lands, for all four screens that can finish it. Whatever the
 * person was doing when the app asked for an account comes first: a shared video
 * (T-025), then a group invite, then the map.
 */
export function postAuthRoute(): Href {
  const { pendingShare, pendingGroupInvite, setPendingGroupInvite } = useUiStore.getState();
  if (pendingShare) return '/(main)/share';
  if (pendingGroupInvite) {
    // Used up HERE and nowhere else: the invite screen is still mounted under the
    // sign-in, and clearing it there on `authed` beat this read to it.
    setPendingGroupInvite(null);
    return { pathname: '/group/[token]', params: { token: pendingGroupInvite } };
  }
  return '/(main)/map';
}

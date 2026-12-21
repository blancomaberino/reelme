import type { Href } from 'expo-router';

import { useUiStore } from '@/stores/ui';

/**
 * Where signing in lands, for all four screens that can finish it. Whatever the
 * person was doing when the app asked for an account comes first: a shared video
 * (T-025), then a group invite, then the map.
 */
export function postAuthRoute(): Href {
  const { pendingShare, pendingGroupInvite } = useUiStore.getState();
  if (pendingShare) return '/(main)/share';
  if (pendingGroupInvite) return { pathname: '/group/[token]', params: { token: pendingGroupInvite } };
  return '/(main)/map';
}

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import { loadFailure } from '@/lib/load-failure';

import { api } from '../client';
import { queryKeys } from '../keys';
import type { GroupInvite, PlaceListSummary } from '../lists';

import { forgetList } from './useLists';

/**
 * What an invite link opens. The token goes in the body, never the URL: it is a
 * working credential, and URLs are what logs keep.
 */
export function useGroupInvite(token: string, enabled: boolean) {
  return useQuery({
    queryKey: queryKeys.groupInvite(token),
    queryFn: async () => {
      const { data } = await api.post<{ data: GroupInvite }>('/group-invites/preview', { token });
      return data.data;
    },
    enabled: enabled && token !== '',
    retry: false,
    staleTime: 0,
  });
}

export function useAcceptInvite() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: async (token: string): Promise<PlaceListSummary> => {
      const { data } = await api.post<{ data: PlaceListSummary }>('/group-invites/accept', { token });
      return data.data;
    },
    onSuccess: () => qc.invalidateQueries({ queryKey: queryKeys.lists() }),
  });
}

/** The group's invite token (owner only). Asking again keeps a live one and extends it. */
export function useInviteToken() {
  return useMutation({
    mutationFn: async (listId: string): Promise<string> => {
      const { data } = await api.post<{ data: { token: string } }>(`/me/lists/${encodeURIComponent(listId)}/invite`);
      return data.data.token;
    },
  });
}

/** Stop the link that was shared from working (owner only). */
export function useRevokeInvite() {
  return useMutation({
    mutationFn: (listId: string) => api.delete(`/me/lists/${encodeURIComponent(listId)}/invite`),
  });
}

/** Somebody who is not in the group any more is what was asked for, not a failure. */
function deleteMember(v: { listId: string; userId: string }) {
  return api
    .delete(`/me/lists/${encodeURIComponent(v.listId)}/members/${encodeURIComponent(v.userId)}`)
    .catch((error: unknown) => {
      if (loadFailure(error, false) !== 'notFound') throw error;
    });
}

/** Put somebody out (owner). */
export function useRemoveMember() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: deleteMember,
    onSuccess: () => qc.invalidateQueries({ queryKey: queryKeys.lists() }),
  });
}

/** Leave a group. Same call as putting somebody out, but the group is gone for me. */
export function useLeaveGroup() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: deleteMember,
    onSuccess: (_r, v) => forgetList(qc, v.listId),
    // It may have become theirs meanwhile, and an owner cannot leave: show it as it is.
    onError: (_e, v) => qc.invalidateQueries({ queryKey: queryKeys.list(v.listId) }),
  });
}

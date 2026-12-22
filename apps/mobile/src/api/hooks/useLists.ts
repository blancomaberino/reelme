import { type QueryClient, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import { api } from '../client';
import { queryKeys } from '../keys';
import { DEFAULT_STALE_MS } from '../query-client';
import type { ListKind, PlaceListDetail, PlaceListSummary, PublicPlaceList } from '../lists';
import { useMapStore } from '@/stores/map';

/**
 * A list the viewer can no longer open: deleted, left, or put out of. The map
 * must let go of it too, or it keeps asking for a list that 404s. Leaves the
 * list's own query alone, so it is safe while a screen is still showing it.
 */
export function releaseList(qc: QueryClient, id: string): void {
  if (useMapStore.getState().filters.list?.id === id) useMapStore.getState().setList(null);
  // Out of the rows already here too: with no signal they are all there is, on this
  // launch and the next, and asking again only waits.
  const without = (rows?: PlaceListSummary[]) => rows?.filter((row) => row.id !== id);
  qc.setQueryData<PlaceListSummary[]>(queryKeys.lists(), without);
  qc.setQueriesData<PlaceListSummary[]>({ queryKey: queryKeys.listsContainingAll() }, without);
  // Not the whole `lists` prefix: that would ask again for the list that is gone.
  void qc.invalidateQueries({ queryKey: queryKeys.lists(), exact: true });
  void qc.invalidateQueries({ queryKey: queryKeys.listsContainingAll() });
  void qc.invalidateQueries({ queryKey: queryKeys.mapAll() });
  void qc.invalidateQueries({ queryKey: queryKeys.myPlacesAll() });
}

/** The same, and nothing of it stays cached. */
export function forgetList(qc: QueryClient, id: string): void {
  qc.removeQueries({ queryKey: queryKeys.list(id) });
  releaseList(qc, id);
}

/**
 * The viewer's place lists (T-062), newest-touched first. Pass `containsPlaceId`
 * to also get a `contains` flag per list (for the save-to-list picker).
 */
export function useLists(containsPlaceId?: string, opts?: { enabled?: boolean }) {
  return useQuery({
    enabled: opts?.enabled ?? true,
    queryKey: containsPlaceId ? queryKeys.listsContaining(containsPlaceId) : queryKeys.lists(),
    queryFn: async () => {
      const { data } = await api.get<{ data: PlaceListSummary[] }>('/me/lists', {
        params: containsPlaceId ? { contains: Number(containsPlaceId) } : undefined,
      });
      return data.data;
    },
    staleTime: containsPlaceId ? 0 : 30_000,
  });
}

/** A single list with its places. A group is never taken as fresh: others change it. */
export function useList(id: string | null) {
  return useQuery({
    queryKey: queryKeys.list(id ?? ''),
    queryFn: async () => {
      const { data } = await api.get<{ data: PlaceListDetail }>(`/me/lists/${encodeURIComponent(id as string)}`);
      return data.data;
    },
    enabled: !!id,
    staleTime: (query) => (query.state.data?.is_group ? 0 : DEFAULT_STALE_MS),
  });
}

/**
 * A shared list read by its public_slug (T-063). Public — works for guests; the
 * API 404s a private/missing list, which surfaces here as a query error.
 */
export function usePublicList(slug: string | null) {
  return useQuery({
    queryKey: queryKeys.publicList(slug ?? ''),
    queryFn: async () => {
      const { data } = await api.get<{ data: PublicPlaceList }>(`/lists/${encodeURIComponent(slug as string)}`);
      return data.data;
    },
    enabled: !!slug,
    retry: false,
  });
}

/** Update a list's name and/or public flag (T-062/T-063). Returns the updated
 *  summary — including the minted `public_slug` when it is toggled public. */
export function useUpdateList() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: async (v: { id: string; name?: string; is_public?: boolean }): Promise<PlaceListSummary> => {
      const { data } = await api.patch<{ data: PlaceListSummary }>(
        `/me/lists/${encodeURIComponent(v.id)}`,
        { name: v.name, is_public: v.is_public },
      );
      return data.data;
    },
    onSuccess: (_r, v) => {
      void qc.invalidateQueries({ queryKey: queryKeys.list(v.id) });
      void qc.invalidateQueries({ queryKey: queryKeys.lists() });
    },
  });
}

/** Save a copy of a shared (public) list into the caller's own lists (T-063). */
export function useCopyList() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: async (publicSlug: string): Promise<PlaceListDetail> => {
      const { data } = await api.post<{ data: PlaceListDetail }>(
        `/me/lists/${encodeURIComponent(publicSlug)}/copy`,
      );
      return data.data;
    },
    onSuccess: () => qc.invalidateQueries({ queryKey: queryKeys.lists() }),
  });
}

/** Create a new list, or a group. */
export function useCreateList(kind: ListKind = 'personal') {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: async (name: string): Promise<PlaceListSummary> => {
      const { data } = await api.post<{ data: PlaceListSummary }>(
        '/me/lists',
        kind === 'group' ? { name, is_group: true } : { name },
      );
      return data.data;
    },
    onSuccess: () => qc.invalidateQueries({ queryKey: queryKeys.lists() }),
  });
}

/** Delete a list. */
export function useDeleteList() {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: (id: string) => api.delete(`/me/lists/${encodeURIComponent(id)}`),
    onSuccess: (_r, id) => forgetList(qc, id),
  });
}

/**
 * Add / remove a place across lists. Invalidates the affected list detail + the
 * index (item counts), AND the home map + "my places" — because a saved place is
 * part of my personal collection (scopeMine), so saving/un-saving must refresh
 * those surfaces too (T-071), not just the list screens.
 */
export function useListMembership() {
  const qc = useQueryClient();
  const invalidate = (listId: string) => {
    void qc.invalidateQueries({ queryKey: queryKeys.list(listId) });
    void qc.invalidateQueries({ queryKey: queryKeys.lists() });
    void qc.invalidateQueries({ queryKey: queryKeys.myPlacesAll() });
    void qc.invalidateQueries({ queryKey: queryKeys.mapAll() });
  };

  const add = useMutation({
    mutationFn: (v: { listId: string; placeId: string }) =>
      api.post(`/me/lists/${encodeURIComponent(v.listId)}/places/${encodeURIComponent(v.placeId)}`),
    onSuccess: (_r, v) => invalidate(v.listId),
  });

  const remove = useMutation({
    mutationFn: (v: { listId: string; placeId: string }) =>
      api.delete(`/me/lists/${encodeURIComponent(v.listId)}/places/${encodeURIComponent(v.placeId)}`),
    onSuccess: (_r, v) => invalidate(v.listId),
  });

  return { add, remove };
}

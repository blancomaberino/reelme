import { Ionicons } from '@expo/vector-icons';
import { useQueryClient } from '@tanstack/react-query';
import { Stack, router, useLocalSearchParams } from 'expo-router';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { ActivityIndicator, Alert, Pressable, RefreshControl, ScrollView, Share, StyleSheet, Text, View } from 'react-native';
import MapView, { PROVIDER_DEFAULT } from 'react-native-maps';
import { SafeAreaView, useSafeAreaInsets } from 'react-native-safe-area-context';

import { useLeaveGroup } from '@/api/hooks/useGroups';
import { releaseList, useDeleteList, useList, useUpdateList } from '@/api/hooks/useLists';
import type { PlaceListSummary } from '@/api/lists';
import { Button } from '@/components/button';
import { GroupPeople } from '@/components/lists/group-people';
import { AddPlaceToListSheet } from '@/components/place/add-to-list-search';
import { ScreenHeader } from '@/components/screen-header';
import { PlaceMarker } from '@/components/map/place-marker';
import { useT } from '@/i18n';
import { listShareUrl, listWebUrl } from '@/lib/directions';
import { regionToParams } from '@/lib/initial-region';
import { loadFailure } from '@/lib/load-failure';
import { fitRegion } from '@/lib/map-region';
import { safeBack } from '@/lib/nav';
import { useFormat } from '@/lib/use-format';
import { useSessionStore } from '@/stores/session';
import { fonts, type Palette, useColors } from '@/theme/colors';
import { space } from '@/theme/tokens';

export default function ListDetailScreen() {
  const { id, name } = useLocalSearchParams<{ id: string; name?: string }>();
  const c = useColors();
  const t = useT();
  const fmt = useFormat();
  const insets = useSafeAreaInsets();
  const styles = useMemo(() => makeStyles(c), [c]);

  // Stable identity: PlaceMarker is memoized on `onPress`, so an inline arrow
  // would rebuild every marker on every render — the perf pattern that
  // component exists for.
  const openPlace = useCallback(
    (slug: string) => router.push({ pathname: '/place/[slug]', params: { slug } }),
    [],
  );
  const { data, error, isLoading, isError, isPaused, refetch } = useList(id ?? null);
  const failure = isError || (isPaused && !data) ? loadFailure(error, isPaused) : null;
  // A refetch that 404s keeps the last answer: a group I was put out of would go
  // on showing its map. Any other failure is no reason to hide what we have.
  const gone = failure === 'notFound';
  const list = gone ? undefined : data;
  const isGroup = list?.is_group ?? false;
  const meId = useSessionStore((s) => s.user?.id);
  const [pulling, setPulling] = useState(false);
  const leave = useLeaveGroup();
  const del = useDeleteList();
  const update = useUpdateList();
  const [addOpen, setAddOpen] = useState(false);

  const openShareSheet = (publicSlug: string, listName: string) => {
    const deepLink = listShareUrl(publicSlug);
    // Prefer the web URL for the message (universal), falling back to the deep
    // link — Android drops `url` and only surfaces `message`, so the message
    // must always carry a link.
    const link = listWebUrl(publicSlug) ?? deepLink;
    void Share.share({
      message: `${t('shareList.message', { name: listName })}\n${link}`,
      url: deepLink,
    });
  };

  // Share = publish-if-needed, then open the OS sheet with the shareable link.
  const onShare = () => {
    if (!list) return;
    if (list.is_public && list.public_slug) {
      openShareSheet(list.public_slug, list.name);
      return;
    }
    update.mutate(
      { id: id as string, is_public: true },
      {
        onSuccess: (updated: PlaceListSummary) => {
          if (updated.public_slug) openShareSheet(updated.public_slug, updated.name);
        },
        onError: () => Alert.alert(t('shareList.error')),
      },
    );
  };

  const items = useMemo(() => list?.items ?? [], [list?.items]);
  const region = useMemo(() => fitRegion(items.map((i) => i.place)), [items]);

  // Framed on the list's own places: a group's are often in a city this phone's
  // map has never been to.
  const onViewMap = () =>
    router.push({
      pathname: '/(main)/map',
      params: {
        list: id as string,
        listName: list?.name ?? '',
        listKind: isGroup ? 'group' : 'personal',
        ...(region ? regionToParams(region) : {}),
        // A map that is already open acts on a CHANGE of params, so asking for the
        // same list twice has to look like one.
        openedAt: String(Date.now()),
      },
    });
  const memberIds = useMemo(() => new Set(items.map((i) => i.place.id)), [items]);

  const qc = useQueryClient();
  useEffect(() => {
    if (gone && id) releaseList(qc, id);
  }, [gone, id, qc]);

  const onPull = () => {
    setPulling(true);
    void refetch().finally(() => setPulling(false));
  };

  // iOS reads `tintColor`; Android reads `colors`, on a disc it draws itself.
  const refreshControl = (
    <RefreshControl
      // With no signal the request waits, and may do so for hours.
      refreshing={pulling && !isPaused}
      onRefresh={onPull}
      tintColor={c.primary}
      colors={[c.primary]}
      progressBackgroundColor={c.surface}
    />
  );

  const onLeave = () => {
    if (!list || !meId) return;
    Alert.alert(t('groups.leave.title', { name: list.name }), t('groups.leave.message'), [
      { text: t('common.cancel'), style: 'cancel' },
      {
        text: t('groups.leave.cta'),
        style: 'destructive',
        onPress: () =>
          leave.mutate(
            { listId: list.id, userId: meId },
            { onSuccess: () => safeBack(), onError: () => Alert.alert(t('groups.actionError')) },
          ),
      },
    ]);
  };

  const onDelete = () => {
    const name = list?.name ?? '';
    const title = isGroup ? t('groups.delete.title') : t('lists.deleteConfirm.title');
    const message = isGroup ? t('groups.delete.message', { name }) : t('lists.deleteConfirm.message', { name });
    Alert.alert(title, message, [
      { text: t('common.cancel'), style: 'cancel' },
      {
        text: t(isGroup ? 'groups.delete.cta' : 'lists.delete'),
        style: 'destructive',
        onPress: () =>
          del.mutate(id as string, {
            onSuccess: () => safeBack(),
            onError: () => Alert.alert(t('groups.actionError')),
          }),
      },
    ]);
  };

  return (
    <SafeAreaView style={styles.safe} edges={['top']}>
      <Stack.Screen options={{ headerShown: false }} />
      <ScreenHeader
        title={list?.name ?? name ?? ''}
        right={
          list ? (
            <View style={styles.headerActions}>
              <Pressable
                accessibilityRole="button"
                accessibilityLabel={t('save.addPlace')}
                onPress={() => setAddOpen(true)}
                hitSlop={12}
              >
                <Ionicons name="add-circle-outline" size={24} color={c.primary} />
              </Pressable>
              {items.length > 0 ? (
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel={t('lists.viewOnMap')}
                  onPress={onViewMap}
                  hitSlop={12}
                >
                  <Ionicons name="map-outline" size={22} color={c.primary} />
                </Pressable>
              ) : null}
              {/* A group is private: people get in by invite, not by a public link. */}
              {isGroup ? null : (
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel={t('lists.share')}
                  onPress={onShare}
                  disabled={update.isPending}
                  hitSlop={12}
                >
                  <Ionicons name="share-outline" size={22} color={update.isPending ? c.muted : c.primary} />
                </Pressable>
              )}
              {isGroup && list.role !== 'owner' ? null : (
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel={t(isGroup ? 'groups.delete' : 'lists.delete')}
                  onPress={onDelete}
                  hitSlop={12}
                >
                  <Ionicons name="trash-outline" size={22} color={c.danger} />
                </Pressable>
              )}
            </View>
          ) : undefined
        }
      />

      {list && isGroup ? <GroupPeople group={list} onLeave={onLeave} /> : null}

      {isLoading && !failure ? (
        <ActivityIndicator color={c.primary} style={styles.loading} />
      ) : !list ? (
        <View style={styles.empty}>
          <Ionicons name={gone ? 'lock-closed-outline' : 'cloud-offline-outline'} size={40} color={c.muted} />
          {gone ? <Text style={[styles.rowName, styles.goneTitle]} accessibilityRole="header">{t('lists.gone.title')}</Text> : null}
          <Text style={styles.emptyText}>{t(gone ? 'lists.gone.body' : 'lists.loadError')}</Text>
          {gone ? null : <Button title={t('common.tryAgain')} variant="secondary" onPress={() => void refetch()} />}
        </View>
      ) : items.length === 0 ? (
        <ScrollView
          contentContainerStyle={styles.empty}
          refreshControl={refreshControl}
        >
          <Ionicons name="location-outline" size={40} color={c.muted} />
          <Text style={styles.emptyText}>{t(isGroup ? 'groups.emptyPlaces' : 'lists.empty.places')}</Text>
          <Pressable
            accessibilityRole="button"
            accessibilityLabel={t('save.addPlace')}
            onPress={() => setAddOpen(true)}
            style={({ pressed }) => [styles.emptyCta, pressed && styles.pressed]}
          >
            <Ionicons name="add" size={18} color={c.onPrimary} />
            <Text style={styles.emptyCtaText}>{t('save.addPlace')}</Text>
          </Pressable>
        </ScrollView>
      ) : (
        <ScrollView
          contentContainerStyle={[styles.scroll, { paddingBottom: insets.bottom + space.md }]}
          refreshControl={refreshControl}
        >
          {region ? (
            <MapView
              // `initialRegion` is read once: start over when a friend's place moves the frame.
              key={Object.values(region).join()}
              style={styles.map}
              provider={PROVIDER_DEFAULT}
              initialRegion={region}
              showsPointsOfInterests={false}
            >
              {items.map((i) => (
                <PlaceMarker
                  key={i.place.id}
                  pin={i.place}
                  selected={false}
                  // Always the detailed photo pin: a list map fits a handful of
                  // places to bounds, which is the main map's zoomed-in state.
                  detailed
                  onPress={openPlace}
                />
              ))}
            </MapView>
          ) : null}

          {items.map((i) => (
            <Pressable
              key={i.place.id}
              accessibilityRole="button"
              onPress={() => router.push({ pathname: '/place/[slug]', params: { slug: i.place.slug } })}
              style={({ pressed }) => [styles.row, pressed && styles.pressed]}
            >
              <Ionicons name="location" size={20} color={c.primary} />
              <View style={styles.rowBody}>
                <Text style={styles.rowName} numberOfLines={1}>
                  {i.place.name}
                </Text>
                <Text style={styles.rowSub} numberOfLines={1}>
                  {[fmt.priceLine(i.place.category, i.place.price_range), i.place.city].filter(Boolean).join(' · ')}
                </Text>
                {i.added_by ? (
                  <Text style={styles.rowSub} numberOfLines={1}>
                    {i.added_by.id === meId
                      ? t('groups.addedByYou')
                      : t('groups.addedBy', { username: i.added_by.username })}
                  </Text>
                ) : null}
                {i.note ? (
                  <Text style={styles.note} numberOfLines={2}>
                    {i.note}
                  </Text>
                ) : null}
              </View>
              <Ionicons name="chevron-forward" size={18} color={c.muted} />
            </Pressable>
          ))}
        </ScrollView>
      )}

      {addOpen && id ? (
        <AddPlaceToListSheet visible onClose={() => setAddOpen(false)} listId={id} memberIds={memberIds} />
      ) : null}
    </SafeAreaView>
  );
}

const makeStyles = (c: Palette) =>
  StyleSheet.create({
    safe: { flex: 1, backgroundColor: c.background },
    headerActions: { flexDirection: 'row', alignItems: 'center', gap: 18 },
    loading: { paddingVertical: 40 },
    empty: { alignItems: 'center', gap: 10, paddingTop: 80, paddingHorizontal: 40 },
    emptyText: { fontSize: 15, color: c.muted, textAlign: 'center' },
    emptyCta: {
      flexDirection: 'row',
      alignItems: 'center',
      gap: 6,
      marginTop: 8,
      backgroundColor: c.primary,
      paddingHorizontal: 18,
      paddingVertical: 11,
      borderRadius: 999,
    },
    emptyCtaText: { color: c.onPrimary, fontSize: 15, fontWeight: '700' },
    scroll: { padding: 16, gap: 4 },
    map: { height: 200, borderRadius: 16, overflow: 'hidden', marginBottom: 12 },
    row: { flexDirection: 'row', alignItems: 'center', gap: 12, paddingVertical: 12, borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: c.border },
    pressed: { opacity: 0.6 },
    rowBody: { flex: 1, gap: 2 },
    rowName: { fontFamily: fonts.display, fontSize: 16, fontWeight: '700', color: c.text },
    goneTitle: { textAlign: 'center' },
    rowSub: { fontSize: 13, color: c.muted },
    note: { fontSize: 13, color: c.ink2, marginTop: 2 },
  });

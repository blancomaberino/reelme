import { Ionicons } from '@expo/vector-icons';
import { memo, useMemo, useRef } from 'react';
import { Animated, Pressable, StyleSheet, Text, View } from 'react-native';
import { RectButton, Swipeable } from 'react-native-gesture-handler';

import type { PlaceSummary } from '@/api/places';
import { Thumbnail } from '@/components/place/thumbnail';
import { Skeleton } from '@/components/skeleton';
import { useT } from '@/i18n';
import { useFormat } from '@/lib/use-format';
import type { PlaceStatus } from '@/lib/use-place-status';
import { fonts, type Palette, useColors } from '@/theme/colors';

type Props = {
  place: PlaceSummary;
  onPress: (slug: string) => void;
  /** When provided, enables "remove from my map" — a ⋯ button + left-swipe. */
  onRemove?: (place: PlaceSummary) => void;
  /** How far and whether it is open — see `NearbyPlaceCard`, which supplies it. */
  status?: PlaceStatus;
};

/**
 * One row of the personal "my places" list (T-071) — the list twin of a map
 * pin: poster, name, cuisine/price, city, and a saved marker. Left-swipe or the
 * ⋯ button removes it from my collection (dismiss my share / un-save).
 */
function MyPlaceCardBase({ place, onPress, onRemove, status }: Props) {
  const c = useColors();
  const t = useT();
  const fmt = useFormat();
  const styles = useMemo(() => makeStyles(c), [c]);
  const swipeRef = useRef<Swipeable>(null);

  const line = fmt.priceLine(place.category, place.price_range);
  const label = t('myPlaces.remove');
  // A pin that's mine only through a save (not one of my shares) gets the marker.
  const savedOnly = !!place.mine?.saved && !place.mine?.share_id;

  const triggerRemove = () => {
    swipeRef.current?.close();
    onRemove?.(place);
  };

  const renderRightActions = (
    _progress: Animated.AnimatedInterpolation<number>,
    dragX: Animated.AnimatedInterpolation<number>,
  ) => {
    const scale = dragX.interpolate({ inputRange: [-96, -24, 0], outputRange: [1, 0.86, 0.4], extrapolate: 'clamp' });
    const opacity = dragX.interpolate({ inputRange: [-72, -24, 0], outputRange: [1, 0.5, 0], extrapolate: 'clamp' });
    return (
      <RectButton accessibilityLabel={label} onPress={triggerRemove} style={styles.swipeAction}>
        <Animated.View style={[styles.swipeInner, { opacity, transform: [{ scale }] }]}>
          <Ionicons name="trash-outline" size={22} color={c.onPrimary} />
          <Text style={styles.swipeText}>{label}</Text>
        </Animated.View>
      </RectButton>
    );
  };

  const card = (
    <Pressable
      accessibilityRole="button"
      // The status belongs IN the label: a labelled Pressable is one element on
      // iOS, and its children vanish from the accessibility tree.
      accessibilityLabel={[place.name, status?.spoken].filter(Boolean).join(', ')}
      onPress={() => onPress(place.slug)}
      style={({ pressed }) => [styles.card, pressed && styles.pressed]}
      // Stable handle for the E2E flows. Matching these rows on `text: ".*"`
      // picks up the header and the tab bar too, so which one a tap lands on
      // depends on hierarchy order rather than on anything the flow means.
      testID="my-place-card"
    >
      <Thumbnail uri={place.thumbnail_url ?? null} style={styles.thumb} />
      <View style={styles.body}>
        <Text style={styles.name} numberOfLines={1}>
          {place.name}
        </Text>
        {status?.spoken ? (
          <View style={styles.metaRow} testID="place-card-status">
            {status.distance ? <Text style={styles.distance}>{status.distance}</Text> : null}
            {status.openText ? (
              <Text style={status.open ? styles.openCue : styles.closedCue}>{status.openText}</Text>
            ) : null}
          </View>
        ) : null}
        <View style={styles.metaRow}>
          {line ? <Text style={styles.meta}>{line}</Text> : null}
          {place.city ? <Text style={styles.muted}>{place.city}</Text> : null}
        </View>
        <View style={styles.badgeRow}>
          {savedOnly ? (
            <View style={styles.savedChip}>
              <Ionicons name="bookmark" size={11} color={c.primary} />
              <Text style={styles.savedText}>{t('myPlaces.saved')}</Text>
            </View>
          ) : null}
          {place.rating?.google?.value != null ? (
            <View style={styles.ratingChip}>
              <Text style={styles.ratingText}>★ {place.rating.google.value.toFixed(1)}</Text>
            </View>
          ) : null}
        </View>
      </View>
      {onRemove ? (
        <Pressable
          accessibilityRole="button"
          accessibilityLabel={label}
          hitSlop={10}
          onPress={triggerRemove}
          style={styles.more}
        >
          <Ionicons name="ellipsis-horizontal" size={18} color={c.muted} />
        </Pressable>
      ) : null}
    </Pressable>
  );

  if (!onRemove) return card;

  return (
    <Swipeable
      ref={swipeRef}
      friction={2}
      rightThreshold={44}
      overshootRight={false}
      renderRightActions={renderRightActions}
    >
      {card}
    </Swipeable>
  );
}

export const MyPlaceCard = memo(MyPlaceCardBase);

/**
 * The card's loading twin (T-108). It lives here, next to the real card, on
 * purpose: it reuses the very same `card` and `thumb` styles, so a row is
 * exactly as tall as the card it stands in for and the two cannot drift apart
 * when someone changes the padding or the corner radius.
 */
export function MyPlaceCardSkeleton() {
  const c = useColors();
  const styles = useMemo(() => makeStyles(c), [c]);

  return (
    <View style={styles.card}>
      <Skeleton height={72} width={72} shape="block" style={styles.thumb} />
      <View style={styles.body}>
        <Skeleton height={17} width="66%" />
        <Skeleton height={13} width="44%" />
        <Skeleton height={15} width={58} />
      </View>
    </View>
  );
}

const makeStyles = (c: Palette) =>
  StyleSheet.create({
    card: {
      flexDirection: 'row',
      gap: 12,
      padding: 12,
      backgroundColor: c.surface,
      borderRadius: 16,
      borderWidth: StyleSheet.hairlineWidth,
      borderColor: c.border,
    },
    pressed: { opacity: 0.7 },
    thumb: { width: 72, height: 72, borderRadius: 12 },
    body: { flex: 1, gap: 4, justifyContent: 'center' },
    name: { fontFamily: fonts.display, fontSize: 17, fontWeight: '700', color: c.text, letterSpacing: -0.2, paddingRight: 24 },
    metaRow: { flexDirection: 'row', gap: 8, alignItems: 'center', flexWrap: 'wrap' },
    meta: { fontSize: 14, color: c.text, textTransform: 'capitalize' },
    muted: { fontSize: 13, color: c.muted },
    distance: { fontSize: 13, fontWeight: '700', color: c.text },
    openCue: { fontSize: 13, fontWeight: '600', color: c.green },
    closedCue: { fontSize: 13, fontWeight: '600', color: c.muted },
    badgeRow: { flexDirection: 'row', gap: 6, alignItems: 'center' },
    savedChip: { flexDirection: 'row', alignItems: 'center', gap: 3, backgroundColor: c.primarySoft, borderRadius: 6, paddingHorizontal: 6, paddingVertical: 2 },
    savedText: { color: c.primary, fontSize: 11, fontWeight: '700' },
    ratingChip: { backgroundColor: c.goldSoft, borderRadius: 6, paddingHorizontal: 6, paddingVertical: 2 },
    ratingText: { color: c.gold, fontSize: 11, fontWeight: '700' },
    more: { position: 'absolute', top: 8, right: 8, padding: 4 },
    swipeAction: { width: 108, marginLeft: 8, borderRadius: 16, backgroundColor: c.danger, alignItems: 'center', justifyContent: 'center' },
    swipeInner: { alignItems: 'center', gap: 4, paddingHorizontal: 8 },
    swipeText: { color: c.onPrimary, fontSize: 12, fontWeight: '700', textAlign: 'center' },
  });

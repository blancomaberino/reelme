import { Ionicons } from '@expo/vector-icons';
import { FlashList } from '@shopify/flash-list';
import { router } from 'expo-router';
import { useMemo, useState } from 'react';
import { ActivityIndicator, Pressable, StyleSheet, Text, TextInput, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { useDeviceLocation } from '@/api/hooks/useDeviceLocation';
import { useTagCatalog } from '@/api/hooks/useTags';
import { DEFAULT_ZONE_M, MIN_DISH_QUERY, useTonight, type ZoneM, ZONES_M } from '@/api/hooks/useTonight';
import type { PlaceSummary } from '@/api/places';
import { Button } from '@/components/button';
import { MyCardsPill } from '@/components/filters/my-cards-pill';
import { OptionPill } from '@/components/filters/option-pill';
import { Chip } from '@/components/place/chip';
import { NearbyPlaceCard } from '@/components/place/nearby-place-card';
import { type MessageKey, useT } from '@/i18n';
import { useDebounced } from '@/lib/use-debounced';
import { useFormat } from '@/lib/use-format';
import {
  openLocationSettings,
  presentRefusal,
  type RefusalPresentation,
  type RefusalReason,
} from '@/lib/location';
import { useSettingsStore } from '@/stores/settings';
import { type Palette, useColors } from '@/theme/colors';
import { radius, space, type } from '@/theme/tokens';

/** How many dish suggestions fit above the fold without becoming a wall. */
const DISH_SUGGESTIONS = 8;

/**
 * This screen's words for each refusal tone. A table, not a ternary chain: `tsc`
 * then requires a line here when a tone is added, where the chain's final `else`
 * would have quietly rendered "turn on location" at whoever forgot. The offers
 * browse keeps its own copy of this map because its wording differs, but the
 * DECISION behind it is shared — {@link presentRefusal}.
 */
const REFUSAL_COPY = {
  noFix: 'tonight.noFix',
  imprecise: 'tonight.imprecise',
  needsPermission: 'tonight.needsLocation',
} as const satisfies Record<RefusalPresentation['tone'], MessageKey>;

/**
 * Tonight (T-158) — the surface that answers "where do I eat, here, now".
 *
 * The screen is one question with three dials: how far I will go, what I feel
 * like eating, and whether it has to be open right now. So the layout says the
 * ANSWER first — "8 places open within 2 km", in the serif, directly under the
 * title — and puts the dials beneath it. That line is the only bold thing here;
 * it changes as you tap, which is what makes the controls legible without a
 * label above each one.
 *
 * Sibling-first throughout: the rows are {@link NearbyPlaceCard} (the list twin
 * of a map pin, plus how far it is and until when it is open),
 * the pills are {@link Chip}, the position is {@link locateUser}, on the same
 * query key the map and the offers browse use, so arriving from either costs no
 * second prompt. Nothing here is a
 * second implementation of something the app already has.
 *
 * The refusal is rendered here rather than through the map's
 * `LocationBlockedHint` banner: that banner sits OVER a map which still draws
 * something useful behind it, whereas this screen has nothing to show without a
 * fix — so the refusal is the whole body, and one state carries one action
 * instead of a banner and a body both offering "Open Settings".
 *
 * Location is REQUIRED rather than a nice-to-have: "near you" without a fix is
 * either an empty screen or a list from a city you are not in, and the second is
 * worse than the first.
 */
export default function TonightScreen() {
  const c = useColors();
  const t = useT();
  const fmt = useFormat();
  const styles = useMemo(() => makeStyles(c), [c]);

  const [zone, setZone] = useState<ZoneM>(DEFAULT_ZONE_M);
  const [openNow, setOpenNow] = useState(true);
  const [dish, setDish] = useState('');
  const [withMyCards, setWithMyCards] = useState(false);
  const myCards = useSettingsStore((s) => s.myCards);
  // Taking the last card off turns this off, rather than leaving it to come back
  // with the next one. The map does the same.
  if (withMyCards && myCards.length === 0) setWithMyCards(false);
  const byCard = withMyCards && myCards.length > 0;
  // Debounced so typing "milanesa" is one request at the end, not eight.
  const debouncedDish = useDebounced(dish, 300);

  const { retry, at, blocked } = useDeviceLocation();

  const list = useTonight({ at, radiusM: zone, dish: debouncedDish, openNow, cards: byCard ? myCards : [] });
  // Each row keeps the age of the PAGE it came from: the query's own timestamp
  // moves every time another page loads, which would call the first page fresh.
  const places = useMemo<Row[]>(
    () => list.data?.pages.flatMap((p) => p.data.map((place) => ({ place, fetchedAt: p.fetchedAt }))) ?? [],
    [list.data],
  );

  // Dish suggestions come from the tag catalog the app already loads, filtered
  // to the dish vocabulary — so the chips are the shared, translatable facet
  // names, while the text field stays free over the verbatim menu corpus.
  const catalog = useTagCatalog();
  const suggestions = useMemo(
    () => (catalog.data ?? []).filter((tag) => tag.kind === 'dish').slice(0, DISH_SUGGESTIONS),
    [catalog.data],
  );

  // `places.length` is what has been PAGED IN, not a total — the pagination
  // envelope carries cursors and no count. Saying "20 places" and then watching
  // it become 40 as you scroll would make the one line that is supposed to
  // explain the dials change for a reason that has nothing to do with them, so
  // a set with more pages behind it is stated as unbounded.
  const answerKey = `tonight.answer.${openNow ? 'open' : 'any'}${list.hasNextPage ? 'More' : ''}` as const;
  // `blocked` first, for the same reason the body puts it first: `at` is null
  // for EVERY refusal, not only while we are still looking, so branching on it
  // alone had the header saying "Finding where you are" beside a body that had
  // already given up and was offering Settings. The screen must not claim to be
  // doing something it has stopped doing.
  const answer = blocked
    ? t('tonight.answer.noLocation')
    : !at
      ? t('tonight.answer.locating')
      : // `isPlaceholderData` as well as `isPending`, because of
        // `keepPreviousData`: the previous page stays on screen through a
        // refetch, which is what stops the list blinking on every dial tap — and
        // it means `places` still holds the OLD answer while `zone` already
        // holds the new one. Without this the header reads "12 places open
        // within 5 km" over the 2 km results for one round trip, and
        // `hasNextPage` is stale in the same way. The list may lag; the sentence
        // counting it may not.
        list.isPending || list.isPlaceholderData
        ? t('tonight.answer.looking')
        : t(answerKey, { count: places.length, km: zone / 1000 });

  // An empty answer hands back the dials that emptied it, each as one tap —
  // only those that are actually narrowing something.
  const widerZone = ZONES_M.find((m) => m > zone);
  const relax = [
    ...(widerZone
      ? [{ label: t('tonight.relax.zone', { km: widerZone / 1000 }), onPress: () => setZone(widerZone) }]
      : []),
    ...(openNow ? [{ label: t('tonight.relax.closed'), onPress: () => setOpenNow(false) }] : []),
    ...(byCard ? [{ label: t('tonight.relax.cards'), onPress: () => setWithMyCards(false) }] : []),
    // Shorter than this it was never sent, so taking it off changes nothing.
    ...(dish.trim().length >= MIN_DISH_QUERY ? [{ label: t('tonight.relax.dish', { dish: dish.trim() }), onPress: () => setDish('') }] : []),
  ];

  return (
    <SafeAreaView style={styles.safe} edges={['top']}>
      <View style={styles.header}>
        <Text style={styles.title}>{t('tonight.title')}</Text>
        <Text style={styles.answer} testID="tonight-answer">
          {answer}
        </Text>
      </View>

      <View style={styles.controls}>
        <View style={styles.pillRow}>
          <OptionPill
            label={t('tonight.openNow')}
            selected={openNow}
            onPress={() => setOpenNow((on) => !on)}
          />
          {ZONES_M.map((m) => (
            <OptionPill key={m} label={t('tonight.zone', { km: m / 1000 })} selected={zone === m} onPress={() => setZone(m)} />
          ))}
          <MyCardsPill selected={byCard} onChange={setWithMyCards} />
        </View>

        <View style={styles.inputWrap}>
          <Ionicons name="restaurant-outline" size={18} color={c.muted} />
          <TextInput
            style={styles.input}
            placeholder={t('tonight.dish.placeholder')}
            placeholderTextColor={c.placeholder}
            value={dish}
            onChangeText={setDish}
            autoCorrect={false}
            autoCapitalize="none"
            returnKeyType="search"
            accessibilityLabel={t('tonight.dish.label')}
            testID="tonight-dish"
          />
          {dish.length > 0 ? (
            <Pressable accessibilityLabel={t('search.clear')} onPress={() => setDish('')} hitSlop={8}>
              <Ionicons name="close-circle" size={18} color={c.placeholder} />
            </Pressable>
          ) : null}
        </View>

        {suggestions.length > 0 && dish.length === 0 ? (
          <View style={styles.suggestions}>
            {suggestions.map((tag) => (
              <Chip key={tag.id} label={tag.label ?? fmt.tag(tag.name)} onPress={() => setDish(tag.label ?? fmt.tag(tag.name))} />
            ))}
          </View>
        ) : null}
      </View>

      <TonightBody
        blocked={blocked}
        list={list}
        places={places}
        relax={relax}
        onRetryLocation={retry}
        onOpenSettings={() => void openLocationSettings()}
        styles={styles}
        c={c}
      />
    </SafeAreaView>
  );
}

/**
 * The four states this list can be in, kept apart on purpose: an EMPTY result
 * and a FAILED request are different facts and must not share a screen. "Nothing
 * is open within 1 km" invites you to widen the zone; "we couldn't reach the
 * server" invites you to retry. Collapsing them into one grey message is how a
 * person ends up widening a search that never ran.
 */
/**
 * Hoisted, not inline. The card is `memo`'d, and an arrow rebuilt on every
 * render defeats that — so each keystroke re-rendered every mounted card even
 * though the debounce correctly suppressed the request.
 */
const openPlace = (slug: string) => router.push({ pathname: '/place/[slug]', params: { slug } });

type Row = { place: PlaceSummary; fetchedAt: number };

const renderCard = ({ item }: { item: Row }) => (
  <NearbyPlaceCard place={item.place} fetchedAt={item.fetchedAt} onPress={openPlace} />
);

function TonightBody({
  blocked,
  list,
  places,
  relax,
  onRetryLocation,
  onOpenSettings,
  styles,
  c,
}: {
  blocked: RefusalReason | null;
  list: ReturnType<typeof useTonight>;
  places: Row[];
  /** Ways out of an empty answer, most useful first. */
  relax: { label: string; onPress: () => void }[];
  onRetryLocation: () => void;
  onOpenSettings: () => void;
  styles: Styles;
  c: Palette;
}) {
  const t = useT();

  if (blocked !== null) {
    // Why this decision lives in `lib/location` rather than here: see
    // {@link presentRefusal}. This screen supplies only its own copy.
    const { tone, openSettings } = presentRefusal(blocked);

    return (
      <View style={styles.state} testID="tonight-location">
        <Text style={styles.stateText}>
          {t(REFUSAL_COPY[tone])}
        </Text>
        <Button
          title={t(openSettings ? 'map.location.blocked.cta' : 'common.tryAgain')}
          variant="secondary"
          onPress={openSettings ? onOpenSettings : onRetryLocation}
        />
      </View>
    );
  }

  if (list.isError) {
    return (
      <View style={styles.state} testID="tonight-error">
        <Text style={styles.stateText}>{t('common.error.general')}</Text>
        <Button title={t('common.tryAgain')} variant="secondary" onPress={() => void list.refetch()} />
      </View>
    );
  }

  if (list.isPending) {
    return <ActivityIndicator style={styles.loading} color={c.primary} accessibilityLabel={t('common.loading')} />;
  }

  if (places.length === 0) {
    return (
      <View style={styles.state} testID="tonight-empty">
        <Text style={styles.stateText}>{t('tonight.empty')}</Text>
        {relax.map(({ label, onPress }, i) => (
          <Button key={label} title={label} variant={i === 0 ? 'primary' : 'secondary'} size="sm" onPress={onPress} />
        ))}
      </View>
    );
  }

  return (
    <FlashList
      data={places}
      keyExtractor={({ place }) => place.id}
      contentContainerStyle={styles.list}
      keyboardDismissMode="on-drag"
      keyboardShouldPersistTaps="handled"
      renderItem={renderCard}
      onEndReachedThreshold={0.5}
      onEndReached={() => {
        if (list.hasNextPage && !list.isFetchingNextPage) void list.fetchNextPage();
      }}
      ListFooterComponent={
        list.isFetchingNextPage ? <ActivityIndicator style={styles.loading} color={c.primary} /> : null
      }
    />
  );
}

type Styles = ReturnType<typeof makeStyles>;

const makeStyles = (c: Palette) =>
  StyleSheet.create({
    safe: { flex: 1, backgroundColor: c.background },
    header: { paddingHorizontal: space.md, paddingTop: space.xs },
    title: { ...type.display, color: c.text },
    // The answer, not a subtitle: it states what the dials below currently ask
    // for, and it is the thing that visibly changes when one of them is tapped.
    answer: { ...type.body, color: c.muted, marginTop: space.xxs },
    controls: { paddingHorizontal: space.md, paddingTop: space.sm, gap: space.xs },
    pillRow: { flexDirection: 'row', gap: space.xs, flexWrap: 'wrap' },
    inputWrap: {
      flexDirection: 'row',
      alignItems: 'center',
      gap: space.xs,
      backgroundColor: c.surface,
      borderColor: c.border,
      borderWidth: StyleSheet.hairlineWidth,
      borderRadius: radius.sm,
      paddingHorizontal: space.sm,
      paddingVertical: space.xs,
    },
    input: { flex: 1, ...type.body, color: c.text,
      // Zero, to strip TextInput's Android inner padding. Not a token: the lint
      // rule bans raw numbers to stop the 3/5/7/9/13 drift it names, and zero is
      // not in that class — so the exemption belongs in the rule, not as a step
      // on a scale of gaps where `gap: space.none` would mean nothing.
      padding: 0 },
    suggestions: { flexDirection: 'row', gap: space.xs, flexWrap: 'wrap' },
    list: { paddingHorizontal: space.md, paddingTop: space.sm, paddingBottom: space.xl },
    state: { alignItems: 'center', gap: space.sm, paddingHorizontal: space.xl, paddingTop: space.xxl },
    stateText: { ...type.body, color: c.muted, textAlign: 'center' },
    loading: { marginTop: space.lg },
  });

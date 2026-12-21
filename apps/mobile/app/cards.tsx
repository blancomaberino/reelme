import { Ionicons } from '@expo/vector-icons';
import { Stack, router } from 'expo-router';
import { useMemo } from 'react';
import { ActivityIndicator, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { usePaymentCards } from '@/api/hooks/usePaymentCards';
import { Button } from '@/components/button';
import { ScreenHeader } from '@/components/screen-header';
import { useT } from '@/i18n';
import { sameCard } from '@/lib/my-cards';
import { useMapStore } from '@/stores/map';
import { useSessionStore } from '@/stores/session';
import { useSettingsStore } from '@/stores/settings';
import { type Palette, useColors } from '@/theme/colors';
import { radius, space, type } from '@/theme/tokens';

/**
 * "Mis tarjetas": the cards this person pays with, so their discounts come first
 * on each place and in the map's filters. No account needed; with one, they are saved in it.
 */
export default function MyCardsScreen() {
  const c = useColors();
  const t = useT();
  const styles = useMemo(() => makeStyles(c), [c]);
  const myCards = useSettingsStore((s) => s.myCards);
  const toggleMyCard = useSettingsStore((s) => s.toggleMyCard);
  const authed = useSessionStore((s) => s.status === 'authed');
  const { data: cards, isError, isFetching, isPaused, refetch } = usePaymentCards();

  // A chosen card stays listed when no place carries it today, or nobody could
  // take it off again.
  const rows = useMemo(() => {
    const listed = cards ?? [];
    const gone = myCards.filter((mine) => !listed.some((card) => sameCard(card.card, mine)));
    return [...listed, ...gone.map((card) => ({ card, count: 0 }))];
  }, [cards, myCards]);

  return (
    <SafeAreaView style={styles.safe} edges={['top']}>
      <Stack.Screen options={{ headerShown: false }} />
      <ScreenHeader
        title={t('cards.title')}
        onBack={() => (router.canGoBack() ? router.back() : router.replace('/profile'))}
      />
      <ScrollView contentContainerStyle={styles.scroll}>
        <Text style={styles.subtitle}>{`${t('cards.subtitle')} ${t(authed ? 'cards.savedInAccount' : 'cards.savedOnPhone')}`}</Text>

        {cards === undefined && isPaused ? (
          // Parked until there is a connection; it asks by itself then.
          <Text style={[styles.noticeText, styles.notice]} testID="cards-offline">
            {t('common.error.offline')}
          </Text>
        ) : cards === undefined && isError ? (
          <View style={styles.notice} testID="cards-error">
            <Text style={styles.noticeText}>{t('cards.error')}</Text>
            <Button title={t('common.tryAgain')} variant="secondary" onPress={() => void refetch()} loading={isFetching} />
          </View>
        ) : cards === undefined ? (
          <ActivityIndicator color={c.primary} style={styles.spinner} testID="cards-loading" />
        ) : null}

        {cards !== undefined && rows.length === 0 ? (
          <Text style={[styles.noticeText, styles.notice]} testID="cards-empty">
            {t('cards.empty')}
          </Text>
        ) : null}

        {rows.length > 0 ? (
          <View style={styles.group}>
            {rows.map((card) => {
              const places = card.count > 0 ? t('cards.places', { count: card.count }) : null;
              const checked = myCards.some((mine) => sameCard(mine, card.card));
              return (
                <Pressable
                  key={card.card}
                  accessibilityRole="checkbox"
                  accessibilityState={{ checked }}
                  accessibilityLabel={places ? `${card.card}, ${places}` : card.card}
                  onPress={() => toggleMyCard(card.card)}
                  style={({ pressed }) => [styles.row, pressed && styles.pressed]}
                  testID={`card-${card.card}`}
                >
                  <View style={styles.text}>
                    <Text style={styles.card}>{card.card}</Text>
                    {places ? <Text style={styles.count}>{places}</Text> : null}
                  </View>
                  <Ionicons
                    name={checked ? 'checkmark-circle' : 'ellipse-outline'}
                    size={24}
                    color={checked ? c.primary : c.muted}
                  />
                </Pressable>
              );
            })}
          </View>
        ) : null}

        {myCards.length > 0 ? (
          <Button
            // An account's map is its own places, not all the ones counted above.
            title={t(authed ? 'cards.showOnMyMap' : 'cards.showOnMap')}
            icon="map-outline"
            onPress={() => {
              const map = useMapStore.getState();
              // Whatever narrowed the map before would hide some of what this promises.
              map.clearFilters();
              map.setWithMyCards(true);
              router.dismissTo('/(main)/map');
            }}
            testID="cards-show-on-map"
          />
        ) : null}
      </ScrollView>
    </SafeAreaView>
  );
}

const makeStyles = (c: Palette) =>
  StyleSheet.create({
    safe: { flex: 1, backgroundColor: c.background },
    scroll: { padding: space.lg, paddingBottom: space.xxl, gap: space.md },
    subtitle: { ...type.body, color: c.muted, lineHeight: 21 },
    spinner: { marginTop: space.xl },
    notice: { marginTop: space.lg, gap: space.md },
    noticeText: { ...type.body, color: c.muted, textAlign: 'center' },
    group: {
      borderRadius: radius.lg,
      borderWidth: StyleSheet.hairlineWidth,
      borderColor: c.border,
      backgroundColor: c.surface,
      overflow: 'hidden',
    },
    row: {
      flexDirection: 'row',
      alignItems: 'center',
      gap: space.sm,
      paddingHorizontal: space.md,
      paddingVertical: space.sm,
      borderBottomWidth: StyleSheet.hairlineWidth,
      borderBottomColor: c.border,
    },
    text: { flex: 1, gap: space.xxs },
    card: { ...type.bodyLg, color: c.text },
    count: { ...type.bodySm, color: c.muted },
    pressed: { opacity: 0.6 },
  });

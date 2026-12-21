import { Ionicons } from '@expo/vector-icons';
import { router } from 'expo-router';
import { useMemo } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';

import { useMyPlaces } from '@/api/hooks/useMyPlaces';
import { Button } from '@/components/button';
import { useT } from '@/i18n';
import { type Palette, useColors } from '@/theme/colors';
import { radius, space, type } from '@/theme/tokens';

/**
 * Says why the personal map shows no pins. Mounted only when the viewport came
 * back empty, because "nothing here" has two causes with different answers:
 *
 *  - the collection is empty → explain the app's one move, and offer it;
 *  - the places are somewhere else → say so, and link to the list.
 *
 * The collection is asked through the same query (and cache entry) as "Mis
 * lugares", so the two screens cannot disagree about whether it is empty.
 * Nothing renders until that answer is in: telling someone with 40 places that
 * their map is empty, even for a second, is worse than silence.
 */
export function EmptyMapHint({ onAdd }: { onAdd: () => void }) {
  const c = useColors();
  const t = useT();
  const styles = useMemo(() => makeStyles(c), [c]);
  const { data } = useMyPlaces({ sort: 'recent' });

  if (!data) return null;

  if (data.pages.some((page) => page.data.length > 0)) {
    return (
      <EmptyMapChip
        text={t('map.empty.elsewhere')}
        action={t('map.empty.elsewhereCta')}
        onPress={() => router.push('/(main)/places')}
        testID="map-empty-elsewhere"
      />
    );
  }

  return (
    <View style={styles.card} testID="map-empty">
      <Ionicons name="film-outline" size={28} color={c.primary} />
      <Text style={styles.title}>{t('map.empty.title')}</Text>
      <Text style={styles.body}>{t('map.empty.body')}</Text>
      <Button title={t('map.empty.cta')} icon="add" onPress={onAdd} testID="map-empty-add" />
    </View>
  );
}

/** One line over an empty map: why it is empty, and the one thing to do about it. */
export function EmptyMapChip({
  text,
  action,
  onPress,
  testID,
}: {
  text: string;
  action: string;
  onPress: () => void;
  testID: string;
}) {
  const c = useColors();
  const styles = useMemo(() => makeStyles(c), [c]);

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={`${text} — ${action}`}
      onPress={onPress}
      style={styles.chip}
      testID={testID}
    >
      <Text style={styles.chipText}>{text}</Text>
      <Text style={styles.chipAction}>{action}</Text>
    </Pressable>
  );
}

const makeStyles = (c: Palette) =>
  StyleSheet.create({
    card: {
      gap: space.xs,
      marginTop: space.xs,
      marginHorizontal: space.md,
      padding: space.md,
      borderRadius: radius.lg,
      backgroundColor: c.surface,
      borderWidth: StyleSheet.hairlineWidth,
      borderColor: c.border,
    },
    title: { ...type.title, color: c.text },
    body: { ...type.body, color: c.ink2 },
    chip: {
      flexDirection: 'row',
      flexWrap: 'wrap',
      alignContent: 'center',
      alignItems: 'center',
      alignSelf: 'center',
      columnGap: space.xs,
      minHeight: 44,
      marginTop: space.xs,
      marginHorizontal: space.md,
      paddingHorizontal: space.md,
      paddingVertical: space.xs,
      borderRadius: radius.lg,
      backgroundColor: c.text,
    },
    chipText: { ...type.bodySm, flexShrink: 1, color: c.background },
    chipAction: { ...type.bodySm, fontWeight: '700', color: c.background, textDecorationLine: 'underline' },
  });

import { Ionicons } from '@expo/vector-icons';
import { router } from 'expo-router';
import { useMemo, useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';

import type { Discount } from '@/api/places';
import { useT } from '@/i18n';
import { splitByMyCards } from '@/lib/my-cards';
import { useSettingsStore } from '@/stores/settings';
import { type Palette, useColors } from '@/theme/colors';
import { radius, space, type } from '@/theme/tokens';

/** About three lines on a phone; the bank's own words can run to ten. */
const LONG_TERMS = 140;

/**
 * A place's card discounts, the ones for the person's own cards first.
 *
 * The percent leads each row because it is what people compare; the terms sit
 * under the card's name, since they say which of that bank's cards get it.
 */
export function DiscountList({ discounts }: { discounts: Discount[] }) {
  const c = useColors();
  const t = useT();
  const styles = useMemo(() => makeStyles(c), [c]);
  const myCards = useSettingsStore((s) => s.myCards);
  const { mine, others } = useMemo(() => splitByMyCards(discounts, myCards), [discounts, myCards]);

  if (discounts.length === 0) return null;

  return (
    <View style={styles.block} testID="place-discounts">
      <Text accessibilityRole="header" style={styles.heading}>
        {t('place.discounts')}
      </Text>
      {mine.length > 0 ? (
        <>
          <Text style={styles.group}>{t('place.discounts.mine')}</Text>
          {mine.map((d) => <DiscountRow key={`${d.card}-${d.terms}`} discount={d} isMine />)}
        </>
      ) : null}
      {mine.length > 0 && others.length > 0 ? <Text style={styles.group}>{t('place.discounts.others')}</Text> : null}
      {others.map((d) => <DiscountRow key={`${d.card}-${d.terms}`} discount={d} isMine={false} />)}
      <Pressable
        accessibilityRole="button"
        onPress={() => router.push('/cards')}
        hitSlop={8}
        style={({ pressed }) => [styles.link, pressed && styles.pressed]}
        testID="discounts-my-cards"
      >
        <Ionicons name="card-outline" size={17} color={c.secondary} />
        <Text style={styles.linkText}>{t(myCards.length > 0 ? 'place.discounts.edit' : 'place.discounts.choose')}</Text>
      </Pressable>
    </View>
  );
}

function DiscountRow({ discount: d, isMine }: { discount: Discount; isMine: boolean }) {
  const c = useColors();
  const t = useT();
  const styles = useMemo(() => makeStyles(c), [c]);
  const [open, setOpen] = useState(false);
  const long = d.terms.length > LONG_TERMS;
  const upTo = d.up_to ? `${t('place.discounts.upTo')} ` : '';
  const rate = d.percent !== null ? `, ${upTo}${d.percent}%` : '';

  return (
    // One stop for a screen reader, with the whole text whether or not it is cut here.
    <Pressable
      accessible
      accessibilityRole={long ? 'button' : undefined}
      accessibilityState={long ? { expanded: open } : undefined}
      accessibilityLabel={`${d.card}${rate}. ${d.terms}`}
      // Not `disabled`: a screen reader would call a short discount unavailable.
      onPress={long ? () => setOpen((was) => !was) : undefined}
      style={[styles.row, isMine && styles.rowMine]}
      testID={isMine ? 'discount-mine' : 'discount-other'}
    >
      {d.percent !== null ? (
        <View style={styles.rate}>
          {d.up_to ? <Text style={styles.upTo}>{t('place.discounts.upTo')}</Text> : null}
          <Text style={styles.percent}>{d.percent}%</Text>
        </View>
      ) : null}
      <View style={styles.text}>
        <Text style={styles.card}>{d.card}</Text>
        <Text style={styles.terms} numberOfLines={long && !open ? 3 : undefined}>
          {d.terms}
        </Text>
        {long ? <Text style={styles.more}>{t(open ? 'place.discounts.less' : 'place.discounts.more')}</Text> : null}
      </View>
    </Pressable>
  );
}

const makeStyles = (c: Palette) =>
  StyleSheet.create({
    block: { gap: space.xs },
    heading: { ...type.title, color: c.text },
    group: { ...type.bodySm, color: c.muted, marginTop: space.xxs },
    row: {
      flexDirection: 'row',
      gap: space.sm,
      padding: space.sm,
      borderRadius: radius.md,
      borderWidth: StyleSheet.hairlineWidth,
      borderColor: c.border,
      backgroundColor: c.surface,
    },
    rowMine: { backgroundColor: c.secondarySoft, borderColor: c.secondary },
    rate: { minWidth: 52 },
    upTo: { ...type.caption, color: c.ink2 },
    percent: { ...type.display, color: c.secondary },
    text: { flex: 1, gap: space.xxs },
    card: { ...type.bodyLg, color: c.text },
    terms: { ...type.bodySm, color: c.ink2, lineHeight: 18 },
    more: { ...type.bodySm, color: c.secondary, fontWeight: '600' },
    link: { flexDirection: 'row', alignItems: 'center', gap: space.xs, paddingVertical: space.xs },
    linkText: { ...type.body, color: c.secondary, fontWeight: '600', flexShrink: 1 },
    pressed: { opacity: 0.6 },
  });

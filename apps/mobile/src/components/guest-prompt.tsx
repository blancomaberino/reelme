import { Ionicons } from '@expo/vector-icons';
import { router } from 'expo-router';
import { useMemo } from 'react';
import { StyleSheet, Text, View } from 'react-native';

import { Button } from '@/components/button';
import { useT } from '@/i18n';
import { type Palette, useColors } from '@/theme/colors';
import { space, type } from '@/theme/tokens';

type Props = {
  icon: keyof typeof Ionicons.glyphMap;
  title: string;
  body: string;
};

/** What a tab that needs an account shows someone who is browsing without one. */
export function GuestPrompt({ icon, title, body }: Props) {
  const c = useColors();
  const t = useT();
  const styles = useMemo(() => makeStyles(c), [c]);

  return (
    <View style={styles.wrap} testID="guest-prompt">
      <Ionicons name={icon} size={40} color={c.muted} />
      <Text style={styles.title}>{title}</Text>
      <Text style={styles.body}>{body}</Text>
      <Button title={t('auth.welcome.createAccount')} onPress={() => router.push('/(auth)/register')} />
      <Button title={t('auth.welcome.login')} variant="ghost" onPress={() => router.push('/(auth)/login')} />
    </View>
  );
}

const makeStyles = (c: Palette) =>
  StyleSheet.create({
    wrap: { alignItems: 'center', gap: space.sm, paddingTop: space.xxl, paddingHorizontal: space.xl },
    title: { ...type.title, color: c.text, textAlign: 'center' },
    body: { ...type.body, color: c.muted, textAlign: 'center' },
  });

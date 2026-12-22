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
  /** Before either button opens its screen: what to come back to afterwards. */
  onProceed?: () => void;
};

/** What a tab that needs an account shows someone who is browsing without one. */
export function GuestPrompt({ icon, title, body, onProceed }: Props) {
  const c = useColors();
  const t = useT();
  const styles = useMemo(() => makeStyles(c), [c]);
  const go = (href: '/(auth)/register' | '/(auth)/login') => () => {
    onProceed?.();
    router.push(href);
  };

  return (
    <View style={styles.wrap} testID="guest-prompt">
      <Ionicons name={icon} size={40} color={c.muted} />
      <Text style={styles.title}>{title}</Text>
      <Text style={styles.body}>{body}</Text>
      <Button title={t('auth.welcome.createAccount')} onPress={go('/(auth)/register')} />
      <Button title={t('auth.welcome.login')} variant="ghost" onPress={go('/(auth)/login')} />
    </View>
  );
}

const makeStyles = (c: Palette) =>
  StyleSheet.create({
    wrap: { alignItems: 'center', gap: space.sm, paddingTop: space.xxl, paddingHorizontal: space.xl },
    title: { ...type.title, color: c.text, textAlign: 'center' },
    body: { ...type.body, color: c.muted, textAlign: 'center' },
  });

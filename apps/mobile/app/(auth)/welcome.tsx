import { Link, router } from 'expo-router';
import { useMemo } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { Button } from '@/components/button';
import { useT } from '@/i18n';
import { type Palette, useColors } from '@/theme/colors';

export default function WelcomeScreen() {
  const c = useColors();
  const t = useT();
  const styles = useMemo(() => makeStyles(c), [c]);

  return (
    <SafeAreaView style={styles.safe}>
      <View style={styles.hero}>
        <View style={styles.logoMark}>
          <Text style={styles.logoGlyph}>📍</Text>
        </View>
        <Text style={styles.logo}>Reelmap</Text>
        <Text style={styles.tagline}>{t('auth.welcome.tagline')}</Text>
      </View>
      <View style={styles.actions}>
        <Link href="/(auth)/register" asChild>
          <Button title={t('auth.welcome.createAccount')} />
        </Link>
        <Link href="/(auth)/login" asChild>
          <Button title={t('auth.welcome.login')} variant="secondary" />
        </Link>
        {/* Everything on the public map works without an account; the app asks
            for one when you add or save, not before you have seen it. */}
        <Button
          title={t('auth.welcome.explore')}
          variant="ghost"
          onPress={() => router.replace('/(main)/map')}
          testID="welcome-explore"
        />
        <Text style={styles.legal}>{t('auth.welcome.legal')}</Text>
      </View>
    </SafeAreaView>
  );
}

const makeStyles = (c: Palette) =>
  StyleSheet.create({
    safe: { flex: 1, padding: 24, justifyContent: 'space-between', backgroundColor: c.background },
    hero: { flex: 1, justifyContent: 'center', gap: 16 },
    logoMark: {
      width: 72,
      height: 72,
      borderRadius: 20,
      backgroundColor: c.primarySoft,
      alignItems: 'center',
      justifyContent: 'center',
    },
    logoGlyph: { fontSize: 38 },
    logo: { fontSize: 44, fontWeight: '800', letterSpacing: -1, color: c.primary },
    tagline: { fontSize: 18, lineHeight: 26, color: c.text },
    actions: { gap: 12 },
    legal: { fontSize: 12, lineHeight: 18, textAlign: 'center', color: c.muted, marginTop: 4 },
  });

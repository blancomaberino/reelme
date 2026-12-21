import { Ionicons } from '@expo/vector-icons';
import { router } from 'expo-router';
import { type ReactNode, useMemo } from 'react';
import { KeyboardAvoidingView, Platform, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { useT } from '@/i18n';
import { type Palette, useColors } from '@/theme/colors';

/** Shared scaffold for the login/register forms: safe area + keyboard avoidance + heading. */
export function AuthScreenLayout({
  title,
  subtitle,
  children,
}: {
  title: string;
  subtitle?: string;
  children: ReactNode;
}) {
  const c = useColors();
  const t = useT();
  const styles = useMemo(() => makeStyles(c), [c]);

  return (
    <SafeAreaView style={styles.safe}>
      {/* A guest who opened this over a place has to be able to go back to it. */}
      {router.canGoBack() ? (
        <Pressable
          accessibilityRole="button"
          accessibilityLabel={t('common.back')}
          onPress={() => router.back()}
          hitSlop={12}
          style={styles.back}
          testID="auth-back"
        >
          <Ionicons name="chevron-back" size={26} color={c.text} />
        </Pressable>
      ) : (
        // Sent here because a session ended: the map does not need one.
        <Pressable accessibilityRole="button" onPress={() => router.replace('/(main)/map')} hitSlop={12} style={styles.explore} testID="auth-explore">
          <Text style={styles.exploreText}>{t('auth.welcome.explore')}</Text>
        </Pressable>
      )}
      <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} style={styles.flex}>
        <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
          <View style={styles.heading}>
            <Text style={styles.title}>{title}</Text>
            {subtitle ? <Text style={styles.subtitle}>{subtitle}</Text> : null}
          </View>
          {children}
        </ScrollView>
      </KeyboardAvoidingView>
    </SafeAreaView>
  );
}

const makeStyles = (c: Palette) =>
  StyleSheet.create({
    safe: { flex: 1, backgroundColor: c.background },
    flex: { flex: 1 },
    back: { alignSelf: 'flex-start', paddingHorizontal: 12, paddingVertical: 8 },
    explore: { alignSelf: 'flex-end', paddingHorizontal: 16, paddingVertical: 12 },
    exploreText: { fontSize: 15, fontWeight: '600', color: c.primary },
    content: { padding: 24, gap: 16, flexGrow: 1, justifyContent: 'center' },
    heading: { gap: 6, marginBottom: 8 },
    title: { fontSize: 30, fontWeight: '700', letterSpacing: -0.4, color: c.text },
    subtitle: { fontSize: 15, lineHeight: 22, color: c.muted },
  });

/** Shared error/footer styling for the login and register forms. */
export function useAuthFormStyles() {
  const c = useColors();
  return useMemo(
    () =>
      StyleSheet.create({
        general: { color: c.danger, fontSize: 14 },
        footer: { flexDirection: 'row', justifyContent: 'center', marginTop: 8 },
        muted: { color: c.muted },
        link: { color: c.primary, fontWeight: '600' },
        banner: { backgroundColor: c.primarySoft, borderRadius: 12, padding: 12 },
        // Consent line under the register button (T-054): smaller and centred,
        // so it reads as a disclosure attached to the action rather than
        // another form field competing for attention.
        consent: { color: c.muted, fontSize: 13, lineHeight: 18, textAlign: 'center', marginTop: 4 },
        bannerText: { color: c.primary, fontSize: 14, fontWeight: '600', textAlign: 'center' },
      }),
    [c],
  );
}

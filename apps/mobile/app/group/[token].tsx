import { Ionicons } from '@expo/vector-icons';
import { Stack, router, useLocalSearchParams } from 'expo-router';
import { useEffect, useMemo } from 'react';
import { ActivityIndicator, Alert, ScrollView, StyleSheet, Text, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { useAcceptInvite, useGroupInvite } from '@/api/hooks/useGroups';
import { ValidationError } from '@/api/types';
import { Button } from '@/components/button';
import { GuestPrompt } from '@/components/guest-prompt';
import { ScreenHeader } from '@/components/screen-header';
import { useT } from '@/i18n';
import { loadFailure } from '@/lib/load-failure';
import { useSessionStore } from '@/stores/session';
import { useUiStore } from '@/stores/ui';
import { type Palette, useColors } from '@/theme/colors';
import { space, type } from '@/theme/tokens';

/**
 * A group invite, from `reelmap://group/{token}`. Joining shows the person's name
 * to everyone in the group, private profile or not, so the screen says so and
 * waits for the tap: opening a link never joins anything by itself.
 */
export default function GroupInviteScreen() {
  const { token = '' } = useLocalSearchParams<{ token: string }>();
  const c = useColors();
  const t = useT();
  const styles = useMemo(() => makeStyles(c), [c]);
  const status = useSessionStore((s) => s.status);
  const invite = useGroupInvite(token, status === 'authed');
  const accept = useAcceptInvite();

  // Held from the tap that goes to sign in, so that it comes back here, until
  // `postAuthRoute` uses it, the session ends or this screen closes. Never just for
  // being shown: the next person to sign in would land on somebody else's invite.
  const holdInvite = () => useUiStore.getState().setPendingGroupInvite(token || null);
  useEffect(
    () => () => {
      const { pendingGroupInvite, setPendingGroupInvite } = useUiStore.getState();
      if (pendingGroupInvite === token) setPendingGroupInvite(null);
    },
    [token],
  );

  const open = (id: string, name: string) => router.replace({ pathname: '/lists/[id]', params: { id, name } });

  const join = () =>
    accept.mutate(token, {
      onSuccess: (group) => open(group.id, group.name),
      onError: (error) => {
        // One that stopped working is said on the screen, below.
        if (loadFailure(error, false) !== 'notFound') Alert.alert(t(error instanceof ValidationError ? 'groupInvite.full' : 'groupInvite.joinError'));
      },
    });

  const { data, error, isError, isPaused } = invite;

  const body = () => {
    if (status === 'guest') {
      return (
        <GuestPrompt
          icon="people-outline"
          title={t('groupInvite.guest.title')}
          body={t('groupInvite.guest.body')}
          onProceed={holdInvite}
        />
      );
    }
    // A dead invite hides the answer we had; a dropped connection does not.
    const failed = isError || isPaused;
    const refused = accept.isError && accept.variables === token && loadFailure(accept.error, false) === 'notFound';
    const gone = refused || (failed && loadFailure(error, isPaused) === 'notFound');
    if (gone || (failed && !data)) {
      return (
        <View style={styles.center}>
          <Ionicons name={gone ? 'link-outline' : 'cloud-offline-outline'} size={40} color={c.muted} />
          {gone ? <Text style={styles.title} accessibilityRole="header">{t('groupInvite.gone.title')}</Text> : null}
          <Text style={styles.text}>{t(gone ? 'groupInvite.gone.body' : 'lists.loadError')}</Text>
          {gone ? null : (
            <Button title={t('common.tryAgain')} variant="secondary" onPress={() => void invite.refetch()} />
          )}
        </View>
      );
    }
    if (!data) return <ActivityIndicator color={c.primary} style={styles.loading} />;

    const joinedId = data.list_id;
    return (
      <View style={styles.center}>
        <Ionicons name="people" size={48} color={c.primary} />
        {joinedId ? null : (
          <Text style={styles.text}>{t('groupInvite.invitedBy', { username: data.owner_username })}</Text>
        )}
        <Text style={styles.name} accessibilityRole="header">{data.name}</Text>
        <Text style={styles.text}>
          {`${t('groups.peopleCount', { count: data.members_count })} · ${t('lists.itemsCount', { count: data.items_count })}`}
        </Text>
        {joinedId ? (
          <Button title={t('groupInvite.open')} onPress={() => open(joinedId, data.name)} />
        ) : (
          <>
            <Button title={t('groupInvite.join')} onPress={join} loading={accept.isPending} />
            <Text style={styles.small}>{t('groupInvite.privacy')}</Text>
          </>
        )}
      </View>
    );
  };

  return (
    <SafeAreaView style={styles.safe} edges={['top', 'bottom']}>
      <Stack.Screen options={{ headerShown: false }} />
      <ScreenHeader title={t('groupInvite.header')} />
      <ScrollView>{body()}</ScrollView>
    </SafeAreaView>
  );
}

const makeStyles = (c: Palette) =>
  StyleSheet.create({
    safe: { flex: 1, backgroundColor: c.background },
    loading: { paddingVertical: space.xxl },
    center: { alignItems: 'center', gap: space.sm, paddingTop: space.xxl, paddingHorizontal: space.xl },
    title: { ...type.title, color: c.text, textAlign: 'center' },
    name: { ...type.hero, color: c.text, textAlign: 'center' },
    text: { ...type.body, color: c.muted, textAlign: 'center' },
    small: { ...type.bodySm, color: c.muted, textAlign: 'center' },
  });

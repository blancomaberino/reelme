import { Ionicons } from '@expo/vector-icons';
import { type Href, router } from 'expo-router';
import { type ComponentProps, useMemo } from 'react';
import { Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { useLogout } from '@/api/hooks/useAuth';
import { useProfile } from '@/api/hooks/useProfile';
import { Button } from '@/components/button';
import { GuestPrompt } from '@/components/guest-prompt';
import { ProfileCounters } from '@/components/profile/profile-counters';
import { VerifyEmailBanner } from '@/components/verify-email-banner';
import { useT } from '@/i18n';
import { useUnreadCount } from '@/api/hooks/useNotifications';
import { useSessionStore } from '@/stores/session';
import { type Palette, useColors } from '@/theme/colors';

/** Account rows mean nothing without an account — a guest gets the way in, and Settings. */
export default function ProfileScreen() {
  const authed = useSessionStore((s) => s.status === 'authed');
  return authed ? <AccountScreen /> : <GuestScreen />;
}

function GuestScreen() {
  const c = useColors();
  const t = useT();
  const styles = useMemo(() => makeStyles(c), [c]);

  return (
    <SafeAreaView style={styles.safe}>
      <ScrollView contentContainerStyle={styles.content}>
      <GuestPrompt icon="person-outline" title={t('profile.guest.title')} body={t('profile.guest.body')} />
      <View>
        <MyCardsRow />
        <SettingsRow />
      </View>
      </ScrollView>
    </SafeAreaView>
  );
}

type RowProps = {
  icon: ComponentProps<typeof Ionicons>['name'];
  label: string;
  href: Href;
  testID?: string;
};

function ProfileRow({ icon, label, href, testID }: RowProps) {
  const c = useColors();
  const styles = useMemo(() => makeStyles(c), [c]);
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={label}
      onPress={() => router.push(href)}
      style={({ pressed }) => [styles.settingsRow, pressed && styles.pressed]}
      testID={testID}
    >
      <Ionicons name={icon} size={20} color={c.text} />
      <Text style={styles.settingsLabel}>{label}</Text>
      <Ionicons name="chevron-forward" size={18} color={c.muted} />
    </Pressable>
  );
}

/** The rows that mean something with or without an account. */
function MyCardsRow() {
  const t = useT();
  return <ProfileRow icon="card-outline" label={t('cards.title')} href="/cards" testID="profile-cards" />;
}

// The rows render before the counters resolve and reflow underneath a tap, so
// the Maestro flows wait for this id and for the screen to settle.
function SettingsRow() {
  const t = useT();
  return <ProfileRow icon="settings-outline" label={t('profile.settings')} href="/settings" testID="profile-settings" />;
}

function AccountScreen() {
  const c = useColors();
  const t = useT();
  const styles = useMemo(() => makeStyles(c), [c]);
  const user = useSessionStore((s) => s.user);
  const unread = useUnreadCount();
  const logout = useLogout();

  /*
   * The social counters come from the PUBLIC profile endpoint, not `/me`.
   *
   * 05 §3 sketched them as new fields on `GET /me`, but `UserResource` is
   * returned from six places (login, refresh, verify-email, analysis
   * preference, me, me/update) and a count that isn't eager-loaded at each of
   * them renders a confident `0` — a silently wrong number is worse than a
   * missing one. `GET /users/{username}` already computes exactly these three,
   * and a private profile 404s for everyone EXCEPT its owner, so this works
   * whether or not the account is public. Same numbers others see, one code
   * path, no new API surface. (Deviation recorded on T-039 in the plan.)
   */
  const { data: publicProfile } = useProfile(user?.username ?? null);

  function onLogout() {
    // The promise, not mutate's own onSuccess: that one is dropped when this screen
    // unmounts, and ending the session is what swaps it for the guest's.
    void logout.mutateAsync().then(() => router.replace('/(auth)/welcome'));
  }

  const initial = (user?.name ?? user?.username ?? '?').charAt(0).toUpperCase();

  return (
    <SafeAreaView style={styles.safe}>
      <ScrollView contentContainerStyle={styles.content}>
      <View style={styles.header}>
        <View style={styles.avatar}>
          <Text style={styles.avatarText}>{initial}</Text>
        </View>
        <Text style={styles.name}>{user?.name ?? t('profile.title')}</Text>
        {user ? <Text style={styles.username}>@{user.username}</Text> : null}
        <Pressable
          accessibilityRole="button"
          accessibilityLabel={
            unread > 0 ? `${t('notifications.title')} (${unread})` : t('notifications.title')
          }
          onPress={() => router.push('/notifications')}
          hitSlop={12}
          style={styles.bell}
          testID="notifications-bell"
        >
          <Ionicons name="notifications-outline" size={24} color={c.text} />
          {unread > 0 ? (
            <View style={styles.badge} testID="notifications-badge">
              {/* Capped: a three-digit badge stops being a number and starts
                  being noise, and it would blow the pill's width. */}
              <Text style={styles.badgeText}>{unread > 99 ? '99+' : unread}</Text>
            </View>
          ) : null}
        </Pressable>
      </View>
      {/* Rendered only once the numbers are in: a counter row that flashes 0 → 12
          reads as "you lost your followers" for the frame it is wrong. */}
      {user && publicProfile?.profile ? (
        <ProfileCounters username={user.username} counters={publicProfile.profile.counters} />
      ) : null}

      <View style={styles.body}>
        <VerifyEmailBanner />
        <ProfileRow icon="share-outline" label={t('profile.myShares')} href="/shares" />
        <ProfileRow icon="person-outline" label={t('profile.edit')} href="/profile/edit" />
        <ProfileRow icon="bookmark-outline" label={t('profile.lists')} href="/lists" />
        <ProfileRow icon="people-outline" label={t('profile.groups')} href="/groups" testID="profile-groups" />
        <MyCardsRow />
        {/* The restaurant surface (T-042) appears only once a place claim has
            been verified — `is_restaurant_owner` is set by that approval. A
            diner has nothing to manage, so the row would be a dead end. */}
        {user?.is_restaurant_owner ? (
          <ProfileRow icon="pricetag-outline" label={t('profile.restaurant')} href="/restaurant/offers" testID="profile-restaurant" />
        ) : null}
        {/* What people are proposing about your venues (T-083). Same gate as the
            offers row: without a verified claim there are no venues to have
            suggestions about, so the row would open an empty screen. */}
        {user?.is_restaurant_owner ? (
          <ProfileRow icon="create-outline" label={t('suggest.venue.title')} href="/restaurant/suggestions" testID="profile-suggestions" />
        ) : null}
        {/* The till (T-047). Same gate as the offers screen — an operator needs
            this in reach during service, not buried under offer management. */}
        {user?.is_restaurant_owner ? (
          <ProfileRow icon="qr-code-outline" label={t('profile.verifyCode')} href="/restaurant/verify" testID="profile-verify" />
        ) : null}
        <ProfileRow icon="person-add-outline" label={t('profile.invite')} href="/invite" />
        <SettingsRow />
      </View>
      <View style={styles.footer}>
        <Button title={t('profile.logout')} variant="secondary" onPress={onLogout} loading={logout.isPending} />
      </View>
      </ScrollView>
    </SafeAreaView>
  );
}

const makeStyles = (c: Palette) =>
  StyleSheet.create({
    safe: { flex: 1, backgroundColor: c.background },
    // Fills a tall phone, and scrolls on a short one instead of sliding under the button.
    content: { flexGrow: 1, padding: 24, justifyContent: 'space-between' },
    header: { marginTop: 24, gap: 6, alignItems: 'center' },
    avatar: {
      width: 80,
      height: 80,
      borderRadius: 40,
      backgroundColor: c.primarySoft,
      alignItems: 'center',
      justifyContent: 'center',
      marginBottom: 6,
    },
    avatarText: { fontSize: 32, fontWeight: '700', color: c.primary },
    name: { fontSize: 28, fontWeight: '700', color: c.text },
    bell: { position: 'absolute', right: 0, top: 0, padding: 4 },
    badge: {
      position: 'absolute',
      right: 0,
      top: 0,
      minWidth: 18,
      height: 18,
      paddingHorizontal: 4,
      borderRadius: 9,
      backgroundColor: c.primary,
      alignItems: 'center',
      justifyContent: 'center',
    },
    badgeText: { color: c.onPrimary, fontSize: 11, fontWeight: '800' },
    username: { fontSize: 16, color: c.muted },
    body: { flexGrow: 1, marginVertical: 24 },
    settingsRow: {
      flexDirection: 'row',
      alignItems: 'center',
      gap: 12,
      paddingVertical: 14,
      paddingHorizontal: 4,
      borderBottomWidth: StyleSheet.hairlineWidth,
      borderBottomColor: c.border,
    },
    settingsLabel: { flex: 1, fontSize: 16, color: c.text, fontWeight: '600' },
    pressed: { opacity: 0.6 },
    footer: { gap: 12 },
  });

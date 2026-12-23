import { Ionicons } from '@expo/vector-icons';
import { useMemo, useState } from 'react';
import { Alert, Pressable, ScrollView, Share, StyleSheet, Text, View } from 'react-native';

import { useInviteToken, useRemoveMember, useRevokeInvite } from '@/api/hooks/useGroups';
import type { GroupMember, PlaceListDetail } from '@/api/lists';
import { Button } from '@/components/button';
import { ReportSheet } from '@/components/report-sheet';
import { SheetShell } from '@/components/sheet-shell';
import { useT } from '@/i18n';
import { groupInviteDeepLink, groupInviteWebUrl } from '@/lib/directions';
import { useConfirmBlock } from '@/lib/use-confirm-block';
import { useSessionStore } from '@/stores/session';
import { type Palette, useColors } from '@/theme/colors';
import { radius, space, type } from '@/theme/tokens';

type Props = {
  group: PlaceListDetail;
  /** Leaving takes the viewer off the screen, so the screen does it. */
  onLeave: () => void;
};

const FACES = 3;

/** Who is in a group: a strip over its map, the full list one tap away, and Invite. */
export function GroupPeople({ group, onLeave }: Props) {
  const c = useColors();
  const t = useT();
  const styles = useMemo(() => makeStyles(c), [c]);
  const meId = useSessionStore((s) => s.user?.id);
  const [open, setOpen] = useState(false);
  const invite = useInviteToken();
  const revoke = useRevokeInvite();
  const removeMember = useRemoveMember();
  const { confirmBlock, isPending: blocking } = useConfirmBlock();
  const [reporting, setReporting] = useState<GroupMember | null>(null);

  const members = group.members ?? [];
  const owns = group.role === 'owner';
  const failed = () => Alert.alert(t('groups.actionError'));

  const onInvite = () =>
    invite.mutate(group.id, {
      onSuccess: (token) => {
        // In the message, not `url`: Android only ever shares the message.
        const link = groupInviteWebUrl(token) ?? groupInviteDeepLink(token);
        void Share.share({ message: `${t('groups.invite.message', { name: group.name })}\n${link}` });
      },
      onError: () => Alert.alert(t('groups.invite.error')),
    });

  const onRevoke = () =>
    Alert.alert(t('groups.revoke.title'), t('groups.revoke.message'), [
      { text: t('common.cancel'), style: 'cancel' },
      {
        text: t('groups.revoke.cta'),
        style: 'destructive',
        onPress: () =>
          revoke.mutate(group.id, { onSuccess: () => Alert.alert(t('groups.revoke.done')), onError: failed }),
      },
    ]);

  const onRemove = (member: GroupMember) =>
    Alert.alert(t('groups.remove.title', { username: member.username }), t('groups.remove.message'), [
      { text: t('common.cancel'), style: 'cancel' },
      {
        text: t('groups.remove.cta'),
        style: 'destructive',
        onPress: () => removeMember.mutate({ listId: group.id, userId: member.id }, { onError: failed }),
      },
    ]);

  // Here and not only on their profile: a private one does not open for the rest
  // of the group, who read what they write in it all the same.
  const onMore = (member: GroupMember) =>
    Alert.alert(`@${member.username}`, undefined, [
      { text: t('report.action'), onPress: () => setReporting(member) },
      { text: t('block.action'), style: 'destructive', onPress: () => confirmBlock(member.username) },
      { text: t('common.cancel'), style: 'cancel' },
    ]);

  return (
    <View style={styles.strip}>
      <Pressable
        accessibilityRole="button"
        accessibilityLabel={t('groups.peopleCount', { count: members.length })}
        accessibilityHint={t('groups.seePeople')}
        onPress={() => setOpen(true)}
        style={({ pressed }) => [styles.faces, pressed && styles.pressed]}
        testID="group-people"
      >
        {members.slice(0, FACES).map((m, i) => (
          <View key={m.id} style={i > 0 && styles.overlap}>
            <Face member={m} />
          </View>
        ))}
        <Text style={styles.count} numberOfLines={1}>
          {t('groups.peopleCount', { count: members.length })}
        </Text>
        <Ionicons name="chevron-forward" size={16} color={c.muted} />
      </Pressable>
      {owns ? (
        <Button
          title={t('groups.invite')}
          icon="person-add-outline"
          size="sm"
          onPress={onInvite}
          loading={invite.isPending}
          hitSlop={6}
        />
      ) : null}

      <SheetShell visible={open} onClose={() => setOpen(false)} title={t('groups.people')}>
        <ScrollView keyboardShouldPersistTaps="handled">
          {members.map((m) => (
            <View key={m.id} style={styles.row}>
              <Face member={m} />
              <View style={styles.rowBody}>
                <Text style={styles.name} numberOfLines={1}>
                  {m.id === meId ? t('groups.you') : (m.name ?? `@${m.username}`)}
                </Text>
                <Text style={styles.sub} numberOfLines={1}>
                  {m.role === 'owner' ? `@${m.username} · ${t('groups.owner')}` : `@${m.username}`}
                </Text>
              </View>
              {owns && m.id !== meId ? (
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel={t('groups.remove', { username: m.username })}
                  onPress={() => onRemove(m)}
                  style={styles.rowAction}
                >
                  <Ionicons name="person-remove-outline" size={20} color={c.danger} />
                </Pressable>
              ) : null}
              {m.id !== meId ? (
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel={t('groups.more', { username: m.username })}
                  accessibilityHint={t('profileUser.more.hint')}
                  onPress={() => onMore(m)}
                  disabled={blocking}
                  style={styles.rowAction}
                >
                  <Ionicons name="ellipsis-horizontal" size={20} color={c.text} />
                </Pressable>
              ) : null}
            </View>
          ))}
          <View style={styles.sheetAction}>
            {owns ? (
              <Button title={t('groups.revoke')} variant="ghost" onPress={onRevoke} loading={revoke.isPending} />
            ) : (
              <Button
                title={t('groups.leave')}
                variant="danger"
                onPress={() => {
                  setOpen(false);
                  onLeave();
                }}
              />
            )}
          </View>
        </ScrollView>
        {/* Inside this sheet, or iOS would not present it over it. */}
        {reporting ? (
          <ReportSheet
            visible
            onClose={() => setReporting(null)}
            target={{ type: 'user', id: reporting.id }}
            subject={`@${reporting.username}`}
          />
        ) : null}
      </SheetShell>
    </View>
  );
}

function Face({ member }: { member: GroupMember }) {
  const c = useColors();
  const styles = useMemo(() => makeStyles(c), [c]);
  return (
    <View style={styles.face}>
      <Text style={styles.initial}>{(member.name || member.username).charAt(0).toUpperCase()}</Text>
    </View>
  );
}

const makeStyles = (c: Palette) =>
  StyleSheet.create({
    strip: {
      flexDirection: 'row',
      flexWrap: 'wrap',
      alignItems: 'center',
      justifyContent: 'space-between',
      gap: space.sm,
      paddingHorizontal: space.md,
      paddingBottom: space.sm,
    },
    faces: { flexDirection: 'row', alignItems: 'center', flexShrink: 1, minHeight: 48 },
    pressed: { opacity: 0.6 },
    overlap: { marginLeft: -space.xs },
    face: {
      width: 36,
      height: 36,
      borderRadius: radius.pill,
      borderWidth: 2,
      borderColor: c.background,
      backgroundColor: c.primarySoft,
      alignItems: 'center',
      justifyContent: 'center',
    },
    initial: { ...type.body, fontWeight: '700', color: c.primary },
    count: { ...type.body, color: c.text, marginLeft: space.xs },
    row: { flexDirection: 'row', alignItems: 'center', gap: space.sm, paddingVertical: space.xs },
    // 48: Android's minimum, and past iOS's 44.
    rowAction: { width: 48, height: 48, alignItems: 'center', justifyContent: 'center' },
    rowBody: { flex: 1 },
    name: { ...type.bodyLg, color: c.text },
    sub: { ...type.bodySm, color: c.muted },
    sheetAction: { paddingVertical: space.lg },
  });

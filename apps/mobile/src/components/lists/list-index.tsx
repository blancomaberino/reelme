import { Ionicons } from '@expo/vector-icons';
import { Stack, router } from 'expo-router';
import { useMemo, useState } from 'react';
import { ActivityIndicator, Alert, Pressable, ScrollView, StyleSheet, Text, TextInput, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { useCreateList, useLists } from '@/api/hooks/useLists';
import type { ListKind } from '@/api/lists';
import { type MessageKey, useT } from '@/i18n';
import { fonts, type Palette, useColors } from '@/theme/colors';
import { radius, space, type } from '@/theme/tokens';
import { Button } from '@/components/button';
import { KeyboardAvoider } from '@/components/keyboard-avoider';
import { ScreenHeader } from '@/components/screen-header';

const COPY = {
  personal: {
    title: 'lists.title',
    add: 'lists.new',
    placeholder: 'lists.namePlaceholder',
    empty: 'lists.empty',
    icon: 'bookmark-outline',
    rowIcon: 'albums-outline',
  },
  group: {
    title: 'groups.title',
    add: 'groups.new',
    placeholder: 'groups.namePlaceholder',
    empty: 'groups.empty',
    icon: 'people-outline',
    rowIcon: 'people-outline',
  },
} as const satisfies Record<ListKind, Record<string, MessageKey | keyof typeof Ionicons.glyphMap>>;

/**
 * The viewer's lists (T-062) or their groups, both reachable from Profile. Same
 * rows from the same request; what differs is who else is in them.
 */
export function ListIndex({ kind }: { kind: ListKind }) {
  const c = useColors();
  const t = useT();
  const styles = useMemo(() => makeStyles(c), [c]);
  const copy = COPY[kind];
  const { data, isLoading, isError, isPaused, refetch } = useLists();
  // Absent on rows cached before groups existed, which were all personal.
  const lists = data?.filter((l) => (l.is_group ?? false) === (kind === 'group'));
  const create = useCreateList(kind);
  const [name, setName] = useState('');
  const [creating, setCreating] = useState(false);

  const submit = () => {
    const n = name.trim();
    // The keyboard's Done key gets here too, past the button's own guard.
    if (!n || create.isPending) return;
    create.mutate(n, {
      onError: () => Alert.alert(t('lists.createError')),
      onSuccess: (list) => {
        setName('');
        setCreating(false);
        router.push({ pathname: '/lists/[id]', params: { id: list.id, name: list.name } });
      },
    });
  };

  return (
    <SafeAreaView style={styles.safe} edges={['top', 'bottom']}>
      <Stack.Screen options={{ headerShown: false }} />
      <ScreenHeader
        title={t(copy.title)}
        right={
          <Pressable
            accessibilityRole="button"
            accessibilityLabel={t(copy.add)}
            onPress={() => setCreating((v) => !v)}
            hitSlop={12}
          >
            <Ionicons name="add" size={26} color={c.primary} />
          </Pressable>
        }
      />

      <KeyboardAvoider>
        {creating ? (
          <View style={styles.createRow}>
            <TextInput
              style={styles.input}
              value={name}
              onChangeText={setName}
              placeholder={t(copy.placeholder)}
              accessibilityLabel={t(copy.placeholder)}
              maxLength={120}
              placeholderTextColor={c.placeholder}
              autoFocus
              returnKeyType="done"
              onSubmitEditing={submit}
            />
            <Button title={t('lists.create')} variant="secondary" size="sm" onPress={submit} loading={create.isPending} hitSlop={6} />
          </View>
        ) : null}

        {isLoading ? (
          <ActivityIndicator color={c.primary} style={styles.loading} />
        ) : lists === undefined && (isError || isPaused) ? (
          <View style={styles.empty}>
            <Text style={styles.emptyText}>{t('lists.loadError')}</Text>
            <Button title={t('common.tryAgain')} variant="secondary" onPress={() => void refetch()} />
          </View>
        ) : (lists ?? []).length === 0 ? (
          <View style={styles.empty}>
            <Ionicons name={copy.icon} size={40} color={c.muted} />
            <Text style={styles.emptyText}>{t(copy.empty)}</Text>
            {kind === 'group' && !creating ? (
              <Button title={t('groups.new')} icon="add" onPress={() => setCreating(true)} />
            ) : null}
          </View>
        ) : (
          <ScrollView contentContainerStyle={styles.list} keyboardShouldPersistTaps="handled">
            {(lists ?? []).map((l) => (
              <Pressable
                key={l.id}
                accessibilityRole="button"
                onPress={() => router.push({ pathname: '/lists/[id]', params: { id: l.id, name: l.name } })}
                style={({ pressed }) => [styles.row, pressed && styles.pressed]}
              >
                <View style={styles.rowIcon}>
                  <Ionicons name={copy.rowIcon} size={22} color={c.primary} />
                </View>
                <View style={styles.rowBody}>
                  <Text style={styles.rowName} numberOfLines={1}>
                    {l.name}
                  </Text>
                  <Text style={styles.rowSub}>
                    {t('lists.itemsCount', { count: l.items_count })}
                    {l.is_group ? ` · ${t('groups.peopleCount', { count: l.members_count ?? 1 })}` : ''}
                    {l.is_public ? ` · ${t('lists.public')}` : ''}
                  </Text>
                </View>
                <Ionicons name="chevron-forward" size={18} color={c.muted} />
              </Pressable>
            ))}
          </ScrollView>
        )}
      </KeyboardAvoider>
    </SafeAreaView>
  );
}

const makeStyles = (c: Palette) =>
  StyleSheet.create({
    safe: { flex: 1, backgroundColor: c.background },
    loading: { paddingVertical: space.xxl },
    empty: { alignItems: 'center', gap: space.sm, paddingTop: space.xxl, paddingHorizontal: space.xl },
    emptyText: { ...type.body, color: c.muted, textAlign: 'center' },
    list: { paddingHorizontal: space.md, paddingBottom: space.lg, gap: space.xxs },
    row: { flexDirection: 'row', alignItems: 'center', gap: space.sm, paddingVertical: space.sm, paddingHorizontal: space.xxs, borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: c.border },
    pressed: { opacity: 0.6 },
    rowIcon: { width: 40, height: 40, borderRadius: radius.md, backgroundColor: c.primarySoft, alignItems: 'center', justifyContent: 'center' },
    rowBody: { flex: 1, gap: space.xxs },
    rowName: { ...type.bodyLg, fontFamily: fonts.display, fontWeight: '700', color: c.text },
    rowSub: { ...type.bodySm, color: c.muted },
    createRow: { flexDirection: 'row', gap: space.xs, alignItems: 'center', paddingHorizontal: space.md, paddingBottom: space.sm },
    input: { flex: 1, borderWidth: StyleSheet.hairlineWidth, borderColor: c.border, borderRadius: radius.md, paddingHorizontal: space.sm, paddingVertical: space.sm, ...type.body, color: c.text, backgroundColor: c.surface },
  });

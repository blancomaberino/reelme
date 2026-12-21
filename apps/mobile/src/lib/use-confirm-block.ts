import { useCallback } from 'react';
import { Alert } from 'react-native';

import { useBlockUser } from '@/api/hooks/useBlocks';
import { useT } from '@/i18n';

/**
 * Ask, then block. A plain alert rather than a typed word (that is reserved for
 * the irreversible account deletion): this is undoable from Settings, and the
 * copy says so.
 */
export function useConfirmBlock() {
  const t = useT();
  const { mutate, isPending } = useBlockUser();

  const confirmBlock = useCallback(
    (username: string, onBlocked?: () => void) =>
      Alert.alert(t('block.confirmTitle', { name: username }), t('block.confirmBody'), [
        { text: t('common.cancel'), style: 'cancel' },
        {
          text: t('block.action'),
          style: 'destructive',
          onPress: () =>
            mutate(username, {
              onSuccess: onBlocked,
              onError: () => Alert.alert(t('block.failedTitle'), t('block.failedBody')),
            }),
        },
      ]),
    [mutate, t],
  );

  return { confirmBlock, isPending };
}

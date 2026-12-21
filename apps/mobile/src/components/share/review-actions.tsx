import { router } from 'expo-router';
import { StyleSheet, Text } from 'react-native';

import { usePublishBestGuess } from '@/api/hooks/usePublishBestGuess';
import { useRetryShare } from '@/api/hooks/useRetryShare';
import { hasEditableExtraction, isRetryable, type ShareDetail } from '@/api/shares';
import { Button } from '@/components/button';
import { useT } from '@/i18n';
import { failureEntry } from '@/lib/failure-copy';
import { useColors } from '@/theme/colors';
import { type } from '@/theme/tokens';

type Props = {
  share: ShareDetail;
  /** Runs before leaving for the review form — a modal host closes itself here. */
  onLeave?: () => void;
  /** Runs once "publish as is" is accepted. */
  onPublishedAsIs?: () => void;
};

/**
 * What a person can do about a share that stopped short of publishing: correct
 * it, publish the best guess, or run it again.
 *
 * One component for the Share screen and the map's quick-add. The quick-add used
 * to offer only "share another", so the same stopped share was fixable from one
 * entry point and a dead end from the other.
 */
export function ShareReviewActions({ share, onLeave, onPublishedAsIs }: Props) {
  const c = useColors();
  const t = useT();
  const retry = useRetryShare(share.id);
  const publish = usePublishBestGuess(share.id);

  const inReview = share.status === 'review';
  const wayOut = failureEntry(share.failure?.code)?.actions ?? [];

  const leaveFor = (go: () => void) => {
    onLeave?.();
    go();
  };

  return (
    <>
      {inReview && hasEditableExtraction(share) ? (
        <Button
          title={t('shares.action.review')}
          onPress={() => leaveFor(() => router.push({ pathname: '/shares/[id]/review', params: { id: share.id } }))}
        />
      ) : null}
      {inReview && share.can_publish_best_guess ? (
        <Button
          title={t('shares.action.publishAsIs')}
          variant="secondary"
          onPress={() => publish.mutate(undefined, { onSuccess: onPublishedAsIs })}
          loading={publish.isPending}
        />
      ) : null}
      {isRetryable(share) ? (
        <Button title={t('share.retry')} onPress={() => retry.mutate()} loading={retry.isPending} />
      ) : null}
      {/* The Share screen IS where one is added by hand, so only a modal host offers it. */}
      {onLeave && wayOut.includes('addManually') ? (
        <Button
          title={t('shares.action.addManually')}
          variant="secondary"
          onPress={() => leaveFor(() => router.push('/(main)/share'))}
        />
      ) : null}
      {wayOut.includes('aiSettings') ? (
        <Button
          title={t('shares.action.aiSettings')}
          variant="secondary"
          onPress={() => leaveFor(() => router.push('/settings'))}
        />
      ) : null}
      {publish.isError || retry.isError ? (
        <Text accessibilityRole="alert" style={[styles.error, { color: c.danger }]}>
          {t('common.error.general')}
        </Text>
      ) : null}
    </>
  );
}

const styles = StyleSheet.create({ error: { ...type.bodySm, textAlign: 'center' } });

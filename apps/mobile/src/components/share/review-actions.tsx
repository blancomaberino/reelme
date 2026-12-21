import { router } from 'expo-router';

import { usePublishBestGuess } from '@/api/hooks/usePublishBestGuess';
import { useRetryShare } from '@/api/hooks/useRetryShare';
import { hasEditableExtraction, isRetryable, type ShareDetail } from '@/api/shares';
import { Button } from '@/components/button';
import { useT } from '@/i18n';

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
  const t = useT();
  const retry = useRetryShare(share.id);
  const publish = usePublishBestGuess(share.id);

  const inReview = share.status === 'review';

  return (
    <>
      {inReview && hasEditableExtraction(share) ? (
        <Button
          title={t('shares.action.review')}
          onPress={() => {
            onLeave?.();
            router.push({ pathname: '/shares/[id]/review', params: { id: share.id } });
          }}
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
    </>
  );
}

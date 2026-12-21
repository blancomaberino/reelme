import type { ShareDetail, ShareStatus } from '@/api/shares';
import type { MessageKey } from '@/i18n';

const STAGES: Partial<Record<ShareStatus, MessageKey>> = {
  pending: 'share.stage.pending',
  fetching: 'share.stage.fetching',
  analyzing: 'share.stage.analyzing',
};

/** The line under "Processing…". A share with no status yet is still queued. */
export function stageKey(status: ShareStatus | undefined): MessageKey {
  return (status && STAGES[status]) || 'share.stage.pending';
}

/** Headline for a share that stopped without publishing. */
export function stoppedTitleKey(share: Pick<ShareDetail, 'status' | 'can_publish_best_guess'> | undefined): MessageKey {
  if (share?.status !== 'review') return 'share.failed.title';
  return share.can_publish_best_guess ? 'share.confirm.title' : 'share.review.title';
}

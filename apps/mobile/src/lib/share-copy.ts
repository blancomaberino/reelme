import type { ShareDetail, ShareStatus } from '@/api/shares';
import type { MessageKey } from '@/i18n';
import { failureBodyKey } from '@/lib/failure-copy';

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

/** What to say under it, or null when there is nothing more to say. */
export function stoppedBodyKey(share: Pick<ShareDetail, 'status' | 'can_publish_best_guess' | 'failure'> | undefined): MessageKey | null {
  if (share?.status === 'review' && share.can_publish_best_guess) return 'share.confirm.body';
  // The localized copy for the CODE, not the server's `failure.message`: that one
  // is written in English by an API that has no idea what locale the device is in.
  return share?.failure ? failureBodyKey(share.failure.code) : null;
}

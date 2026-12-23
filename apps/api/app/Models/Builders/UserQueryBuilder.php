<?php

namespace App\Models\Builders;

use App\Models\User;
use App\Services\Gdpr\AccountDeletion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The states of an account that is gone. A ban and a deletion share `deleted_at`;
 * only `deletion_requested_at` tells them apart ({@see AccountDeletion::isPending()}).
 *
 * @extends Builder<User>
 */
class UserQueryBuilder extends Builder
{
    /**
     * On its way out at its owner's request, and still theirs to bring back: the
     * same answer as {@see AccountDeletion::isCancellable()}.
     */
    public function deletionCancellable(): self
    {
        return $this->onlyTrashed()->where('deletion_requested_at', '>', $this->graceCutoff());
    }

    /** The rest of those who asked: their time is up, whether purged yet or not. */
    public function deletionLapsed(): self
    {
        return $this->onlyTrashed()->where('deletion_requested_at', '<=', $this->graceCutoff());
    }

    /**
     * Banned by an admin: gone, but not at their own request, and back as they were
     * if the ban is lifted.
     */
    public function banned(): self
    {
        return $this->onlyTrashed()->whereNull('deletion_requested_at')->whereNull('purged_at');
    }

    /** Asked for before this, a deletion can no longer be cancelled. */
    private function graceCutoff(): Carbon
    {
        return now()->subDays((int) config('gdpr.purge_grace_days'));
    }
}

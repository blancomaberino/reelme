<?php

namespace App\Models\Builders;

use App\Models\User;
use App\Services\Gdpr\AccountDeletion;
use App\Support\DeletionGrace;
use Illuminate\Database\Eloquent\Builder;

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
        return $this->onlyTrashed()->where('deletion_requested_at', '>', DeletionGrace::cutoff());
    }

    /** Asked for, and past the time to take it back, whether purged yet or not. */
    public function deletionLapsed(): self
    {
        return $this->onlyTrashed()->where('deletion_requested_at', '<=', DeletionGrace::cutoff());
    }

    /**
     * Banned by an admin: gone, but not at their own request, and back as they were
     * if the ban is lifted.
     */
    public function banned(): self
    {
        return $this->onlyTrashed()->whereNull('deletion_requested_at')->whereNull('purged_at');
    }
}

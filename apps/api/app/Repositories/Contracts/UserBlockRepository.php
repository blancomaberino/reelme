<?php

namespace App\Repositories\Contracts;

use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The block rows. "Can these two see each other?" is asked through
 * the BlockUsers service, which also holds the guest and same-account answers.
 * Groups ask here, for signed-in people only: BlockUsers is built on top of them.
 */
interface UserBlockRepository
{
    /** Write the block. Already blocked is a no-op, safe inside a transaction. */
    public function record(User $blocker, User $blocked): void;

    /** Lift the block `$blocker` placed. One placed the other way stays. */
    public function lift(User $blocker, User $blocked): void;

    /** Is there a block between these two, whoever placed it? */
    public function existsBetween(int $userId, int $otherId): bool;

    /**
     * Everyone this user blocked or was blocked by.
     *
     * @return list<int>
     */
    public function idsBlockedEitherWay(int $userId): array;

    /**
     * The accounts `$blocker` has blocked, most recent block first. Never who
     * blocked them: that is not theirs to know.
     *
     * @return Collection<int, User>
     */
    public function accountsBlockedBy(User $blocker): Collection;
}

<?php

namespace App\Services\Moderation;

use App\Models\User;
use App\Repositories\Contracts\FollowRepository;
use App\Repositories\Contracts\UserBlockRepository;
use App\Services\Lists\GroupMembership;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Blocking, and everything it has to drag with it (T-054, IR-6 / Apple 1.2).
 *
 * The row is the easy part. What makes this feature real is the side effects:
 * a block that leaves the two accounts still following each other has not
 * stopped anything, and one that only hides content in a single direction
 * leaves the blocker visible to the person they blocked — which is the exact
 * situation blocking exists to end.
 *
 * WHAT IS DELIBERATELY *NOT* AFFECTED: places. A place is community data with
 * many contributing sources, and dropping a whole restaurant off the map
 * because one blocked account also shared it would punish the blocker. Their
 * ATTRIBUTION is hidden from the blocker's view (they never see whose share it
 * came from); the pin stays. Same reasoning as T-049's refusal to take down a
 * `source_post` shared between users.
 */
class BlockUsers
{
    public function __construct(
        private readonly GroupMembership $groups,
        private readonly UserBlockRepository $blocks,
        private readonly FollowRepository $follows,
    ) {}

    /**
     * Block `$target` on behalf of `$blocker`, and sever the relationship.
     *
     * Idempotent: blocking someone already blocked is a no-op, not a 409. The
     * client cannot always know the current state (a stale profile screen, a
     * double tap), and a "you already blocked them" error is a worse answer
     * than silently agreeing.
     */
    public function block(User $blocker, User $target): void
    {
        DB::transaction(function () use ($blocker, $target): void {
            $this->groups->separate($blocker, $target, fn () => $this->blocks->record($blocker, $target));

            // BOTH directions. Leaving the blocked user following the blocker
            // means their new shares keep arriving in that person's followers
            // count and notifications — the follow edge is the subscription,
            // and blocking has to cancel it.
            $this->follows->severBetween($blocker, $target);
        });
    }

    /**
     * Lift a block. Follows are NOT restored — they were severed, not paused,
     * and silently re-subscribing someone to an account they blocked would be
     * a surprising thing for the app to decide on their behalf.
     */
    public function unblock(User $blocker, User $target): void
    {
        $this->blocks->lift($blocker, $target);
    }

    /**
     * Is there a block in EITHER direction between these two?
     *
     * The question every read path actually needs. Whether the viewer blocked
     * them or they blocked the viewer, the answer for visibility is the same,
     * and code that checks only one direction is code that leaks content to
     * somebody who blocked its author.
     */
    public function betweenExists(?int $viewerId, int $otherId): bool
    {
        if ($viewerId === null || $viewerId === $otherId) {
            return false;
        }

        return $this->blocks->existsBetween($viewerId, $otherId);
    }

    /**
     * Every user id invisible to `$viewerId`, in either direction.
     *
     * Returned as ids rather than applied as a scope so callers can use it in a
     * `whereNotIn` on whatever column holds the author — the feed keys on
     * `shares.user_id`, follower lists on the edge's own columns.
     *
     * @return list<int>
     */
    public function invisibleTo(?int $viewerId): array
    {
        return $viewerId === null ? [] : $this->blocks->idsBlockedEitherWay($viewerId);
    }

    /**
     * The accounts this user has blocked, most recent block first.
     *
     * @return Collection<int, User>
     */
    public function blockedBy(User $blocker): Collection
    {
        return $this->blocks->accountsBlockedBy($blocker);
    }
}

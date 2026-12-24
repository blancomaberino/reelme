<?php

namespace App\Services\Lists;

use App\Models\PlaceList;
use App\Models\User;
use App\Repositories\Contracts\GroupRepository;
use App\Repositories\Contracts\PlaceListRepository;
use App\Repositories\Contracts\UserBlockRepository;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Who is in a group, and the link that lets them in.
 *
 * The only writer of `place_list_members`, `invite_token` and a group's owner.
 * Whatever decides something holds the group's row lock and re-reads it: a join
 * racing a block, a revoke or a removal would otherwise leave somebody in a
 * group they had just been put out of.
 */
class GroupMembership
{
    /** Owner included. */
    public const MAX_PEOPLE = 50;

    public const INVITE_DAYS = 7;

    // The block rows directly, not through BlockUsers: that service needs this one.
    public function __construct(
        private readonly GroupRepository $groups,
        private readonly PlaceListRepository $lists,
        private readonly UserBlockRepository $blocks,
    ) {}

    /**
     * The group's invite token. A live one is reused and extended, so a second
     * share does not kill the link the first friend has yet to open. An expired
     * one is replaced, so an old message in some chat never starts working again.
     */
    public function invite(PlaceList $group, User $owner): string
    {
        return $this->administer($group, $owner, function (PlaceList $group): string {
            $token = $group->hasLiveInvite() ? (string) $group->invite_token : Str::random(40);
            $this->groups->openInvite($group, $token, now()->addDays(self::INVITE_DAYS));

            return $token;
        });
    }

    public function revokeInvite(PlaceList $group, User $owner): void
    {
        $this->administer($group, $owner, function (PlaceList $group): void {
            $this->groups->dropInvite($group);
        });
    }

    /**
     * The group a token opens for this user, or a 404. Unknown, expired, revoked,
     * blocked and owner-gone all answer the same, so none can be told apart.
     */
    public function resolve(string $token, User $user): PlaceList
    {
        $group = $this->groups->findByInvite($token);
        abort_unless($group !== null && $this->admits($group, $user), 404);

        return $group;
    }

    /** Join by token. Idempotent for someone already in. */
    public function accept(string $token, User $user): PlaceList
    {
        return $this->locked($this->resolve($token, $user), function (PlaceList $group) use ($token, $user): PlaceList {
            // Everything resolve() saw may have changed while waiting for the lock.
            abort_unless($group->invite_token === $token && $this->admits($group, $user), 404);

            if ($this->lists->isOpenTo($group, $user)) {
                return $group;
            }

            abort_if(
                $this->groups->countActiveMembers($group) + 1 >= self::MAX_PEOPLE,
                422,
                'This group is full.',
            );

            $this->groups->join($group, $user);

            return $group;
        });
    }

    /** The group's people as this one of them may see them. */
    public function rosterFor(PlaceList $group, User $viewer): GroupRoster
    {
        return GroupRoster::seenBy(
            $this->groups->people($group),
            $group->user_id,
            $this->blocks->idsBlockedEitherWay($viewer->id),
            $this->groups->departedContributors($group),
        );
    }

    /**
     * Change the group's places as one of its people. Access is read again under
     * the lock: the group may have been deleted, or the user put out, since the
     * request was let in.
     *
     * @template T
     *
     * @param  Closure(PlaceList): T  $work
     * @return T
     */
    public function contribute(PlaceList $group, User $user, Closure $work): mixed
    {
        return $this->locked($group, function (PlaceList $group) use ($user, $work): mixed {
            abort_unless($this->lists->isOpenTo($group, $user), 404);

            return $work($group);
        });
    }

    /**
     * Do something only the group's owner may: the link, who is in, its name, its
     * end. Asked under the lock, because a ban may have passed the group on since
     * the request was let in, or left it with an owner whose account is gone.
     *
     * @template T
     *
     * @param  Closure(PlaceList): T  $work
     * @return T
     */
    public function administer(PlaceList $group, User $owner, Closure $work): mixed
    {
        return $this->locked($group, function (PlaceList $group) use ($owner, $work): mixed {
            abort_unless($group->isOwnedBy($owner) && $this->groups->hasActiveOwner($group), 404);

            return $work($group);
        });
    }

    /**
     * Leave a group. The link stays valid: nobody was put out. The owner cannot,
     * and somebody may have become that since the request was let in.
     */
    public function leave(PlaceList $group, User $user): void
    {
        $this->locked($group, function (PlaceList $group) use ($user): void {
            abort_if($group->isOwnedBy($user), 422, 'The owner cannot leave the group. Delete it instead.');
            $this->groups->takeOut($group, [$user->id]);
        });
    }

    /** Put someone out. False when they were not in. */
    public function evict(PlaceList $group, User $owner, int $userId): bool
    {
        return $this->administer($group, $owner, fn (PlaceList $group): bool => $this->expel($group, [$userId]));
    }

    /**
     * Separate two people who block each other: neither stays in a group the other
     * owns. In somebody else's group both stay, hidden from one another
     * ({@see GroupRoster}). `$record` writes the block itself, AFTER the locks, so
     * a join in flight either lands first and is undone here, or sees the block.
     */
    public function separate(User $a, User $b, Closure $record): void
    {
        DB::transaction(function () use ($a, $b, $record): void {
            // Groups either is only a member of are locked too: one may be passing
            // to them right now ({@see handOver}), which only its lock can tell.
            $pair = [$a->id, $b->id];
            $owned = $this->groups->lockThoseOf($pair)->whereIn('user_id', $pair)->keyBy('id');

            $record();

            // Almost always none: ask once instead of deleting group by group.
            foreach ($this->groups->membersAmong($owned->keys()->all(), $pair) as $groupId => $userIds) {
                $this->expel($owned[$groupId], $userIds);
            }
        });
    }

    /**
     * Hand every group this user owns to its longest-standing member, before the
     * account is banned or erased: nobody else could invite, rename or remove
     * anybody again. They stay on as a member, unseen while their account is
     * gone. A group with nobody to take it ({@see passOn}) is left as it is, which
     * for an account being erased means deleted with it.
     *
     * Call it inside the transaction that then removes the account: its turn
     * ({@see awaitTurn}) has to last until that is visible to the next one.
     */
    public function handOver(User $leaving, bool $erasing = false): int
    {
        return DB::transaction(function () use ($leaving, $erasing): int {
            $this->awaitTurn();

            // A group its owner is deleting right now is simply not among them.
            return $this->groups->lockOwnedBy($leaving)
                ->filter(fn (PlaceList $group): bool => $this->passOn($group, $erasing))
                ->count();
        });
    }

    /**
     * Accounts leave one at a time. Two at once could each pick the other as heir,
     * or pick somebody whose own ban has looked for groups already: a group whose
     * owner is gone for good, with people in it who could have had it.
     *
     * Held until the transaction ends. Whoever locks anything else first must ask
     * for it before that, or two of them can wait for each other.
     */
    public function awaitTurn(): void
    {
        $this->groups->lockDepartures();
    }

    /**
     * Give the group to its oldest member still here or, failing that, the oldest who
     * can still take back their own deletion. False when nobody can have it: an
     * erasure then deletes the group, so only there may a banned member take it. It
     * waits, with nobody in charge, for the ban to be lifted.
     */
    private function passOn(PlaceList $group, bool $erasing): bool
    {
        $heir = $this->groups->oldestActiveMember($group)
            ?? $this->groups->oldestReturningMember($group)
            ?? ($erasing ? $this->groups->oldestBannedMember($group) : null);
        if ($heir === null) {
            return false;
        }

        $this->groups->passTo($group, $heir);

        // The heir now owns a group that may hold somebody they blocked, whom they
        // could not see and so could never remove.
        $this->expel($group, $this->blocks->idsBlockedEitherWay($heir->user_id));

        return true;
    }

    /** Take an erased account out of every group it joined. No locks: it is already
     *  gone from every roster, and nothing is decided on its rows. */
    public function withdraw(User $user): int
    {
        return $this->groups->takeOutOfAll($user);
    }

    private function admits(PlaceList $group, User $user): bool
    {
        return $group->hasLiveInvite()
            && $this->groups->hasActiveOwner($group)
            && ! $this->blocks->existsBetween($user->id, $group->user_id);
    }

    /**
     * Remove members and kill the link, which they still hold and could walk
     * straight back in with.
     *
     * @param  list<int>  $userIds
     */
    private function expel(PlaceList $group, array $userIds): bool
    {
        $gone = $this->groups->takeOut($group, $userIds) > 0;
        if ($gone) {
            $this->groups->dropInvite($group);
        }

        return $gone;
    }

    /**
     * `$group` takes on what was read under the lock, so whoever answers from it
     * afterwards does not answer with the owner or the name it had before.
     *
     * @template T
     *
     * @param  Closure(PlaceList): T  $work
     * @return T
     */
    private function locked(PlaceList $group, Closure $work): mixed
    {
        return DB::transaction(function () use ($group, $work): mixed {
            $now = $this->groups->lock($group);
            abort_if($now === null, 404);

            return $work($group->setRawAttributes($now->getAttributes(), sync: true));
        });
    }
}

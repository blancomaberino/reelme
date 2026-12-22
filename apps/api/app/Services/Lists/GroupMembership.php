<?php

namespace App\Services\Lists;

use App\Models\PlaceList;
use App\Models\PlaceListMember;
use App\Models\User;
use App\Services\Gdpr\AccountDeletion;
use App\Services\Moderation\BlockUsers;
use Closure;
use Illuminate\Database\Eloquent\Builder;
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
    // BlockUsers and AccountDeletion are resolved where they are used: both need this
    // class to be built.

    /** Owner included. */
    public const MAX_PEOPLE = 50;

    public const INVITE_DAYS = 7;

    /** Any number no other advisory lock uses. */
    private const DEPARTURE_LOCK = 20_261_222;

    /**
     * The group's invite token. A live one is reused and extended, so a second
     * share does not kill the link the first friend has yet to open. An expired
     * one is replaced, so an old message in some chat never starts working again.
     */
    public function invite(PlaceList $group, User $owner): string
    {
        return $this->administer($group, $owner, function (PlaceList $group): string {
            if (! $group->hasLiveInvite()) {
                $group->invite_token = Str::random(40);
            }
            $group->invite_expires_at = now()->addDays(self::INVITE_DAYS);
            $group->save();

            return (string) $group->invite_token;
        });
    }

    public function revokeInvite(PlaceList $group, User $owner): void
    {
        $this->administer($group, $owner, function (PlaceList $group): void {
            $this->dropInvite($group);
        });
    }

    /**
     * The group a token opens for this user, or a 404. Unknown, expired, revoked,
     * blocked and owner-gone all answer the same, so none can be told apart.
     */
    public function resolve(string $token, User $user): PlaceList
    {
        $group = PlaceList::query()->where('is_group', true)->where('invite_token', $token)->first();
        abort_unless($group !== null && $this->admits($group, $user), 404);

        return $group;
    }

    /** Join by token. Idempotent for someone already in. */
    public function accept(string $token, User $user): PlaceList
    {
        return $this->locked($this->resolve($token, $user), function (PlaceList $group) use ($token, $user): PlaceList {
            // Everything resolve() saw may have changed while waiting for the lock.
            abort_unless($group->invite_token === $token && $this->admits($group, $user), 404);

            if ($group->isAccessibleBy($user)) {
                return $group;
            }

            abort_if(
                $group->members()->whereHas('user')->count() + 1 >= self::MAX_PEOPLE,
                422,
                'This group is full.',
            );

            $group->members()->create(['user_id' => $user->id]);

            return $group;
        });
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
            abort_unless($group->isAccessibleBy($user), 404);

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
            // `user()` leaves out soft-deleted accounts, which is what a ban makes.
            abort_unless($group->isOwnedBy($owner) && $group->user()->exists(), 404);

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
            $group->members()->where('user_id', $user->id)->delete();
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
            $groups = PlaceList::query()
                ->where('is_group', true)
                ->where(fn ($q) => $q->whereIn('user_id', $pair)
                    ->orWhereHas('members', fn ($m) => $m->whereIn('user_id', $pair)))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->whereIn('user_id', $pair);

            $record();

            // Almost always none: ask once instead of deleting group by group.
            $shared = PlaceListMember::query()
                ->whereIn('place_list_id', $groups->modelKeys())
                ->whereIn('user_id', [$a->id, $b->id])
                ->pluck('user_id', 'place_list_id');

            foreach ($groups->only($shared->keys()->all()) as $group) {
                $this->expel($group, [(int) $shared[$group->id]]);
            }
        });
    }

    /**
     * Hand every group this user owns to its longest-standing member, before the
     * account is banned or erased: nobody else could invite, rename or remove
     * anybody again. They stay on as a member, unseen while their account is
     * gone. A group with nobody to take it ({@see heirOf}) is left as it is, which
     * for an account being erased means deleted with it.
     *
     * Call it inside the transaction that then removes the account: its turn
     * ({@see awaitTurn}) has to last until that is visible to the next one.
     */
    public function handOver(User $leaving, bool $erasing = false): int
    {
        return DB::transaction(function () use ($leaving, $erasing): int {
            $this->awaitTurn();

            // Read and locked at once, so a group its owner is deleting right now
            // is simply not among them.
            $groups = PlaceList::query()
                ->where('is_group', true)
                ->where('user_id', $leaving->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            return $groups->filter(fn (PlaceList $group): bool => $this->passOn($group, $leaving, $erasing))->count();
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
        DB::select('SELECT pg_advisory_xact_lock(?)', [self::DEPARTURE_LOCK]);
    }

    private function passOn(PlaceList $group, User $leaving, bool $erasing): bool
    {
        $heir = $this->heirOf($group, $erasing);
        if ($heir === null) {
            return false;
        }

        $group->user_id = $heir->user_id;
        // Unique per owner, so the old one may already be taken by the heir. Blank
        // makes the model derive a free one.
        $group->slug = null;
        $this->dropInvite($group);
        $heir->delete();
        $group->members()->create(['user_id' => $leaving->id]);

        // The heir now owns a group that may hold somebody they blocked, whom they
        // could not see and so could never remove.
        $this->expel($group, app(BlockUsers::class)->invisibleTo($heir->user_id));

        return true;
    }

    /** Take an erased account out of every group it joined. No locks: it is already
     *  gone from every roster, and nothing is decided on its rows. */
    public function withdraw(User $user): int
    {
        return PlaceListMember::query()->where('user_id', $user->id)->delete();
    }

    /**
     * Its oldest member still here or, failing that, the oldest who can still take
     * back their own deletion. With no heir an erasure deletes the group, so there
     * a banned member comes last: it waits, with nobody in charge, for the ban to
     * be lifted. In a ban it simply stays with the owner it has.
     */
    private function heirOf(PlaceList $group, bool $erasing): ?PlaceListMember
    {
        $accounts = app(AccountDeletion::class);
        $oldest = fn (Builder $among): ?PlaceListMember => $group->members()
            ->whereIn('user_id', $among->select('id'))->orderBy('id')->first();

        return $oldest(User::query())
            ?? $oldest($accounts->cancellable())
            ?? ($erasing ? $oldest($accounts->banned()) : null);
    }

    private function admits(PlaceList $group, User $user): bool
    {
        return $group->hasLiveInvite()
            // Null while the owner's account is on its way out (soft-deleted).
            && $group->user()->exists()
            && ! app(BlockUsers::class)->betweenExists($user->id, (int) $group->user_id);
    }

    /**
     * Remove members and kill the link, which they still hold and could walk
     * straight back in with.
     *
     * @param  list<int>  $userIds
     */
    private function expel(PlaceList $group, array $userIds): bool
    {
        $gone = PlaceListMember::query()
            ->where('place_list_id', $group->id)
            ->whereIn('user_id', $userIds)
            ->delete();

        if ($gone > 0) {
            $this->dropInvite($group);
        }

        return $gone > 0;
    }

    private function dropInvite(PlaceList $group): void
    {
        $group->invite_token = null;
        $group->invite_expires_at = null;
        $group->save();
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
            $now = PlaceList::query()->where('is_group', true)->lockForUpdate()->find($group->id);
            abort_if($now === null, 404);

            return $work($group->setRawAttributes($now->getAttributes(), sync: true));
        });
    }
}

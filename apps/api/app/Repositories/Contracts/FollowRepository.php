<?php

namespace App\Repositories\Contracts;

use App\Models\Follow;
use App\Models\Influencer;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Who follows whom, and the counters on both ends.
 *
 * `followee_type` takes part in every lookup: a user and an influencer can
 * share an id, and an edge to one says nothing about the other.
 */
interface FollowRepository
{
    /**
     * The account a follow request names.
     *
     * @param  'user'|'influencer'  $type
     */
    public function findFollowable(string $type, int $id): User|Influencer|null;

    public function edgeBetween(User $follower, User|Influencer $followee): ?Follow;

    /**
     * Follow, moving both counters with the edge. Already following, or a
     * concurrent request won: the existing edge comes back, `wasRecentlyCreated`
     * false, and no counter moves.
     */
    public function follow(User $follower, User|Influencer $followee): Follow;

    /** Remove the edge. Counters move only if this call removed the row. */
    public function unfollow(Follow $follow): void;

    /** Remove the follows two users have on each other, whichever exist. */
    public function severBetween(User $a, User $b): void;

    /**
     * What this user follows, newest first, followees loaded.
     *
     * @return Collection<int, Follow>
     */
    public function followedBy(User $follower, int $take, ?int $beforeId = null): Collection;

    /**
     * Who follows this user, newest first, followers loaded.
     *
     * @return Collection<int, Follow>
     */
    public function followersOf(User $followee, int $take, ?int $beforeId = null): Collection;
}

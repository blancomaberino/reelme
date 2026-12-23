<?php

namespace App\Repositories\Eloquent;

use App\Models\Follow;
use App\Models\Influencer;
use App\Models\User;
use App\Repositories\Contracts\FollowRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class EloquentFollowRepository implements FollowRepository
{
    public function findFollowable(string $type, int $id): User|Influencer|null
    {
        return match ($type) {
            'user' => User::query()->find($id),
            'influencer' => Influencer::query()->find($id),
        };
    }

    public function edgeBetween(User $follower, User|Influencer $followee): ?Follow
    {
        return $follower->follows()
            ->where('followee_type', $followee->getMorphClass())
            ->where('followee_id', $followee->id)
            ->first();
    }

    public function follow(User $follower, User|Influencer $followee): Follow
    {
        return DB::transaction(function () use ($follower, $followee): Follow {
            $follow = Follow::query()->firstOrCreate([
                'follower_user_id' => $follower->id,
                'followee_type' => $followee->getMorphClass(),
                'followee_id' => $followee->id,
            ]);
            if (! $follow->wasRecentlyCreated) {
                return $follow; // already there: its counters have moved
            }

            User::query()->whereKey($follower->id)->increment('following_count');
            $followee->newQuery()->whereKey($followee->id)->increment('followers_count');

            return $follow;
        });
    }

    public function unfollow(Follow $follow): void
    {
        DB::transaction(fn () => $this->remove($follow));
    }

    public function severBetween(User $a, User $b): void
    {
        DB::transaction(function () use ($a, $b): void {
            // Both edges are locked, in id order, before a counter is touched. One
            // at a time, this would hold the user rows while waiting for the second
            // edge, and deadlock with an unfollow or with the opposite block.
            Follow::query()
                ->where('followee_type', $a->getMorphClass())
                ->where(fn ($q) => $q
                    ->where(fn ($w) => $w->where('follower_user_id', $a->id)->where('followee_id', $b->id))
                    ->orWhere(fn ($w) => $w->where('follower_user_id', $b->id)->where('followee_id', $a->id)))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->each(fn (Follow $edge) => $this->remove($edge));
        });
    }

    public function followedBy(User $follower, int $take, ?int $beforeId = null): Collection
    {
        return $this->newestFirst($follower->follows()->with('followee')->getQuery(), $take, $beforeId);
    }

    public function followersOf(User $followee, int $take, ?int $beforeId = null): Collection
    {
        return $this->newestFirst($followee->followers()->with('follower')->getQuery(), $take, $beforeId);
    }

    /**
     * Counters follow the DELETED ROW, not the model in hand: of two concurrent
     * unfollows only one removes it. The `> 0` floor keeps a counter that has
     * already drifted from going negative.
     *
     * Branches on the stored type, never on the loaded followee: a soft-deleted
     * user loads as null, and would otherwise be taken for the influencer with
     * the same id.
     */
    private function remove(Follow $edge): void
    {
        if (Follow::query()->whereKey($edge->id)->delete() === 0) {
            return;
        }

        User::query()->whereKey($edge->follower_user_id)
            ->where('following_count', '>', 0)->decrement('following_count');

        $followees = $edge->followee_type === 'user' ? User::query() : Influencer::query();
        $followees->whereKey($edge->followee_id)
            ->where('followers_count', '>', 0)->decrement('followers_count');
    }

    /**
     * @param  Builder<Follow>  $query
     * @return Collection<int, Follow>
     */
    private function newestFirst(Builder $query, int $take, ?int $beforeId): Collection
    {
        return $query
            ->when($beforeId !== null, fn ($q) => $q->where('id', '<', $beforeId))
            ->orderByDesc('id')
            ->limit($take)
            ->get();
    }
}

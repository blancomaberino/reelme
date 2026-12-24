<?php

namespace App\Repositories\Eloquent;

use App\Models\Builders\PlaceListQueryBuilder;
use App\Models\Builders\UserQueryBuilder;
use App\Models\PlaceList;
use App\Models\PlaceListMember;
use App\Models\User;
use App\Repositories\Contracts\GroupRepository;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class EloquentGroupRepository implements GroupRepository
{
    /** Any number no other advisory lock uses. */
    private const DEPARTURE_LOCK = 20_261_222;

    public function lockDepartures(): void
    {
        DB::select('SELECT pg_advisory_xact_lock(?)', [self::DEPARTURE_LOCK]);
    }

    public function lock(PlaceList $group): ?PlaceList
    {
        return $this->groups()->lockForUpdate()->find($group->id);
    }

    public function lockThoseOf(array $userIds): Collection
    {
        return $this->groups()
            // One id set, not an OR over an EXISTS: that reads every list there is.
            ->whereIn('id', PlaceList::query()->select('id')->whereIn('user_id', $userIds)
                ->union(PlaceListMember::query()->select('place_list_id')->whereIn('user_id', $userIds)))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    public function lockOwnedBy(User $owner): Collection
    {
        return $this->groups()->where('user_id', $owner->id)->orderBy('id')->lockForUpdate()->get();
    }

    public function findByInvite(string $token): ?PlaceList
    {
        return $this->groups()->where('invite_token', $token)->first();
    }

    public function hasActiveOwner(PlaceList $group): bool
    {
        // The relation leaves out soft-deleted accounts, which is what a ban makes.
        return $group->user()->exists();
    }

    public function countActiveMembers(PlaceList $group): int
    {
        return $group->members()->whereHas('user')->count();
    }

    public function join(PlaceList $group, User $user): void
    {
        $group->members()->create(['user_id' => $user->id]);
    }

    public function takeOut(PlaceList $group, array $userIds): int
    {
        return $group->members()->whereIn('user_id', $userIds)->delete();
    }

    public function takeOutOfAll(User $user): int
    {
        return PlaceListMember::query()->where('user_id', $user->id)->delete();
    }

    public function membersAmong(array $groupIds, array $userIds): array
    {
        return PlaceListMember::query()
            ->whereIn('place_list_id', $groupIds)
            ->whereIn('user_id', $userIds)
            ->get(['place_list_id', 'user_id'])
            ->groupBy('place_list_id')
            ->map(fn (Collection $members) => $members->pluck('user_id')->all())
            ->all();
    }

    public function openInvite(PlaceList $group, string $token, CarbonInterface $until): void
    {
        $group->forceFill(['invite_token' => $token, 'invite_expires_at' => $until])->save();
    }

    public function dropInvite(PlaceList $group): void
    {
        $group->forceFill(['invite_token' => null, 'invite_expires_at' => null])->save();
    }

    public function oldestActiveMember(PlaceList $group): ?PlaceListMember
    {
        return $this->oldestMember($group, User::query());
    }

    public function oldestReturningMember(PlaceList $group): ?PlaceListMember
    {
        return $this->oldestMember($group, User::query()->deletionCancellable());
    }

    public function oldestBannedMember(PlaceList $group): ?PlaceListMember
    {
        return $this->oldestMember($group, User::query()->banned());
    }

    public function passTo(PlaceList $group, PlaceListMember $heir): void
    {
        $previous = $group->user_id;

        $group->forceFill([
            'user_id' => $heir->user_id,
            // Unique per owner, so the old one may already be taken by the heir. Blank
            // makes the model derive a free one.
            'slug' => null,
            'invite_token' => null,
            'invite_expires_at' => null,
        ])->save();
        $heir->delete();
        $group->members()->create(['user_id' => $previous]);
    }

    public function people(PlaceList $group): Collection
    {
        $group->loadMissing(['user', 'members' => fn ($q) => $q->orderBy('id'), 'members.user']);

        return collect([$group->user, ...$group->members->pluck('user')])->filter();
    }

    public function departedContributors(PlaceList $group): array
    {
        return User::onlyTrashed()
            ->whereIn('id', $group->items()->select('added_by_user_id'))
            ->pluck('id')
            ->all();
    }

    private function oldestMember(PlaceList $group, UserQueryBuilder $among): ?PlaceListMember
    {
        return $group->members()->whereIn('user_id', $among->select('id'))->orderBy('id')->first();
    }

    private function groups(): PlaceListQueryBuilder
    {
        return PlaceList::query()->where('is_group', true);
    }
}

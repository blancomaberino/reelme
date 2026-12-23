<?php

namespace App\Repositories\Eloquent;

use App\Models\User;
use App\Models\UserBlock;
use App\Repositories\Contracts\UserBlockRepository;
use Illuminate\Support\Collection;

final class EloquentUserBlockRepository implements UserBlockRepository
{
    public function record(User $blocker, User $blocked): void
    {
        // `insertOrIgnore`, NOT create-and-catch. In Postgres a constraint
        // violation ABORTS the surrounding transaction: every statement after
        // the catch fails with 25P02, so the "idempotent" path took the whole
        // request down with a 500. ON CONFLICT DO NOTHING does not raise on a
        // repeated block, so there is nothing to recover from.
        UserBlock::query()->insertOrIgnore([
            'blocker_id' => $blocker->id,
            'blocked_id' => $blocked->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function lift(User $blocker, User $blocked): void
    {
        UserBlock::query()
            ->where('blocker_id', $blocker->id)
            ->where('blocked_id', $blocked->id)
            ->delete();
    }

    public function existsBetween(int $userId, int $otherId): bool
    {
        return UserBlock::query()
            ->where(fn ($q) => $q->where('blocker_id', $userId)->where('blocked_id', $otherId))
            ->orWhere(fn ($q) => $q->where('blocker_id', $otherId)->where('blocked_id', $userId))
            ->exists();
    }

    public function idsBlockedEitherWay(int $userId): array
    {
        return UserBlock::query()
            ->where('blocker_id', $userId)
            ->pluck('blocked_id')
            ->merge(UserBlock::query()->where('blocked_id', $userId)->pluck('blocker_id'))
            ->unique()
            ->values()
            ->all();
    }

    public function accountsBlockedBy(User $blocker): Collection
    {
        // Ordered by when the BLOCK happened, not by the target's user id: on the
        // one screen whose job is "find the person I just blocked", account age
        // is the wrong order.
        return User::query()
            ->join('user_blocks', 'user_blocks.blocked_id', '=', 'users.id')
            ->where('user_blocks.blocker_id', $blocker->id)
            ->orderByDesc('user_blocks.created_at')
            ->orderByDesc('user_blocks.id')
            ->select('users.*')
            ->get();
    }
}

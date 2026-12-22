<?php

namespace App\Services\Moderation;

use App\Models\User;
use App\Services\Lists\GroupMembership;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Ban an account: revoke every token, pass on the groups it owns, soft-delete.
 *
 * A ban has no grace period and no purge, so a group left with a banned owner
 * would never have one again. Lifting the ban does not give groups back; the
 * account is still a member of them.
 */
class BanUser
{
    public function __construct(private readonly GroupMembership $groups) {}

    public function handle(User $user): void
    {
        DB::transaction(function () use ($user): void {
            // First: it waits its turn, and must hold nothing a purge needs meanwhile.
            $this->groups->handOver($user);
            $user->tokens()->delete();
            // Off the search index only once it is committed, and guarded: a search
            // outage must not undo a ban, nor hold the groups' locks meanwhile.
            User::withoutSyncingToSearch(fn () => $user->delete());
            DB::afterCommit(fn () => $this->unindex($user));
        });
    }

    private function unindex(User $user): void
    {
        try {
            $user->unsearchable();
        } catch (\Throwable $e) {
            Log::warning('ban.unsearchable_failed', ['user_id' => $user->id, 'reason' => $e->getMessage()]);
        }
    }
}

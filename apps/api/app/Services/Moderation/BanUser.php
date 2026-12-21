<?php

namespace App\Services\Moderation;

use App\Models\User;
use App\Services\Lists\GroupMembership;
use Illuminate\Support\Facades\DB;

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
            $user->tokens()->delete();
            $this->groups->handOver($user);
            $user->delete();
        });
    }
}

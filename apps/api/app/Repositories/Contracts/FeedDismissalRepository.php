<?php

namespace App\Repositories\Contracts;

use App\Models\FeedDismissal;
use App\Models\Share;
use App\Models\User;

/** Shares a user has hidden from their own feed. */
interface FeedDismissalRepository
{
    /** Hiding twice keeps one row; `wasRecentlyCreated` tells which call this was. */
    public function hide(User $viewer, int $shareId): FeedDismissal;

    /** Nobody else's dismissal, and none of this user's others, is touched. */
    public function unhide(User $viewer, Share $share): void;
}

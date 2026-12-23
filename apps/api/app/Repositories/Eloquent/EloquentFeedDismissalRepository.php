<?php

namespace App\Repositories\Eloquent;

use App\Models\FeedDismissal;
use App\Models\Share;
use App\Models\User;
use App\Repositories\Contracts\FeedDismissalRepository;

final class EloquentFeedDismissalRepository implements FeedDismissalRepository
{
    public function hide(User $viewer, int $shareId): FeedDismissal
    {
        return FeedDismissal::query()->firstOrCreate([
            'user_id' => $viewer->id,
            'share_id' => $shareId,
        ]);
    }

    public function unhide(User $viewer, Share $share): void
    {
        FeedDismissal::query()
            ->where('user_id', $viewer->id)
            ->where('share_id', $share->id)
            ->delete();
    }
}

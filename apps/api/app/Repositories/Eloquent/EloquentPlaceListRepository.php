<?php

namespace App\Repositories\Eloquent;

use App\Models\PlaceList;
use App\Models\User;
use App\Repositories\Contracts\PlaceListRepository;
use Illuminate\Support\Collection;

final class EloquentPlaceListRepository implements PlaceListRepository
{
    public function publicOf(User $owner): Collection
    {
        return PlaceList::query()
            ->where('user_id', $owner->id)
            ->where('is_public', true)
            ->withCount('items')
            ->with('user')
            ->orderByDesc('updated_at')
            ->limit(100)
            ->get();
    }
}

<?php

namespace App\Repositories\Eloquent;

use App\Models\HiddenPlace;
use App\Repositories\Contracts\HiddenPlaceRepository;

final class EloquentHiddenPlaceRepository implements HiddenPlaceRepository
{
    public function unhide(int $userId, array $placeIds): void
    {
        HiddenPlace::query()->where('user_id', $userId)->whereIn('place_id', $placeIds)->delete();
    }
}

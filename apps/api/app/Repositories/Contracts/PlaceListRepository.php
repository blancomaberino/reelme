<?php

namespace App\Repositories\Contracts;

use App\Models\PlaceList;
use App\Models\User;
use Illuminate\Support\Collection;

interface PlaceListRepository
{
    /**
     * A user's public lists, last updated first, with item counts and owner.
     * At most 100: the rest are not reachable from a profile.
     *
     * @return Collection<int, PlaceList>
     */
    public function publicOf(User $owner): Collection;
}

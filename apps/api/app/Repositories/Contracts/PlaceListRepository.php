<?php

namespace App\Repositories\Contracts;

use App\Models\PlaceList;
use App\Models\User;
use Illuminate\Support\Collection;

interface PlaceListRepository
{
    /**
     * A user's public lists, last updated first, with item counts and owner.
     * At most 100: the owner's own lists screen is the one that pages.
     *
     * @return Collection<int, PlaceList>
     */
    public function publicOf(User $owner): Collection;
}

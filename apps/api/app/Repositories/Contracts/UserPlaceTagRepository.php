<?php

namespace App\Repositories\Contracts;

use App\Models\Place;
use App\Models\User;
use App\Models\UserPlaceTag;
use Illuminate\Support\Collection;

/** The private labels a person pins to a place. Nobody else ever reads them. */
interface UserPlaceTagRepository
{
    /**
     * Newest first.
     *
     * @return Collection<int, UserPlaceTag>
     */
    public function pinnedBy(User $owner, Place $place): Collection;

    /**
     * False when they had it already. Upper and lower case are the same label, and
     * the first spelling stays.
     */
    public function pin(User $owner, Place $place, string $label): bool;

    /** False, and nothing removed, when the tag is not theirs or not on this place. */
    public function unpin(User $owner, Place $place, UserPlaceTag $tag): bool;
}

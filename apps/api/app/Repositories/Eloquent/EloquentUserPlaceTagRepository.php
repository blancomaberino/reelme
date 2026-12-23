<?php

namespace App\Repositories\Eloquent;

use App\Models\Place;
use App\Models\User;
use App\Models\UserPlaceTag;
use App\Repositories\Contracts\UserPlaceTagRepository;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

final class EloquentUserPlaceTagRepository implements UserPlaceTagRepository
{
    public function pinnedBy(User $owner, Place $place): Collection
    {
        return $this->ownedAt($owner, $place)->orderByDesc('id')->get();
    }

    public function pin(User $owner, Place $place, string $label): bool
    {
        // One statement: the unique index already folds upper and lower case, and a
        // repeat raises nothing that would abort a transaction the caller has open.
        return UserPlaceTag::query()->insertOrIgnore([
            'user_id' => $owner->id,
            'place_id' => $place->id,
            'label' => $label,
            'created_at' => now(),
            'updated_at' => now(),
        ]) > 0;
    }

    public function unpin(User $owner, Place $place, UserPlaceTag $tag): bool
    {
        return $this->ownedAt($owner, $place)->whereKey($tag->id)->delete() > 0;
    }

    /** @return HasMany<UserPlaceTag, Place> */
    private function ownedAt(User $owner, Place $place): HasMany
    {
        return $place->userPlaceTags()->where('user_id', $owner->id);
    }
}

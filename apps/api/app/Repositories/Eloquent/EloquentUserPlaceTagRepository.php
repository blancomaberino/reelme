<?php

namespace App\Repositories\Eloquent;

use App\Models\Place;
use App\Models\User;
use App\Models\UserPlaceTag;
use App\Repositories\Contracts\UserPlaceTagRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class EloquentUserPlaceTagRepository implements UserPlaceTagRepository
{
    public function of(User $owner, Place $place): Collection
    {
        return $this->pinned($owner, $place)->orderByDesc('id')->get();
    }

    public function pin(User $owner, Place $place, string $label): bool
    {
        if ($this->pinned($owner, $place)->whereRaw('lower(label) = lower(?)', [$label])->exists()) {
            return false;
        }

        // Neither owner nor place can be mass-assigned.
        $tag = new UserPlaceTag(['label' => $label]);
        $tag->user_id = $owner->id;
        $tag->place_id = $place->id;

        try {
            // In its own transaction, so losing a race to the same label undoes
            // this insert only and not whatever the caller has open.
            DB::transaction(fn () => $tag->save());
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    public function unpin(User $owner, Place $place, UserPlaceTag $tag): bool
    {
        return $this->pinned($owner, $place)->whereKey($tag->id)->delete() > 0;
    }

    /** @return Builder<UserPlaceTag> */
    private function pinned(User $owner, Place $place): Builder
    {
        return UserPlaceTag::query()->where('user_id', $owner->id)->where('place_id', $place->id);
    }
}

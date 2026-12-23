<?php

namespace App\Models\Builders;

use App\Models\PlaceList;
use App\Models\PlaceListMember;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * @extends Builder<PlaceList>
 */
class PlaceListQueryBuilder extends Builder
{
    /** Lists this user can open: their own, plus the groups they joined. */
    public function accessibleBy(User $user): self
    {
        // One id set rather than an OR over a correlated EXISTS, which no index can
        // serve: each half here has its own.
        return $this->whereIn('place_lists.id', PlaceList::query()->select('id')->where('user_id', $user->id)
            ->union(PlaceListMember::query()->select('place_list_id')->where('user_id', $user->id)
                ->whereHas('list', fn ($q) => $q->where('is_group', true))));
    }

    /**
     * The numbers an index row shows. For a group both are what ONE viewer would
     * count on opening it: only places they can see, only people they can see.
     *
     * @param  list<int>  $invisible  people hidden from that viewer
     */
    public function withIndexCounts(array $invisible): self
    {
        return $this
            ->withCount([
                'items' => fn ($q) => $q->where(fn ($w) => $w
                    ->whereRaw('not place_lists.is_group')
                    ->orWhereHas('place', function ($p): void {
                        /** @var PlaceQueryBuilder $p */
                        $p->publiclyVisible();
                    })),
                'members as others_count' => fn ($q) => $q->whereNotIn('user_id', $invisible)->whereHas('user'),
            ])
            ->withExists(['user as owner_visible' => fn ($q) => $q->whereNotIn('users.id', $invisible)]);
    }
}

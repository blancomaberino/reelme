<?php

namespace App\Repositories\Contracts;

use App\Models\Place;
use App\Models\User;
use App\Support\Places\Nearby;
use App\Support\Places\PlaceFilters;
use App\Support\Places\PlaceOrder;
use App\Support\Places\PlaceScope;
use Illuminate\Support\Collection;

/**
 * The places people can see, as cards: enough for a row, with the point as `lat`
 * and `lng`. Hidden, removed and merged ones never come out of here.
 */
interface PlaceRepository
{
    /**
     * Everybody's. With a point, only those around it, each with its `distance` in
     * metres; an order by distance is from that same point.
     *
     * @return Collection<int, Place>
     */
    public function browse(PlaceFilters $filters, ?Nearby $nearby, PlaceOrder $order, int $take): Collection;

    /**
     * Somebody's, each with its poster and whether it has an offer now.
     *
     * @return Collection<int, Place>
     */
    public function listed(PlaceScope $scope, PlaceFilters $filters, PlaceOrder $order, int $take): Collection;

    /**
     * What this person shared or saved: as {@see listed()}, and how each is theirs, in
     * `mine_share_id` (their latest published share, if any) and `mine_saved`.
     *
     * @return Collection<int, Place>
     */
    public function collectionOf(User $user, PlaceFilters $filters, PlaceOrder $order, int $take): Collection;

    /** How many there are, giving up at `$limit`. */
    public function countUpTo(PlaceScope $scope, int $limit): int;

    /**
     * The countries and types found in the whole of a person's collection.
     *
     * @return array{countries: list<string>, types: list<string>}
     */
    public function facetsOf(User $user): array;
}

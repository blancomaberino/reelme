<?php

namespace App\Repositories\Contracts;

use App\Models\CardDiscount;
use App\Models\Place;
use App\Services\Places\Discounts\CatalogDiscount;
use Closure;
use Illuminate\Database\Eloquent\Collection;

/** The card discounts imported from Divicuenta and the places they apply at. */
interface CardDiscountRepository
{
    /**
     * Everything imported, for matching: running or not, since dates are checked when shown.
     *
     * @return Collection<int, CardDiscount>
     */
    public function catalog(): Collection;

    /**
     * How many have points, and how many each issuer has.
     *
     * @return array{located: int, issuers: array<string, int>}
     */
    public function catalogCounts(): array;

    /**
     * Make the stored list this one, then give every place that could have a
     * discount the ones `$match` picks for it. All or nothing: readers see the old
     * list with its places until the new one is complete.
     *
     * @param  list<CatalogDiscount>  $discounts
     * @param  Closure(Place, array{lat: float, lng: float}, Collection<int, CardDiscount>): list<int>  $match
     * @return array{places: int, assigned: int} Places looked at, and places left with a discount.
     */
    public function replaceCatalog(array $discounts, Closure $match): array;

    /**
     * Replace one place's discounts with those `$match` picks, reading the place
     * under a lock so two runs cannot interleave. Does nothing for a place that is gone.
     *
     * @param  Closure(Place, array{lat: float, lng: float}, Collection<int, CardDiscount>): list<int>  $match
     */
    public function reassign(int $placeId, Closure $match): void;

    /** Load the discounts running today onto a place, as `cardDiscounts`. */
    public function loadCurrentFor(Place $place): void;

    /** @return list<array{card: string, count: int}> The cards with a discount somewhere visible, by how many places. */
    public function cardFacet(int $limit): array;
}

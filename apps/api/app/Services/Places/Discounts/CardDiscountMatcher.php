<?php

namespace App\Services\Places\Discounts;

use App\Models\CardDiscount;
use App\Models\Place;
use WeakMap;

/**
 * Which discounts apply at a place. Reads nothing but what it is given.
 *
 * A wrong match sends somebody to a till for a discount that is refused, so when
 * in doubt there is none:
 *  - a discount whose shops are on the map needs one of them at the place's spot
 *    and a name that agrees;
 *  - one that only names departments needs the same name in that department, and
 *    in the same neighbourhood when the merchant's name has one;
 *  - one that says neither is never given.
 */
class CardDiscountMatcher
{
    /** @var WeakMap<CardDiscount, VenueName> Names already split, since a sync asks about every place. */
    private WeakMap $names;

    public function __construct()
    {
        $this->names = new WeakMap;
    }

    /**
     * @param  array{lat: float, lng: float}  $point  where the place is
     * @param  iterable<CardDiscount>  $catalog
     * @return list<int>
     */
    public function match(Place $place, array $point, iterable $catalog): array
    {
        if (! in_array($place->country_code, Place::DISCOUNT_COUNTRIES, true)) {
            return [];
        }

        $name = VenueName::of($place->name);
        $department = $place->country_code === 'UY' ? Departments::of($place->region, $place->city) : null;
        $radius = (float) config('places.card_discounts.catalog.radius_meters');

        $same = [];
        $overlapping = [];
        foreach ($catalog as $discount) {
            $merchant = $this->names[$discount] ??= VenueName::of($discount->merchant);
            $isSame = $name->sameAs($merchant);
            if ((! $isSame && ! $name->overlaps($merchant)) || $name->conflictsWith($merchant)) {
                continue;
            }

            $distance = $this->nearest($point, $discount->points);
            if ($distance !== null && $distance <= $radius) {
                if ($isSame) {
                    $same[] = $discount->id;
                } else {
                    $overlapping[implode(' ', $merchant->words)][] = ['id' => $discount->id, 'distance' => $distance];
                }

                continue;
            }

            $knowsEveryShop = $discount->points !== [] && ! $discount->points_incomplete;
            if ($isSame && ! $knowsEveryShop && $department !== null
                && in_array($department, $discount->departments, true)
                && $name->isInAreasOf($merchant, $place->city)) {
                $same[] = $discount->id;
            }
        }

        if ($same !== [] || $overlapping === []) {
            return $same;
        }

        // A place is one venue. When its name overlaps several merchants at the
        // same spot, only the nearest one's discounts are its own.
        usort($overlapping, fn (array $a, array $b) => min(array_column($a, 'distance')) <=> min(array_column($b, 'distance')));

        return array_column($overlapping[0], 'id');
    }

    /**
     * @param  array{lat: float, lng: float}  $from
     * @param  list<array{lat: float, lng: float}>  $points
     */
    private function nearest(array $from, array $points): ?float
    {
        $nearest = null;
        foreach ($points as $point) {
            // Flat-earth metres: exact enough across the hundred or so that matter.
            $north = ($point['lat'] - $from['lat']) * 111_320;
            $east = ($point['lng'] - $from['lng']) * 111_320 * cos(deg2rad($from['lat']));
            $metres = hypot($north, $east);
            $nearest = $nearest === null ? $metres : min($nearest, $metres);
        }

        return $nearest;
    }
}

<?php

namespace App\Support\Places;

/** Within so many metres of a point. */
final readonly class Nearby
{
    /** Going on from a page sorted by distance is exact up to here: see `PlaceQueryBuilder::nearestFirst()`. */
    public const MAX_METRES = 50_000;

    /**
     * @param  array{lat: float, lng: float}  $point
     */
    public function __construct(
        public array $point,
        public int $metres,
    ) {}
}

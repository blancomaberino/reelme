<?php

namespace App\Support\Places;

/** Within so many metres of a point. */
final readonly class Nearby
{
    /**
     * @param  array{lat: float, lng: float}  $point
     */
    public function __construct(
        public array $point,
        public int $metres,
    ) {}
}

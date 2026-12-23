<?php

namespace App\Support\Places;

/** The places a map is asked for: whose, narrowed by what, inside which edges. */
final readonly class MapArea
{
    public function __construct(
        public float $west,
        public float $south,
        public float $east,
        public float $north,
        public PlaceScope $scope,
        public PlaceFilters $filters,
    ) {}

    /** Degrees across, the longer way. */
    public function span(): float
    {
        return max($this->east - $this->west, $this->north - $this->south);
    }
}

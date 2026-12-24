<?php

namespace App\Repositories\Contracts;

use App\Models\Place;
use App\Support\Places\MapArea;
use Illuminate\Support\Collection;
use stdClass;

/**
 * The places people can see, as points of a map. A pin comes with what a map draws:
 * its card, poster, influencer and tags, whether it has an offer now, and its
 * `distance` in metres when there is somewhere to measure from.
 */
interface PlaceMapRepository
{
    public function countIn(MapArea $area): int;

    /**
     * The most shared first.
     *
     * @param  array{lat: float, lng: float}|null  $near
     * @return Collection<int, Place>
     */
    public function pinsIn(MapArea $area, ?array $near, int $take): Collection;

    /**
     * The area cut into squares of `$cell` degrees, the fullest first: `cell_x`,
     * `cell_y`, `count`, the id of one of its places in `sample_id`, the centre in
     * `lat` and `lng`, and its edges in `min_lng`, `min_lat`, `max_lng` and `max_lat`.
     *
     * @return list<stdClass>
     */
    public function cellsIn(MapArea $area, float $cell, int $take): array;

    /**
     * @param  list<int>  $ids
     * @param  array{lat: float, lng: float}|null  $near
     * @return Collection<int, Place>
     */
    public function pins(array $ids, ?array $near): Collection;
}

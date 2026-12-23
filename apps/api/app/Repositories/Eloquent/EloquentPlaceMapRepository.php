<?php

namespace App\Repositories\Eloquent;

use App\Models\Builders\PlaceQueryBuilder;
use App\Models\Place;
use App\Repositories\Contracts\PlaceMapRepository;
use App\Support\Places\MapArea;
use App\Support\Places\PlaceScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class EloquentPlaceMapRepository implements PlaceMapRepository
{
    public function countIn(MapArea $area): int
    {
        return $this->inside($area)->count();
    }

    public function pinsIn(MapArea $area, ?array $near, int $take): Collection
    {
        return $this->drawn($this->inside($area), $near)
            ->orderByDesc('shares_count')
            ->limit($take)
            ->get();
    }

    public function cellsIn(MapArea $area, float $cell, int $take): array
    {
        $inside = $this->inside($area)->select('id')->selectRaw('location::geometry AS geom');

        return DB::select(
            "WITH in_bbox AS ({$inside->toSql()})
             SELECT ST_X(ST_SnapToGrid(geom, ?)) AS cell_x,
                    ST_Y(ST_SnapToGrid(geom, ?)) AS cell_y,
                    count(*) AS count,
                    min(id) AS sample_id,
                    ST_Y(ST_Centroid(ST_Collect(geom))) AS lat,
                    ST_X(ST_Centroid(ST_Collect(geom))) AS lng,
                    ST_XMin(ST_Extent(geom)) AS min_lng,
                    ST_YMin(ST_Extent(geom)) AS min_lat,
                    ST_XMax(ST_Extent(geom)) AS max_lng,
                    ST_YMax(ST_Extent(geom)) AS max_lat
             FROM in_bbox
             GROUP BY cell_x, cell_y
             ORDER BY count DESC
             LIMIT ?",
            [...$inside->getBindings(), $cell, $cell, $take],
        );
    }

    public function pins(array $ids, ?array $near): Collection
    {
        return $this->drawn(Place::query()->within(PlaceScope::everybody())->whereIn('id', $ids), $near)->get();
    }

    private function inside(MapArea $area): PlaceQueryBuilder
    {
        // On the sphere a box too wide is an invalid polygon: PostGIS fails, or answers
        // nothing. A list's own rows already bound the answer, so there the box is
        // compared flat, where any width is a plain rectangle and the index is not needed.
        $box = $area->scope->list === null
            ? 'location && ST_MakeEnvelope(?, ?, ?, ?, 4326)::geography'
            : 'location::geometry && ST_MakeEnvelope(?, ?, ?, ?, 4326)';

        return Place::query()
            ->within($area->scope)
            ->whereRaw($box, [$area->west, $area->south, $area->east, $area->north])
            ->matching($area->filters);
    }

    /**
     * Everything a pin shows. One place for both kinds of map, so a field added to a
     * pin cannot be missing from half of them.
     *
     * @param  array{lat: float, lng: float}|null  $near
     */
    private function drawn(PlaceQueryBuilder $places, ?array $near): PlaceQueryBuilder
    {
        $places->selectSummary();

        // After the select, which would replace it. Measured once per row by the
        // database, not per pin in PHP.
        if ($near !== null) {
            $places->withDistanceFrom($near);
        }

        return $places
            ->withPoster(['influencer'])
            ->with([
                'tags' => fn ($q) => $q->select(['tags.id', 'tags.slug'])->orderByDesc('place_tag.confidence')->orderBy('slug'),
            ])
            ->withActiveOfferFlag();
    }
}

<?php

namespace App\Services\Map;

use App\Http\ApiResponse;
use App\Http\Requests\MapPlacesRequest;
use App\Http\Resources\Concerns\ResolvesThumbnail;
use App\Models\Place;
use App\Repositories\Contracts\PlaceMapRepository;
use App\Support\Places\MapArea;
use App\Support\Places\PlaceScope;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * Viewport → pins/clusters engine (extracted from MapController for T-036 so
 * the profile/influencer public maps answer with the exact same shape).
 * Below zoom 15 points are grid-clustered (`ST_SnapToGrid`); at/above 15 raw pins
 * are returned. Whose places they are is the caller's to say, in a {@see PlaceScope}.
 */
class MapViewport
{
    use ResolvesThumbnail;

    private const CLUSTER_ZOOM_CUTOFF = 15;

    private const PIN_CAP = 300;

    /** Max grid cells returned (biggest clusters first) — bounds an oversized-bbox request. */
    private const CELL_CAP = 400;

    /** Cells ≈ 60–80px: cell = 360 / (2^zoom * k). */
    private const GRID_K = 3;

    /** Widest box, in degrees each way, when nothing but the box bounds the answer. */
    private const MAX_SPAN = 90;

    public function __construct(private readonly PlaceMapRepository $places) {}

    public function respond(MapPlacesRequest $request, PlaceScope $scope): JsonResponse
    {
        // One clock for the count, the rows and each pin's open or closed. With one
        // each, a request that crossed a minute could count a place it left out.
        $at = now();
        $area = new MapArea(
            (float) $request->validated('minLng'),
            (float) $request->validated('minLat'),
            (float) $request->validated('maxLng'),
            (float) $request->validated('maxLat'),
            $scope,
            $request->filters($at),
        );

        // Keeps one request from reading the whole table. The places of one list can be
        // oceans apart.
        if (! $scope->boundsItself() && $area->span() > self::MAX_SPAN) {
            throw ValidationException::withMessages(['bbox' => 'The viewport is too large; zoom in.']);
        }

        $zoom = (int) $request->validated('zoom');
        $near = $request->nearPoint();

        return $zoom >= self::CLUSTER_ZOOM_CUTOFF
            ? $this->pinsResponse($area, $near, $zoom, $at)
            : $this->clusteredResponse($area, $near, $zoom, $at);
    }

    /**
     * @param  array{lat: float, lng: float}|null  $near
     */
    private function pinsResponse(MapArea $area, ?array $near, int $zoom, CarbonInterface $at): JsonResponse
    {
        $places = $this->places->pinsIn($area, $near, self::PIN_CAP + 1);

        $truncated = $places->count() > self::PIN_CAP;
        $pins = $places->take(self::PIN_CAP)->map(fn (Place $p) => $this->pin($p, $near, $at))->all();

        return ApiResponse::item(['pins' => $pins, 'clusters' => []], array_filter([
            'zoom' => $zoom,
            // Counted apart only when they did not all fit.
            'total_in_bbox' => $truncated ? $this->places->countIn($area) : $places->count(),
            'clustered' => false,
            'truncated' => $truncated ?: null,
        ], fn ($v) => $v !== null));
    }

    /**
     * @param  array{lat: float, lng: float}|null  $near
     */
    private function clusteredResponse(MapArea $area, ?array $near, int $zoom, CarbonInterface $at): JsonResponse
    {
        $cell = 360.0 / ((2 ** $zoom) * self::GRID_K);
        $rows = $this->places->cellsIn($area, $cell, self::CELL_CAP + 1);

        $truncated = count($rows) > self::CELL_CAP;
        $total = $truncated ? $this->places->countIn($area) : (int) array_sum(array_column($rows, 'count'));
        $rows = array_slice($rows, 0, self::CELL_CAP);

        // Singleton cells become real pins (fetch their attributes); multi-place
        // cells become clusters.
        $singletonIds = [];
        $clusters = [];
        foreach ($rows as $row) {
            if ((int) $row->count === 1) {
                $singletonIds[] = (int) $row->sample_id;

                continue;
            }
            $cellX = (int) floor(((float) $row->cell_x) / $cell);
            $cellY = (int) floor(((float) $row->cell_y) / $cell);
            $clusters[] = [
                'type' => 'cluster',
                'cluster_id' => "{$zoom}:{$cellX}:{$cellY}",
                'lat' => round((float) $row->lat, 6),
                'lng' => round((float) $row->lng, 6),
                'count' => (int) $row->count,
                'expand' => ['bbox' => [
                    round((float) $row->min_lng, 6), round((float) $row->min_lat, 6),
                    round((float) $row->max_lng, 6), round((float) $row->max_lat, 6),
                ]],
            ];
        }

        // Measured from the same point as the pins of a closer map.
        $pins = $singletonIds === []
            ? []
            : $this->places->pins($singletonIds, $near)->map(fn (Place $p) => $this->pin($p, $near, $at))->all();

        return ApiResponse::item(['pins' => $pins, 'clusters' => $clusters], array_filter([
            'zoom' => $zoom,
            'total_in_bbox' => $total,
            'clustered' => true,
            'truncated' => $truncated ?: null,
        ], fn ($v) => $v !== null));
    }

    /**
     * @param  array{lat: float, lng: float}|null  $near  the viewer's position
     * @param  \DateTimeInterface  $at  ONE clock reading for the whole response,
     *                                  required rather than defaulted so the
     *                                  invariant is the signature's rather than a
     *                                  comment's. A bare `now()` per pin lets a
     *                                  300-pin map served across a minute
     *                                  boundary report two venues with identical
     *                                  hours as one open and one closed.
     * @return array<string, mixed>
     */
    private function pin(Place $place, ?array $near, \DateTimeInterface $at): array
    {
        $sourcePost = $place->primarySource?->sourcePost;
        $influencer = $sourcePost?->influencer;

        return [
            'type' => 'place',
            'id' => (string) $place->id,
            'name' => $place->name,
            'lat' => round((float) $place->getAttribute('lat'), 6),
            'lng' => round((float) $place->getAttribute('lng'), 6),
            'category' => $place->cuisine_primary,
            'city' => $place->city,
            'price_range' => $place->price_range,
            'status' => $place->status->value,
            'tags' => $place->tags->pluck('slug')->take(8)->values()->all(),
            'source_count' => $place->shares_count,
            'has_active_offer' => (bool) $place->getAttribute('has_active_offer'),
            // Marker photo: a curated place-owned picture (T-084) wins — the
            // marker thumbnail, else the main image — over the primary reel's
            // poster (T-070), which still draws the Google-style photo marker when
            // the place has no picture of its own. Null when neither exists.
            'thumbnail_url' => $place->thumbnail_url ?? $place->image_url ?? $this->resolveThumbnail($sourcePost),
            'top_influencer' => $influencer === null ? null : [
                'handle' => $influencer->handle,
                'display_name' => $influencer->display_name,
            ],
            // UNCONDITIONAL, unlike `distance_m`, and the asymmetry is the point:
            // open-or-closed is a fact about the VENUE — its periods, its own
            // timezone, the clock — and nothing about the viewer. Gating it on
            // `near` (as this first did) meant a user who declined location saw
            // no open/closed cue on any pin, while `/places`, `/search`, the feed
            // and every list showed one for the same restaurants. Two surfaces
            // disagreeing about a fact neither viewer influences.
            //
            // Null whenever the answer is not KNOWABLE — no structured periods,
            // or no timezone — and never a fabricated "closed" (T-155).
            'open_state' => $place->openState($at),
            // Appended, so the identity fields stay first and a reader sees the
            // viewer-relative field as the addition it is.
            //
            // ABSENT without a viewer position — not 0. Zero is a real distance
            // ("you are standing in it"), so a default is indistinguishable from
            // the truth. Same 1-decimal precision as {@see PlaceSummaryResource}:
            // one key name must not mean two shapes, and the client re-rounds by
            // magnitude, so an int here and a float there put the same restaurant
            // in two different kilometre buckets.
            ...($near === null ? [] : [
                'distance_m' => round((float) $place->getAttribute('distance'), 1),
            ]),
        ];
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Http\ApiResponse;
use App\Http\Requests\PlaceListingRequest;
use App\Http\Resources\PlaceSummaryResource;
use App\Models\Place;
use App\Support\KeysetCursor;
use App\Support\KeysetPage;
use App\Support\Places\PlaceFilters;
use App\Support\Places\PlaceOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

/** A page of place cards, for every listing: only which places it asks for differs. */
trait PaginatesPlaces
{
    /**
     * My places, a person's or an influencer's: the same filters and orders, and
     * cursors that work on any of the three.
     *
     * @param  callable(PlaceFilters, PlaceOrder, int): Collection<int, Place>  $places
     */
    protected function placeListResponse(PlaceListingRequest $request, callable $places): JsonResponse
    {
        $filters = $request->filters(now());

        return $this->placesPage(
            PlaceOrder::by($request->sort()),
            'my-places-',
            $request->validated('cursor'),
            $request->limit(),
            fn (PlaceOrder $order, int $take) => $places($filters, $order, $take),
        );
    }

    /**
     * @param  string  $prefix  with the order's name, what the cursor is good for: another order is a 422
     * @param  callable(PlaceOrder, int): Collection<int, Place>  $places
     */
    protected function placesPage(PlaceOrder $order, string $prefix, ?string $cursor, int $limit, callable $places): JsonResponse
    {
        $namespace = $prefix.$order->name;
        $from = $order->after(KeysetCursor::decode($cursor, $namespace, 2));

        $page = KeysetPage::fetch($limit, $namespace, $order->keysOf(...), fn (int $take) => $places($from, $take));

        return ApiResponse::page(PlaceSummaryResource::collection($page->items), $page);
    }
}

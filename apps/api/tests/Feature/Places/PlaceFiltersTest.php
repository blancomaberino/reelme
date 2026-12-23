<?php

use App\Http\Requests\MapPlacesRequest;
use App\Http\Requests\PlaceIndexRequest;
use App\Http\Requests\PlaceListingRequest;
use App\Models\Place;
use App\Support\Places\PlaceFilters;

/**
 * A filter a surface accepts and then ignores answers 200 with the wrong places.
 * The two ends of it: from the request to `PlaceFilters`, and from there to the query.
 */
it('reads every filter a request accepts into its filters', function (string $class, array $query, array $filters) {
    $at = now();
    $empty = (array) new PlaceFilters;

    $read = function (array $query) use ($class, $at): array {
        $request = $class::create('/', 'GET', $query)->setContainer(app())->setRedirector(app('redirect'));
        $request->validateResolved();

        return (array) $request->filters($at);
    };

    // What a request takes besides filters: how to page, sort and measure, and whose.
    $others = ['sort', 'limit', 'cursor', 'near', 'nearLat', 'nearLng', 'radius_m', 'bbox', 'minLng', 'minLat',
        'maxLng', 'maxLat', 'zoom', 'filter', 'list'];
    $accepted = array_filter(array_keys((new $class)->rules()), fn (string $key) => ! str_contains($key, '.') && ! in_array($key, $others, true));
    expect(array_keys($filters))->toEqualCanonicalizing(array_values($accepted));

    expect($read($query))->toEqual($empty);
    foreach ($filters as $parameter => [$value, $field, $expected]) {
        $changed = array_filter($read([...$query, $parameter => $value]), fn ($got, $key) => $got != $empty[$key], ARRAY_FILTER_USE_BOTH);
        expect($changed)->toEqual([$field => $expected === 'now' ? $at : $expected], $parameter);
    }
})->with([
    'index' => [PlaceIndexRequest::class, ['near' => '1,1'], [
        'q' => ['bar', 'name', 'bar'], 'tags' => [['a'], 'tags', ['a']], 'card' => ['Visa', 'card', 'Visa'],
        'cards' => [['Visa'], 'cards', ['Visa']], 'dish' => ['pasta', 'dish', 'pasta'], 'open_now' => ['1', 'openAt', 'now'],
        'influencer_id' => ['7', 'influencerId', 7],
    ]],
    'listing' => [PlaceListingRequest::class, [], [
        'q' => ['bar', 'name', 'bar'], 'country' => ['uy', 'country', 'UY'], 'type' => ['thai', 'cuisine', 'thai'],
        'dish' => ['pasta', 'dish', 'pasta'], 'tags' => [['a'], 'tags', ['a']], 'open_now' => ['1', 'openAt', 'now'],
        'has_offers' => ['1', 'withOffer', true],
    ]],
    'map' => [MapPlacesRequest::class, ['bbox' => '0,0,1,1', 'zoom' => 5], [
        'cuisine' => ['thai', 'cuisine', 'thai'], 'price_range' => ['2', 'priceRange', 2], 'card' => ['Visa', 'card', 'Visa'],
        'cards' => [['Visa'], 'cards', ['Visa']], 'dish' => ['pasta', 'dish', 'pasta'], 'open_now' => ['1', 'openAt', 'now'],
        'tags' => [['a'], 'tags', ['a']],
    ]],
]);

it('applies every filter there is', function () {
    $values = ['name' => 'bar', 'country' => 'UY', 'cuisine' => 'thai', 'priceRange' => 2, 'tags' => ['a'], 'card' => 'Visa',
        'cards' => ['Visa'], 'dish' => 'pasta', 'openAt' => now(), 'withOffer' => true, 'influencerId' => 7];
    expect(array_keys($values))->toBe(array_keys((array) new PlaceFilters));

    $unfiltered = Place::query()->matching(new PlaceFilters)->toSql();
    foreach ($values as $field => $value) {
        expect(Place::query()->matching(new PlaceFilters(...[$field => $value]))->toSql())->not->toBe($unfiltered, $field);
    }
});

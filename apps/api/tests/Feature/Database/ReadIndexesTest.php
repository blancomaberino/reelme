<?php

use App\Models\Place;
use App\Models\PlaceSource;
use App\Repositories\Contracts\CardDiscountRepository;
use App\Services\Feed\PublishedShareFeed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
| T-184: Postgres uses a partial index only when the query repeats its condition,
| and nothing else notices when one of the two changes. These run the queries the
| app runs and read their plans, with sequential scans priced out because a test
| table is too small to prefer any index.
*/

/** The plans of the queries $run makes. */
function plansOf(Closure $run): string
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $run();
    DB::disableQueryLog();
    $queries = DB::getQueryLog();
    DB::statement('SET LOCAL enable_seqscan = off');

    return collect($queries)
        ->flatMap(fn (array $q) => DB::select('EXPLAIN '.$q['query'], $q['bindings']))
        ->pluck('QUERY PLAN')->implode("\n");
}

it('reads the feed in the order of its index', function () {
    expect(plansOf(fn () => app(PublishedShareFeed::class)->everyone(null, null, 10)))
        ->toContain('shares_feed_index')->not->toContain('Sort');
});

it('finds the real discount in a snapshot that also has junk', function () {
    $source = PlaceSource::factory()->create(['extraction_snapshot_json' => ['discounts' => [null, 'itau', ['issuer' => 'itau', 'terms' => '10%']]]]);

    expect(Place::query()->withAnyPaymentCard(['itau'])->pluck('id')->all())->toBe([$source->place_id])
        ->and(app(CardDiscountRepository::class)->cardFacet(10))->toBe([['card' => 'itau', 'count' => 1]]);
});

it('finds card discounts through the index of the sources that have any', function (Closure $run) {
    expect(plansOf($run))->toContain('place_sources_with_discounts_index');
})->with([
    'filter' => [fn () => Place::query()->withAnyPaymentCard(['itau'])->get()],
    'facet' => [fn () => app(CardDiscountRepository::class)->cardFacet(10)],
]);

it('follows each foreign key a delete has to check', function (string $table, string $column) {
    expect(plansOf(fn () => DB::table($table)->where($column, 1)->get()))
        ->toContain("{$table}_{$column}_index");
})->with([
    ['place_sources', 'share_id'],
    ['place_sources', 'analysis_run_id'],
    ['shares', 'analysis_run_id'],
    ['shares', 'published_place_source_id'],
]);

it('stores and searches a snapshot whatever its discounts are', function (mixed $discounts) {
    PlaceSource::factory()->create(['extraction_snapshot_json' => ['discounts' => $discounts]]);

    expect(Place::query()->withAnyPaymentCard(['itau'])->count())->toBe(0)
        ->and(app(CardDiscountRepository::class)->cardFacet(10))->toBeEmpty();
})->with([
    'null' => [null], 'text' => ['itau'], 'number' => [3], 'object' => [['issuer' => 'itau']], 'empty' => [[]],
    'mixed' => [[null, 'itau', 3, ['issuer' => 'itau', 'terms' => '']]],
]);

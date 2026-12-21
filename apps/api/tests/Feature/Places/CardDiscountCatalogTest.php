<?php

use App\Jobs\MatchPlaceDiscounts;
use App\Models\CardDiscount;
use App\Models\Place;
use App\Models\PlaceMerge;
use App\Models\PlaceSource;
use App\Repositories\Contracts\CardDiscountRepository;
use App\Repositories\Eloquent\EloquentCardDiscountRepository;
use App\Services\Places\PlaceMerger;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

/*
| Card discounts imported from Divicuenta: reading the list, and giving each
| place in Uruguay the ones that are its own.
*/

const TROUVILLE = ['lat' => -34.9150, 'lng' => -56.1500];

beforeEach(function () {
    Cache::flush();
    config(['places.card_discounts.catalog.enabled' => true]);
    Http::preventStrayRequests();
});

/** @param array<string, mixed> $overrides */
function listedDiscount(array $overrides = []): array
{
    return $overrides + [
        'id' => fake()->uuid(),
        'issuer' => 'santander',
        'merchant' => 'Trouville',
        'title' => '25% con Platinum. 15% con crédito y débito.',
        'benefit' => 'percent',
        'rules' => [['tiers' => ['platinum'], 'value' => 25], ['kinds' => ['credito'], 'value' => 15]],
        'points' => [[TROUVILLE['lng'], TROUVILLE['lat']]],
        'placeCount' => 1,
        'departments' => ['Montevideo'],
        'kind' => 'gastronomia',
    ];
}

/** The list says this from now on. @param list<array<string, mixed>> $items */
function listSays(array $items): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(['www.divicuenta.com/*' => Http::response(['discounts' => $items])]);
}

/** @param list<array<string, mixed>> $items */
function syncList(array $items, bool $force = false): void
{
    listSays($items);
    test()->artisan('reelmap:discounts:sync', ['--force' => $force])->assertSuccessful();
}

/** @param array<string, mixed> $attributes */
function uruguayanPlace(string $name, array $attributes = [], array $at = TROUVILLE): Place
{
    return Place::factory()->active()->atPoint($at['lat'], $at['lng'])
        ->create($attributes + ['name' => $name, 'country_code' => 'UY', 'region' => 'Departamento de Montevideo', 'city' => 'Montevideo']);
}

/** A video said the place has a Santander discount. */
function mentionedInVideo(Place $place): Place
{
    PlaceSource::factory()->create([
        'place_id' => $place->id,
        'extraction_snapshot_json' => ['discounts' => [['issuer' => 'SANTANDER', 'terms' => '40% off', 'percent' => 40]]],
    ]);

    return $place;
}

/** @return list<array<string, mixed>> */
function shownDiscounts(Place $place): array
{
    return test()->getJson("/api/v1/places/{$place->slug}")->assertOk()->json('data.discounts');
}

it('gives a new restaurant its discounts as it is created', function () {
    syncList([listedDiscount(), listedDiscount(['issuer' => 'itau', 'merchant' => 'Otro Lugar'])]);

    $place = uruguayanPlace('Pizzería Trouville');

    expect(shownDiscounts($place))->toBe([[
        'card' => 'Santander', 'terms' => '25% con Platinum. 15% con crédito y débito.', 'percent' => 25, 'up_to' => true,
    ]]);
});

it('gives the places that already exist theirs when the list is read', function () {
    $mine = uruguayanPlace('Trouville');
    $other = uruguayanPlace('La Pasiva');

    syncList([listedDiscount()]);

    expect(shownDiscounts($mine))->toHaveCount(1)->and(shownDiscounts($other))->toBe([]);
});

it('does not give a discount to the same name somewhere the bank does not list', function () {
    syncList([listedDiscount()]);

    // 1.1 km away in the same department: another shop, and the list has them all.
    $far = uruguayanPlace('Trouville', at: ['lat' => -34.9050, 'lng' => -56.1500]);
    $abroad = uruguayanPlace('Trouville', ['country_code' => 'AR']);

    expect($far->cardDiscounts()->count())->toBe(0)->and($abroad->cardDiscounts()->count())->toBe(0);
});

it('goes by name and department when the list has no address', function () {
    syncList([listedDiscount(['points' => [], 'placeCount' => 0, 'departments' => ['Rocha']])]);

    $rocha = uruguayanPlace('Restaurante Trouville', ['region' => 'Rocha Department']);
    $montevideo = uruguayanPlace('Trouville');
    // Near is not enough without a point: the name has to be the whole name.
    $longer = uruguayanPlace('Trouville del Puerto', ['region' => 'Rocha']);

    expect($rocha->cardDiscounts()->count())->toBe(1)
        ->and($montevideo->cardDiscounts()->count())->toBe(0)
        ->and($longer->cardDiscounts()->count())->toBe(0);
});

it('matches again when the name or the area changes', function () {
    syncList([listedDiscount(['points' => [], 'placeCount' => 0])]);
    $place = uruguayanPlace('Otro Nombre');
    expect($place->cardDiscounts()->count())->toBe(0);

    $place->update(['name' => 'Trouville']);
    expect($place->cardDiscounts()->count())->toBe(1);

    $place->update(['region' => 'Salto', 'city' => 'Salto']);
    expect($place->cardDiscounts()->count())->toBe(0);
});

it('queues a match for a new or renamed place and for nothing else', function () {
    Queue::fake();
    $place = uruguayanPlace('Trouville');
    Queue::assertPushed(MatchPlaceDiscounts::class, 1);

    // Nothing runs the first, so its lock has to run out.
    $this->travel(301)->seconds();
    $place->update(['phone' => '+59829000000']);
    Queue::assertPushed(MatchPlaceDiscounts::class, 1);

    $place->update(['name' => 'Trouville Pocitos']);
    Queue::assertPushed(MatchPlaceDiscounts::class, 2);

    config(['places.card_discounts.catalog.enabled' => false]);
    $this->travel(301)->seconds();
    $place->update(['name' => 'Trouville Centro']);
    Queue::assertPushed(MatchPlaceDiscounts::class, 2);
});

it('shows a discount only while it runs: on the place, in the filter and in the list of cards', function (array $dates, bool $shown) {
    // 23:30 on the 20th in Montevideo is already the 21st for the server.
    $this->travelTo('2026-12-21 02:30:00');
    syncList([listedDiscount($dates)]);
    $place = uruguayanPlace('Trouville');

    expect(shownDiscounts($place))->toHaveCount($shown ? 1 : 0)
        ->and($this->getJson('/api/v1/places?card=santander')->assertOk()->json('data'))->toHaveCount($shown ? 1 : 0)
        ->and($this->getJson('/api/v1/places/payment-cards')->assertOk()->json('data'))
        ->toBe($shown ? [['card' => 'Santander', 'count' => 1]] : []);
})->with([
    'no dates' => [[], true],
    'last day' => [['endsOn' => '2026-12-20'], true],
    'first day' => [['startsOn' => '2026-12-20'], true],
    'ended' => [['endsOn' => '2026-12-19'], false],
    'starts tomorrow' => [['startsOn' => '2026-12-21'], false],
]);

it('keeps hidden places out of the card filter and the list of cards', function () {
    syncList([listedDiscount()]);
    mentionedInVideo(uruguayanPlace('Trouville', ['status' => 'hidden']));

    expect($this->getJson('/api/v1/places?card=santander')->assertOk()->json('data'))->toBe([])
        ->and($this->getJson('/api/v1/map/places?bbox=-56.2,-35,-56.1,-34.8&zoom=16&card=santander')->assertOk()->json('meta.total_in_bbox'))->toBe(0)
        ->and($this->getJson('/api/v1/places/payment-cards')->assertOk()->json('data'))->toBe([]);
});

it('combines the card filter with the area on the map', function () {
    syncList([listedDiscount()]);
    mentionedInVideo(uruguayanPlace('Trouville'));

    $inside = $this->getJson('/api/v1/map/places?bbox=-56.2,-35,-56.1,-34.8&zoom=16&card=santander')->assertOk();
    $elsewhere = $this->getJson('/api/v1/map/places?bbox=-55,-35,-54.9,-34.8&zoom=16&card=santander')->assertOk();

    expect($inside->json('meta.total_in_bbox'))->toBe(1)->and($elsewhere->json('meta.total_in_bbox'))->toBe(0);
});

it('believes the list over a video for a card the list covers, and counts the card once', function () {
    syncList([listedDiscount()]);
    $place = uruguayanPlace('Trouville');
    $source = PlaceSource::factory()->create([
        'place_id' => $place->id,
        'extraction_snapshot_json' => ['discounts' => [
            ['issuer' => 'SANTANDER', 'terms' => '40% off', 'percent' => 40],
            // However the video spelled the bank.
            ['issuer' => 'Banco Santander', 'terms' => '35% off', 'percent' => 35],
            ['issuer' => '@santander.uy', 'terms' => '30% off', 'percent' => 30],
            ['issuer' => '@santander_uy', 'terms' => '30% off', 'percent' => 30],
            ['issuer' => 'Prex', 'terms' => '2x1', 'percent' => null],
        ]],
    ]);

    expect(array_column(shownDiscounts($place), 'terms'))->toBe(['25% con Platinum. 15% con crédito y débito.', '2x1']);
    expect($this->getJson('/api/v1/places/payment-cards')->assertOk()->json('data'))
        ->toContain(['card' => 'Santander', 'count' => 1]);
});

it('drops a discount that left the list and keeps the row of one that stayed', function () {
    $stays = listedDiscount();
    syncList([$stays, listedDiscount(['issuer' => 'oca'])]);
    $place = uruguayanPlace('Trouville');
    $id = CardDiscount::query()->where('issuer', 'santander')->value('id');
    expect($place->cardDiscounts()->count())->toBe(2);

    syncList([['title' => '30% siempre', 'rules' => [['value' => 30]]] + $stays]);

    expect(CardDiscount::query()->pluck('id')->all())->toBe([$id])
        ->and(shownDiscounts($place))->toBe([['card' => 'Santander', 'terms' => '30% siempre', 'percent' => 30, 'up_to' => false]]);
});

/** A list that would be taken, and would show 30%, if nothing else were wrong. */
function changedList(int $items = 1): array
{
    $changed = listedDiscount(['title' => '30%', 'rules' => [['value' => 30]]]);

    return ['discounts' => array_fill(0, $items, $changed)];
}

it('keeps what it had when the list cannot be read', function (Closure $response) {
    syncList([listedDiscount()]);
    $place = uruguayanPlace('Trouville');

    Http::swap(new Factory);
    Http::fake(['www.divicuenta.com/*' => $response]);
    $this->artisan('reelmap:discounts:sync', ['--force' => true])->assertFailed();

    expect(array_column(shownDiscounts($place), 'percent'))->toBe([25]);
})->with([
    'down' => [fn () => throw new ConnectionException('timed out')],
    'an error page' => [fn () => Http::response(changedList(), 500)],
    'a redirect' => [fn () => Http::response(changedList(), 302, ['Location' => 'http://169.254.169.254/'])],
    'not json' => [fn () => Http::response('<html>')],
    'another shape' => [fn () => Http::response(['discounts' => ['a' => 1]])],
    'empty' => [fn () => Http::response(['discounts' => []])],
    'nothing usable' => [fn () => Http::response(['discounts' => [['kind' => 'gastronomia', 'id' => 'x']]])],
    'far too big' => [fn () => Http::response(str_repeat(' ', 6 * 1024 * 1024 + 1).json_encode(changedList()))],
    'too many items' => [fn () => Http::response(changedList(10_001))],
]);

it('refuses a list that lost most of one bank, or of the addresses, unless told to take it', function (Closure $broken) {
    $list = [
        ...array_map(fn (int $i) => listedDiscount(['merchant' => "Lugar {$i}"]), range(1, 40)),
        ...array_map(fn (int $i) => listedDiscount(['issuer' => 'itau', 'merchant' => "Lugar {$i}"]), range(1, 12)),
    ];
    syncList($list);

    listSays($broken($list));
    $this->artisan('reelmap:discounts:sync')->assertFailed();
    expect(CardDiscount::query()->count())->toBe(52);

    syncList($broken($list), force: true);
    expect(CardDiscount::query()->count())->toBe(count($broken($list)));
})->with([
    'a bank' => [fn (array $list) => array_slice($list, 0, 45)],
    'the addresses' => [fn (array $list) => array_map(fn (array $d) => ['points' => []] + $d, $list)],
]);

it('takes a list where a bank ended a few', function () {
    $list = array_map(fn (int $i) => listedDiscount(['merchant' => "Lugar {$i}"]), range(1, 12));
    syncList($list);
    syncList(array_slice($list, 0, 8));

    expect(CardDiscount::query()->count())->toBe(8);
});

it('does not take a bank whose discounts all ended for a broken read', function () {
    $this->travelTo('2027-02-28 15:00:00');
    $ending = array_map(fn (int $i) => listedDiscount(['issuer' => 'itau', 'merchant' => "Lugar {$i}", 'endsOn' => '2027-02-28']), range(1, 12));
    syncList([listedDiscount(), ...$ending]);

    $this->travelTo('2027-03-01 15:00:00');
    syncList([listedDiscount()]);

    expect(CardDiscount::query()->count())->toBe(1);
});

it('leaves one broken item out without losing the rest, or writing it to the log', function () {
    Log::spy();
    syncList([listedDiscount(), listedDiscount(['endsOn' => 'pronto', 'merchant' => 'Roto'])]);

    expect(CardDiscount::query()->pluck('merchant')->all())->toBe(['Trouville']);
    Log::shouldHaveReceived('info')->with('discounts.synced', ['discounts' => 1, 'dropped' => 1, 'places' => 0, 'assigned' => 0]);
});

it('imports places to eat and leaves the rest of the list out', function () {
    syncList([
        listedDiscount(),
        listedDiscount(['merchant' => 'Farmacia Uno', 'kind' => 'salud', 'category' => 'Farmacias']),
        listedDiscount(['merchant' => "L'Auberge", 'kind' => 'otros', 'category' => 'Restaurantes Exclusivos']),
    ]);

    expect(CardDiscount::query()->orderBy('id')->pluck('merchant')->all())->toBe(['Trouville', "L'Auberge"]);
});

it('leaves the survivor of a merge with its own discounts', function () {
    syncList([listedDiscount()]);
    $winner = uruguayanPlace('Trouville');
    $loser = uruguayanPlace('Trouville Pizzas');

    app(PlaceMerger::class)->merge($winner, $loser);
    syncList([listedDiscount(['title' => 'Nuevo texto'])], force: true);

    expect(array_column(shownDiscounts($winner), 'terms'))->toBe(['Nuevo texto'])
        ->and($this->getJson('/api/v1/places/payment-cards')->assertOk()->json('data'))->toBe([['card' => 'Santander', 'count' => 1]]);
});

it('hides the list when it is turned off, and what the videos said is back', function () {
    syncList([listedDiscount()]);
    $place = mentionedInVideo(uruguayanPlace('Trouville'));
    $other = uruguayanPlace('Trouville');
    expect(shownDiscounts($other))->toHaveCount(1);

    config(['places.card_discounts.catalog.enabled' => false]);

    expect(array_column(shownDiscounts($place), 'terms'))->toBe(['40% off'])
        ->and(shownDiscounts($other))->toBe([])
        ->and($this->getJson('/api/v1/places?card=santander')->assertOk()->json('data'))->toHaveCount(1)
        ->and($this->getJson('/api/v1/places/payment-cards')->assertOk()->json('data'))->toBe([['card' => 'SANTANDER', 'count' => 1]]);
});

it('gives a place back its discounts when its merge is undone', function () {
    $winner = uruguayanPlace('Otro Lugar');
    $loser = uruguayanPlace('Trouville');
    app(PlaceMerger::class)->merge($winner, $loser);
    syncList([listedDiscount()]);
    expect($loser->cardDiscounts()->count())->toBe(0);

    app(PlaceMerger::class)->unmerge(PlaceMerge::query()->sole());
    expect($loser->cardDiscounts()->count())->toBe(1);
});

it('waits for whoever is replacing the list before it locks a place', function () {
    // Neither sync nor match may run first: this test's own transaction would keep the lock.
    config(['places.card_discounts.catalog.enabled' => false]);
    $place = uruguayanPlace('Trouville');

    // Another connection holds the lock, as a sync under way does.
    config(['database.connections.other' => config('database.connections.'.config('database.default'))]);
    DB::connection('other')->select('SELECT pg_try_advisory_lock(?)', [EloquentCardDiscountRepository::CATALOG_LOCK]);
    DB::statement("SET LOCAL lock_timeout = '200ms'");
    DB::enableQueryLog();

    try {
        expect(fn () => app(CardDiscountRepository::class)->reassign($place->id, fn () => []))
            ->toThrow(QueryException::class, 'lock timeout')
            ->and(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql) => str_contains($sql, 'for update')))->toBe([])
            ->and(fn () => app(CardDiscountRepository::class)->replaceCatalog([], fn () => []))
            ->toThrow(QueryException::class, 'lock timeout');
    } finally {
        DB::purge('other');
    }
});

it('replaces the list only when nobody is matching against it', function () {
    config(['places.card_discounts.catalog.enabled' => false]);
    config(['database.connections.other' => config('database.connections.'.config('database.default'))]);
    // Another connection is matching a place, which many can do at once.
    $held = DB::connection('other')->selectOne('SELECT pg_try_advisory_lock_shared(?) AS held', [EloquentCardDiscountRepository::CATALOG_LOCK]);
    DB::statement("SET LOCAL lock_timeout = '200ms'");

    try {
        expect($held->held)->toBeTrue()
            ->and(fn () => app(CardDiscountRepository::class)->replaceCatalog([], fn () => []))
            ->toThrow(QueryException::class, 'lock timeout');
    } finally {
        DB::purge('other');
    }
});

it('does nothing when the import is turned off', function () {
    config(['places.card_discounts.catalog.enabled' => false]);
    $this->artisan('reelmap:discounts:sync')->assertSuccessful();

    Http::assertNothingSent();
});

it('is on the daily schedule', function () {
    $commands = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'reelmap:discounts:sync'));

    expect($commands)->toHaveCount(1)->and($commands->first()->expression)->toBe('20 8 * * *');
});

it('assigns any number of places with the same few queries', function () {
    $queries = function (int $more): int {
        for ($i = 0; $i < $more; $i++) {
            uruguayanPlace('Trouville');
        }
        CardDiscount::query()->delete();
        listSays([listedDiscount()]);
        DB::enableQueryLog();
        DB::flushQueryLog();
        test()->artisan('reelmap:discounts:sync', ['--force' => true])->assertSuccessful();

        return count(DB::getQueryLog());
    };

    $few = $queries(2);
    expect($queries(6))->toBe($few)
        ->and(DB::table('place_card_discount')->count())->toBe(8);
});

it('takes them from a place abroad on the next sync when its own match never ran', function () {
    $stays = listedDiscount();
    syncList([$stays]);
    $place = uruguayanPlace('Trouville');
    Place::withoutEvents(fn () => $place->update(['country_code' => 'AR']));

    syncList([$stays], force: true);
    expect($place->cardDiscounts()->count())->toBe(0);
});

it('takes the discounts from a place that turned out to be abroad', function () {
    syncList([listedDiscount()]);
    $place = uruguayanPlace('Trouville');
    expect($place->cardDiscounts()->count())->toBe(1);

    $place->update(['country_code' => 'AR']);
    expect($place->cardDiscounts()->count())->toBe(0);
});

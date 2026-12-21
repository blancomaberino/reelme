<?php

use App\Jobs\MatchPlaceDiscounts;
use App\Models\CardDiscount;
use App\Models\Place;
use App\Models\PlaceSource;
use App\Services\Places\PlaceMerger;
use Illuminate\Console\Scheduling\Schedule;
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
    uruguayanPlace('Trouville', ['status' => 'hidden']);

    expect($this->getJson('/api/v1/places?card=santander')->assertOk()->json('data'))->toBe([])
        ->and($this->getJson('/api/v1/map/places?bbox=-56.2,-35,-56.1,-34.8&zoom=16&card=santander')->assertOk()->json('meta.total_in_bbox'))->toBe(0)
        ->and($this->getJson('/api/v1/places/payment-cards')->assertOk()->json('data'))->toBe([]);
});

it('combines the card filter with the area on the map', function () {
    syncList([listedDiscount()]);
    uruguayanPlace('Trouville');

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
            ['issuer' => 'Prex', 'terms' => '2x1', 'percent' => null],
        ]],
    ]);

    expect(array_column(shownDiscounts($place), 'terms'))->toBe(['25% con Platinum. 15% con crédito y débito.', '2x1']);
    expect($this->getJson('/api/v1/places/payment-cards')->assertOk()->json('data'))
        ->toBe([['card' => 'Prex', 'count' => 1], ['card' => 'Santander', 'count' => 1]]);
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

it('keeps what it had when the list cannot be read', function (Closure $response) {
    syncList([listedDiscount()]);
    $place = uruguayanPlace('Trouville');

    Http::swap(new Factory);
    Http::fake(['www.divicuenta.com/*' => $response]);
    $this->artisan('reelmap:discounts:sync', ['--force' => true])->assertFailed();

    expect(shownDiscounts($place))->toHaveCount(1);
})->with([
    'down' => [fn () => throw new ConnectionException('timed out')],
    'an error page' => [fn () => Http::response('oops', 500)],
    'a redirect' => [fn () => Http::response('', 302, ['Location' => 'http://169.254.169.254/'])],
    'not json' => [fn () => Http::response('<html>')],
    'another shape' => [fn () => Http::response(['discounts' => ['a' => 1]])],
    'empty' => [fn () => Http::response(['discounts' => []])],
    'nothing usable' => [fn () => Http::response(['discounts' => [['kind' => 'gastronomia', 'id' => 'x']]])],
    'far too big' => [fn () => Http::response(str_repeat(' ', 6 * 1024 * 1024 + 1).'{"discounts":[]}')],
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

    app(PlaceMerger::class)->merge($loser, $winner);
    syncList([listedDiscount(['title' => 'Nuevo texto'])], force: true);

    expect(array_column(shownDiscounts($winner), 'terms'))->toBe(['Nuevo texto'])
        ->and($this->getJson('/api/v1/places/payment-cards')->assertOk()->json('data'))->toBe([['card' => 'Santander', 'count' => 1]]);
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

it('takes the discounts from a place that turned out to be abroad', function () {
    syncList([listedDiscount()]);
    $place = uruguayanPlace('Trouville');
    expect($place->cardDiscounts()->count())->toBe(1);

    $place->update(['country_code' => 'AR']);
    expect($place->cardDiscounts()->count())->toBe(0);
});

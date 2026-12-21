<?php

use App\Models\CardDiscount;
use App\Models\Place;
use App\Services\Places\Discounts\CardDiscountMatcher;
use App\Services\Places\Discounts\CatalogItemParser;
use App\Services\Places\Discounts\Departments;
use App\Services\Places\Discounts\VenueName;
use Tests\TestCase;

uses(TestCase::class);

it('says two names are one venue', function (string $a, string $b, bool $same) {
    expect(VenueName::of($a)->sameAs(VenueName::of($b)))->toBe($same)
        ->and(VenueName::of($b)->sameAs(VenueName::of($a)))->toBe($same);
})->with([
    ['Pizzería Trouville', 'TROUVILLE', true],
    ["L'Auberge", 'L’Auberge', true],
    ['Hasami MVD', 'Hasami Sushi', true],
    ['La Perdiz - Rivera', 'La Perdiz', true],
    ['Bar Arocena', 'Arocena Bar', true],
    ['Sushi Club', 'Sushi Club', true],
    // A category is not a venue, whatever a place calls itself.
    ['Heladerías', 'Heladerías', false],
    ['Heladerías', 'Restaurantes', false],
    ['Casa Proa', 'Casa Pharos', false],
    ['Burger Point', 'Burger King', false],
    ['Don Quijote', 'Don Bigote', false],
    ['Freddo', 'Freddo Plaza Italia', false],
]);

/** @param array<string, mixed> $attributes */
function discountAt(int $id, string $merchant, ?float $metresNorth, array $attributes = []): CardDiscount
{
    $discount = new CardDiscount($attributes + [
        'merchant' => $merchant,
        'departments' => ['Montevideo'],
        'points' => $metresNorth === null ? [] : [['lat' => -34.9 + $metresNorth / 111_320, 'lng' => -56.15]],
        'points_incomplete' => false,
    ]);
    $discount->id = $id;

    return $discount;
}

/**
 * @param  list<CardDiscount>  $catalog
 * @return list<int>
 */
function matchesFor(string $name, array $catalog, string $country = 'UY', ?string $region = 'Montevideo', ?string $city = null): array
{
    $place = new Place(['name' => $name, 'country_code' => $country, 'region' => $region, 'city' => $city]);

    return app(CardDiscountMatcher::class)->match($place, ['lat' => -34.9, 'lng' => -56.15], $catalog);
}

it('takes a shop within 150 metres and not beyond', function () {
    expect(matchesFor('Freddo', [discountAt(1, 'Freddo', 140), discountAt(2, 'Freddo', 160)]))->toBe([1]);
});

it('takes a longer or shorter name only at the same spot, from every bank', function () {
    $catalog = [discountAt(1, 'Freddo', 20), discountAt(2, 'Heladería Freddo', 30), discountAt(3, 'Freddo', null)];

    expect(matchesFor('Freddo Plaza Italia', $catalog))->toBe([1, 2]);
});

it('gives a name that overlaps several merchants only the nearest one', function () {
    $catalog = [discountAt(1, 'Trouville', 90), discountAt(2, 'Pasiva', 10), discountAt(3, 'Trouville', 100)];

    expect(matchesFor('Trouville Pasiva Freddo', $catalog))->toBe([2]);
});

it('does not take the café for the pizzeria next door', function () {
    expect(matchesFor('Alison Café', [discountAt(1, 'Alison Pizza', null)]))->toBe([])
        ->and(matchesFor('Alison Café', [discountAt(1, 'Alison Pizza', 10)]))->toBe([])
        ->and(matchesFor('Alison Café Pocitos', [discountAt(1, 'Alison Tostadas Pizza', 10)]))->toBe([])
        ->and(matchesFor('Alison', [discountAt(1, 'Alison Pizza', null)]))->toBe([1]);
});

it('goes by department when the list knows of shops it has no address for', function () {
    $far = 5_000;

    expect(matchesFor('Del Abuelo', [discountAt(1, 'Del Abuelo', $far, ['points_incomplete' => true])]))->toBe([1])
        ->and(matchesFor('Del Abuelo', [discountAt(1, 'Del Abuelo', $far)]))->toBe([]);
});

it('does not take one branch for another when only the name says which it is', function () {
    expect(matchesFor('The Beer House', [discountAt(1, 'Cordon Beer', null)]))->toBe([])
        ->and(matchesFor('Rex Punta del Este', [discountAt(1, 'REX La Barra', null)]))->toBe([])
        ->and(matchesFor('Rex PDE', [discountAt(1, 'REX Punta del Este', null)]))->toBe([1])
        // One that names no neighbourhood is for all of them, and a point settles it.
        ->and(matchesFor('Rex La Barra', [discountAt(1, 'REX', null)]))->toBe([1])
        ->and(matchesFor('Rex', [discountAt(1, 'REX La Barra', 10)]))->toBe([1]);
});

it('gives nothing when the list says neither where nor in which department', function () {
    expect(matchesFor('Trouville', [discountAt(1, 'Trouville', null, ['departments' => []])]))->toBe([]);
});

it('needs a shop at the spot when nobody knows the country', function () {
    $catalog = [discountAt(1, 'Trouville', 10), discountAt(2, 'Trouville', null)];

    expect(matchesFor('Trouville', $catalog, 'XX'))->toBe([1])
        ->and(matchesFor('Trouville', $catalog, 'AR'))->toBe([]);
});

it('reads the department in whatever language the geocoder wrote it', function (?string $region, ?string $city, ?string $department) {
    expect(Departments::of($region, $city))->toBe($department);
})->with([
    ['Departamento de Maldonado', null, 'Maldonado'],
    ['Paysandu Department', null, 'Paysandú'],
    [null, 'Montevideo', 'Montevideo'],
    ['Departamento de Treinta y Tres', null, 'Treinta y Tres'],
    ['Río Negro', 'Montevideo', 'Río Negro'],
    [null, 'Nueva Colonia', null],
    [null, null, null],
]);

/** @param array<string, mixed> $overrides */
function parsed(array $overrides = []): mixed
{
    return (new CatalogItemParser)->parse($overrides + [
        'id' => 'befb4f21-2a89-49d1-9e49-56b6fb813096', 'issuer' => 'itau', 'merchant' => 'Trouville', 'title' => '25% menos',
        'benefit' => 'percent', 'rules' => [['value' => 25]],
    ]);
}

it('drops an item with something in it that makes no sense', function (array $broken) {
    expect(parsed())->not->toBeNull()->and(parsed($broken))->toBeNull();
})->with([
    'id' => [['id' => '1; drop table']],
    'unknown bank' => [['issuer' => 'nuevo']],
    'bank of another type' => [['issuer' => ['itau']]],
    'no name' => [['merchant' => ' ']],
    'end date' => [['endsOn' => '2026-02-31']],
    'start date' => [['startsOn' => 20261220]],
    'department' => [['departments' => ['Buenos Aires']]],
    'department of another shape' => [['departments' => [['name' => 'Rocha']]]],
    'year zero' => [['endsOn' => '0000-01-01']],
    'point abroad' => [['points' => [[-3.7, 40.4]]]],
    'half a point' => [['points' => [[-56.1]]]],
    'too many points' => [['points' => array_fill(0, 101, [-56.1, -34.9])]],
    'only online' => [['channel' => 'online']],
]);

it('keeps the text plain and within bounds', function () {
    $discount = parsed(['merchant' => "<b>Trou</b>ville\u{202E}\n  Bar", 'title' => str_repeat('a', 900)]);

    expect($discount->merchant)->toBe('Trouville Bar')->and(mb_strlen($discount->terms))->toBeLessThanOrEqual(600)
        ->and(parsed(['title' => '25% en compras <$2000, tope $500'])->terms)->toBe('25% en compras <$2000, tope $500');
});

it('puts the days and the cap before the bank\'s words', function () {
    expect(parsed(['weekdays' => [0, 5, 4], 'cap' => ['per' => 'mes', 'amount' => 5000]])->terms)
        ->toBe('Solo jueves, viernes y domingos. Tope $ 5.000 por mes. 25% menos')
        ->and(parsed(['weekdays' => [2]])->terms)->toBe('Solo martes. 25% menos')
        ->and(parsed(['weekdays' => range(0, 6)])->terms)->toBe('25% menos');
});

it('says "up to" only when the bank gives several rates', function (array $item, ?int $percent, bool $upTo) {
    $discount = parsed($item);

    expect([$discount->percent, $discount->upTo])->toBe([$percent, $upTo]);
})->with([
    [['rules' => [['value' => 15], ['value' => 25]]], 25, true],
    [['rules' => [['value' => 20], ['value' => 20]]], 20, false],
    [['rules' => [['value' => 250]]], null, false],
    [['benefit' => 'cuotas', 'rules' => [['value' => 3]]], null, false],
]);

it('knows the town of a shop without a point from the city of the place', function () {
    $list = [discountAt(1, 'Rex La Barra', null, ['departments' => ['Maldonado']])];

    expect(matchesFor('Rex', $list, region: 'Maldonado', city: 'La Barra'))->toBe([1])
        ->and(matchesFor('Rex', $list, region: 'Maldonado', city: 'Punta del Este'))->toBe([])
        ->and(matchesFor('Rex', $list, region: 'Maldonado'))->toBe([])
        // A name that says where it is wins over the city it was filed under.
        ->and(matchesFor('Rex Manantiales', $list, region: 'Maldonado', city: 'La Barra'))->toBe([]);
});

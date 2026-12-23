<?php

use App\Models\Influencer;
use App\Models\Place;
use App\Models\PlaceList;
use App\Models\PlaceSource;
use App\Models\Share;
use App\Models\Tag;
use App\Models\User;
use App\Repositories\Contracts\FollowRepository;
use App\Repositories\Contracts\PlaceMapRepository;
use App\Repositories\Contracts\PlaceRepository;
use App\Repositories\Contracts\UserBlockRepository;
use App\Support\KeysetCursor;
use App\Support\Places\MapArea;
use App\Support\Places\Nearby;
use App\Support\Places\PlaceFilters;
use App\Support\Places\PlaceOrder;
use App\Support\Places\PlaceScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/*
 * What the place listings and maps share, and where they differ: the public
 * index, my places, a person's, an influencer's, and the maps of each.
 */

const LONDON = 'bbox=-0.20,51.45,-0.05,51.55';

beforeEach(function () {
    $this->me = User::factory()->create(['username' => 'yo', 'is_public' => true]);
    $this->influencer = Influencer::factory()->create();
});

/** A place in London that I published from a video of the influencer. */
function promoted(string $name, array $attrs = [], string $state = 'active'): Place
{
    $place = Place::factory()->{$state}()->atPoint(51.50, -0.12)->create(['name' => $name, ...$attrs]);
    $share = publishedShare($place, sharer: test()->me);
    $share->sourcePost->update(['influencer_id' => test()->influencer->id]);

    return $place;
}

/** `{i}` is the influencer. */
function listingUrl(string $path): string
{
    return '/api/v1'.str_replace('{i}', (string) test()->influencer->id, $path);
}

/** @return list<string> names, whether the answer is a listing or a map */
function namesAt(string $path): array
{
    $json = test()->getJson(listingUrl($path))->assertOk()->json();

    return collect($json['data']['pins'] ?? $json['data'])->pluck('name')->sort()->values()->all();
}

dataset('listings', [
    'mine' => '/me/places?',
    'a person' => '/users/yo/places?',
    'an influencer' => '/influencers/{i}/places?',
]);

// Two chained `with()` would cross the sets and hand the map to an argument nobody reads.
dataset('everywhere', [
    'index' => '/places?',
    'my places' => '/me/places?',
    'places of a person' => '/users/yo/places?',
    'places of an influencer' => '/influencers/{i}/places?',
    'my map' => '/map/places?filter=mine&'.LONDON.'&zoom=16',
    'my map, clustered' => '/map/places?filter=mine&'.LONDON.'&zoom=10',
    'map of a person' => '/users/yo/map?'.LONDON.'&zoom=16',
    'map of an influencer' => '/influencers/{i}/map?'.LONDON.'&zoom=16',
]);

it('leaves out places that are hidden, removed or merged', function (string $path) {
    $kept = promoted('Visible');
    promoted('Oculto')->forceFill(['status' => 'hidden'])->saveQuietly();
    promoted('Retirado')->forceFill(['status' => 'removed'])->saveQuietly();
    promoted('Unido')->forceFill(['status' => 'merged', 'merged_into_place_id' => $kept->id])->saveQuietly();
    Sanctum::actingAs($this->me);

    expect(namesAt($path))->toBe(['Visible']);
})->with('everywhere');

it('leaves a hidden place out of the map of a list that holds it', function (int $zoom) {
    $list = PlaceList::factory()->for($this->me)->create();
    foreach (['Visible' => 'active', 'Oculto' => 'hidden'] as $name => $status) {
        $place = promoted($name);
        $place->forceFill(['status' => $status])->saveQuietly();
        $list->items()->create(['place_id' => $place->id]);
    }
    Sanctum::actingAs($this->me);

    expect(namesAt('/map/places?'.LONDON."&zoom={$zoom}&list={$list->id}"))->toBe(['Visible']);
})->with([10, 16]);

it('keeps to what is both in the list and mine when asked for the two, however wide the frame', function () {
    $list = PlaceList::factory()->for(User::factory()->create())->create(['is_group' => true]);
    $list->members()->create(['user_id' => $this->me->id]);
    $both = promoted('Mío y del grupo');
    promoted('Solo mío');
    $theirs = Place::factory()->active()->atPoint(51.50, -0.12)->create(['name' => 'Solo del grupo']);
    $list->items()->createMany([['place_id' => $both->id], ['place_id' => $theirs->id]]);
    Sanctum::actingAs($this->me);

    expect(namesAt("/map/places?bbox=-120,-60,120,80&zoom=16&filter=mine&list={$list->id}"))->toBe(['Mío y del grupo']);
});

it('keeps to what is both in the list and from whom I follow when asked for the two', function () {
    $list = PlaceList::factory()->for($viewer = User::factory()->create())->create();
    app(FollowRepository::class)->follow($viewer, $this->me);
    $both = promoted('Seguido y en la lista');
    promoted('Solo seguido');
    $listed = Place::factory()->active()->atPoint(51.50, -0.12)->create(['name' => 'Solo en la lista']);
    $list->items()->createMany([['place_id' => $both->id], ['place_id' => $listed->id]]);
    Sanctum::actingAs($viewer);

    expect(namesAt('/map/places?'.LONDON."&zoom=16&filter=following&list={$list->id}"))->toBe(['Seguido y en la lista']);
});

it('ignores list and filter on the map of a person or an influencer', function (string $path) {
    promoted('Público');
    $private = PlaceList::factory()->for($stranger = User::factory()->create())->create();
    $secret = Place::factory()->active()->atPoint(51.50, -0.12)->create(['name' => 'Secreto']);
    $private->items()->create(['place_id' => $secret->id]);

    expect(namesAt($path.'?'.LONDON."&zoom=16&list={$private->id}&filter=mine"))->toBe(['Público']);
    Sanctum::actingAs($stranger);
    expect(namesAt($path.'?'.LONDON."&zoom=16&list={$private->id}&filter=mine"))->toBe(['Público']);
})->with(['/users/yo/map', '/influencers/{i}/map']);

it('hides the map and the places of a person from somebody they blocked', function (string $path) {
    promoted('Visible');
    $blocked = User::factory()->create();
    app(UserBlockRepository::class)->record($this->me, $blocked);
    Sanctum::actingAs($blocked);

    $this->getJson("/api/v1/users/yo/{$path}")->assertNotFound();
})->with(['map?'.LONDON.'&zoom=16', 'places']);

it('applies every filter of the map together, each leaving out the place that only fails it', function (int $zoom) {
    $this->travelTo(new DateTimeImmutable('2026-09-08 20:00', new DateTimeZone('UTC')));
    $tag = Tag::factory()->create(['slug' => 'terraza']);
    $open = ['timezone' => 'UTC', 'opening_hours_periods_json' => [['open_day' => 2, 'open_time' => '19:00', 'close_day' => 2, 'close_time' => '23:00']]];
    $closed = ['timezone' => 'UTC', 'opening_hours_periods_json' => [['open_day' => 2, 'open_time' => '08:00', 'close_day' => 2, 'close_time' => '10:00']]];

    $make = function (string $name, array $but = [], float $lat = 51.50) use ($tag, $open): Place {
        $place = Place::factory()->active()->atPoint($lat, -0.12)->create([
            'name' => $name, 'cuisine_primary' => 'thai', 'price_range' => 2, ...$open, ...($but['attrs'] ?? []),
        ]);
        publishedShare($place, sharer: $but['sharer'] ?? $this->me);
        PlaceSource::query()->where('place_id', $place->id)->sole()->update(['extraction_snapshot_json' => [
            'dishes' => [['name' => $but['dish'] ?? 'Pad thai']],
            'discounts' => [['issuer' => $but['card'] ?? 'Itaú', 'terms' => '20% off']],
        ]]);
        $but['untagged'] ?? $place->tags()->attach($tag->id, ['source' => 'extraction', 'confidence' => 1]);

        return $place;
    };
    $make('Entra');
    $make('De otro', ['sharer' => User::factory()->create()]);
    $make('Sin etiqueta', ['untagged' => true]);
    $make('Otra tarjeta', ['card' => 'Santander']);
    $make('Otro plato', ['dish' => 'Milanesa']);
    $make('Cerrado', ['attrs' => $closed]);
    $make('Otra cocina', ['attrs' => ['cuisine_primary' => 'pizza']]);
    $make('Otro precio', ['attrs' => ['price_range' => 4]]);
    $make('Fuera del mapa', lat: 48.0);
    Sanctum::actingAs($this->me);

    $res = $this->getJson('/api/v1/map/places?'.LONDON."&zoom={$zoom}&filter=mine&tags[]=terraza&card=Itaú&cards[]=Itaú&cards[]=Brou&dish=pad&open_now=1&cuisine=thai&price_range=2&near=51.40,-0.12")
        ->assertOk()->assertJsonPath('meta.total_in_bbox', 1)->assertJsonCount(0, 'data.clusters');

    // Eleven kilometres away: on the map the position measures, it does not cut.
    expect($res->json('data.pins.*.name'))->toBe(['Entra'])
        ->and($res->json('data.pins.0.distance_m'))->toBeBetween(11_000, 11_300);
})->with([10, 16]);

it('asks for the card and for one of the cards, not for either', function (string $path) {
    foreach (['Uno' => ['Itaú'], 'Dos' => ['Itaú', 'Brou']] as $name => $cards) {
        $place = promoted($name);
        PlaceSource::query()->where('place_id', $place->id)->sole()->update(['extraction_snapshot_json' => [
            'discounts' => array_map(fn (string $card) => ['issuer' => $card, 'terms' => '10% off'], $cards),
        ]]);
    }

    expect(namesAt($path.'card=Itaú&cards[]=Brou'))->toBe(['Dos']);
})->with(['/places?', '/map/places?'.LONDON.'&zoom=16&']);

it('filters each listing by offer, tag, dish and name', function (string $path) {
    $tag = Tag::factory()->create(['slug' => 'terraza']);
    $match = promoted('Bar Uno', ['normalized_name' => 'bar uno']);
    promoted('Zeta', ['normalized_name' => 'zeta']);
    $match->tags()->attach($tag->id, ['source' => 'extraction', 'confidence' => 1]);
    PlaceSource::query()->where('place_id', $match->id)->sole()
        ->update(['extraction_snapshot_json' => ['dishes' => [['name' => 'Chivito']]]]);
    activeOfferAt($match);
    Sanctum::actingAs($this->me);

    foreach (['has_offers=1', 'tags[]=terraza', 'dish=chivi', 'q=bar'] as $filter) {
        expect(namesAt($path.$filter))->toBe(['Bar Uno'], $filter);
    }
    // Nothing left of the name to look for, so nothing is filtered.
    expect(namesAt($path.'q=!!!'))->toBe(['Bar Uno', 'Zeta']);
})->with('listings');

it('matches an influencer on the index even where the video was never published', function () {
    promoted('Publicado');
    $draft = Place::factory()->active()->atPoint(51.50, -0.12)->create(['name' => 'En revisión']);
    $share = Share::factory()->create(['status' => 'review', 'published_at' => null]);
    $share->sourcePost->update(['influencer_id' => $this->influencer->id]);
    PlaceSource::factory()->create(['place_id' => $draft->id, 'share_id' => $share->id, 'source_post_id' => $share->source_post_id]);

    expect(namesAt("/places?influencer_id={$this->influencer->id}"))->toBe(['En revisión', 'Publicado'])
        ->and(namesAt('/influencers/{i}/places'))->toBe(['Publicado']);
});

it('says how a place is mine on my places alone, and leaves the offer and the poster off the index', function () {
    promoted('Lugar', ['image_url' => null, 'thumbnail_url' => null]);
    Sanctum::actingAs($this->me);

    $row = fn (string $path) => $this->getJson(listingUrl($path))->assertOk()->json('data.0');

    expect($row('/me/places'))->toHaveKeys(['mine', 'has_active_offer', 'thumbnail_url'])
        ->and($row('/users/yo/places'))->toHaveKeys(['has_active_offer', 'thumbnail_url'])->not->toHaveKey('mine')
        ->and($row('/influencers/{i}/places'))->toHaveKeys(['has_active_offer', 'thumbnail_url'])->not->toHaveKey('mine')
        ->and($row('/places'))->toHaveKey('id')->not->toHaveKeys(['mine'])->not->toHaveKeys(['has_active_offer'])->not->toHaveKeys(['thumbnail_url']);
});

it('walks every order past a tie without repeating or skipping', function (string $path, string $sort) {
    $at = now()->subDay();
    foreach (range(1, 5) as $n) {
        promoted("Lugar {$n}")->forceFill(['shares_count' => 3, 'created_at' => $at])->saveQuietly();
    }
    Sanctum::actingAs($this->me);
    $url = listingUrl($path)."sort={$sort}&limit=2";

    $seen = [];
    $cursor = null;
    do {
        $page = $this->getJson($url.($cursor === null ? '' : '&cursor='.urlencode($cursor)))->assertOk();
        array_push($seen, ...$page->json('data.*.id'));
        $cursor = $page->json('meta.pagination.next_cursor');
    } while ($cursor !== null && count($seen) < 10);

    $newestFirst = Place::query()->orderByDesc('id')->pluck('id')->map(fn (int $id) => (string) $id)->all();
    expect($seen)->toBe($newestFirst);
})->with(['/places?', '/me/places?', '/users/yo/places?', '/influencers/{i}/places?'])->with(['recent', 'popular']);

it('refuses a cursor with keys no page ever minted', function (string $path, string $sort, array $keys) {
    Sanctum::actingAs($this->me);
    $namespace = $path === '/places?' ? $sort : "my-places-{$sort}";

    $this->getJson("/api/v1{$path}sort={$sort}&near=51.5,-0.12&cursor=".KeysetCursor::encode($namespace, $keys))
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
})->with([
    'index, popular' => ['/places?', 'popular', ['muchos', 1]],
    'index, distance' => ['/places?', 'distance', ['cerca', 1]],
    'index, distance id' => ['/places?', 'distance', [1.5, 'x']],
    'index, recent id' => ['/places?', 'recent', ['2026-01-01 00:00:00.000000', 'x']],
    'mine, popular' => ['/me/places?', 'popular', ['muchos', 1]],
    'mine, recent' => ['/me/places?', 'recent', ['ayer', 1]],
]);

it('walks places at the same spot by distance without repeating or skipping', function () {
    foreach (range(1, 5) as $n) {
        promoted("Lugar {$n}");
    }

    $seen = [];
    $cursor = null;
    do {
        $page = $this->getJson('/api/v1/places?near=51.4,-0.12&radius_m=50000&sort=distance&limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)))->assertOk();
        array_push($seen, ...$page->json('data.*.name'));
        $cursor = $page->json('meta.pagination.next_cursor');
    } while ($cursor !== null && count($seen) < 10);

    expect($seen)->toBe(['Lugar 1', 'Lugar 2', 'Lugar 3', 'Lugar 4', 'Lugar 5']);
});

it('takes a cursor with more shares than a place can have', function (int $shares, array $names) {
    promoted('Lugar');

    expect(namesAt('/places?sort=popular&cursor='.KeysetCursor::encode('popular', [$shares, 1])))->toBe($names);
})->with([[3_000_000_000, ['Lugar']], [-3_000_000_000, []]]);

it('will not page by a distance nobody selected', function () {
    $order = PlaceOrder::by('distance', new Nearby(['lat' => 1.0, 'lng' => 1.0], 1));

    expect(fn () => $order->keysOf(promoted('Lugar')))->toThrow(LogicException::class);
});

it('refuses the cursor of the index on my places, and the other way round', function () {
    Sanctum::actingAs($this->me);
    $keys = ['2026-01-01 00:00:00.000000', 1];

    $this->getJson('/api/v1/me/places?cursor='.KeysetCursor::encode('recent', $keys))->assertStatus(422);
    $this->getJson('/api/v1/places?cursor='.KeysetCursor::encode('my-places-recent', $keys))->assertStatus(422);
});

it('shows the places of the list it is asked for, not those of another', function () {
    [$one, $other] = PlaceList::factory()->for($this->me)->count(2)->sequence(['name' => 'Una'], ['name' => 'Otra'])->create();
    $one->items()->create(['place_id' => promoted('De esta')->id]);
    $other->items()->create(['place_id' => promoted('De la otra')->id]);
    Sanctum::actingAs($this->me);

    expect(namesAt('/map/places?'.LONDON."&zoom=16&list={$one->id}"))->toBe(['De esta']);
});

it('does not call a place saved for being in a group', function () {
    $group = PlaceList::factory()->for($this->me)->create(['is_group' => true]);
    $group->items()->create(['place_id' => promoted('Compartido')->id]);
    Sanctum::actingAs($this->me);

    $this->getJson('/api/v1/me/places')->assertOk()->assertJsonPath('data.0.mine.saved', false);
});

it('draws a pin with its influencer without one more query per pin', function () {
    foreach ([promoted('Uno'), promoted('Dos')] as $place) {
        $place->sources()->update(['is_primary' => true]);
    }
    Model::preventLazyLoading();

    try {
        $this->getJson('/api/v1/map/places?'.LONDON.'&zoom=16')->assertOk()
            ->assertJsonPath('data.pins.0.top_influencer.handle', $this->influencer->handle);
    } finally {
        Model::preventLazyLoading(false);
    }
});

it('takes a cuisine of 0 on the map for none', function () {
    promoted('Lugar', ['cuisine_primary' => 'thai']);

    expect(namesAt('/map/places?'.LONDON.'&zoom=16&cuisine=0'))->toBe(['Lugar']);
});

it('sorts by distance only from somewhere', function () {
    expect(PlaceOrder::by('distance')->name)->toBe('recent');
});

it('stops counting at the limit', function () {
    promoted('Uno');
    promoted('Dos');
    promoted('Tres');

    expect(app(PlaceRepository::class)->countUpTo(PlaceScope::everybody(), 2))->toBe(2);
});

describe('what a crowded map keeps', function () {
    beforeEach(function () {
        // The least shared is written first and the crowded square last.
        foreach ([[1, 51.46], [5, 51.54], [9, 51.54]] as [$shares, $lat]) {
            Place::factory()->active()->atPoint($lat, -0.12)->create(['name' => "Con {$shares}", 'shares_count' => $shares]);
        }
        $this->area = new MapArea(-0.20, 51.45, -0.05, 51.55, PlaceScope::everybody(), new PlaceFilters);
        $this->map = app(PlaceMapRepository::class);
    });

    it('is the most shared places', function () {
        expect($this->map->pinsIn($this->area, null, 2)->pluck('name')->all())->toBe(['Con 9', 'Con 5']);
    });

    it('is the fullest squares', function () {
        expect($this->map->cellsIn($this->area, 0.02, 1))->toHaveCount(1)
            ->and($this->map->cellsIn($this->area, 0.02, 1)[0]->count)->toBe(2)
            ->and(array_column($this->map->cellsIn($this->area, 0.02, 9), 'count'))->toBe([2, 1]);
    });

    it('never draws a place that was hidden, even by its id', function () {
        [$kept, $hidden] = Place::query()->orderBy('id')->take(2)->get()->all();
        $hidden->forceFill(['status' => 'hidden'])->saveQuietly();

        expect($this->map->pins([$kept->id, $hidden->id], null)->pluck('id')->all())->toBe([$kept->id]);
    });
});

it('counts what did not fit on the map too', function (int $zoom, int $places, int $drawn) {
    // A step apart, which at zoom 14 is a square each; at 16 there are no squares.
    Place::factory()->active()->count($places)
        ->sequence(fn ($s) => ['location' => DB::raw(sprintf('ST_GeogFromText(\'POINT(%F %F)\')', -0.20 + ($s->index % 21) * 0.01, 51.40 + intdiv($s->index, 21) * 0.01))])
        ->create();

    $this->getJson('/api/v1/map/places?bbox=-0.30,51.30,0.10,51.70&zoom='.$zoom)->assertOk()
        ->assertJsonPath('meta.total_in_bbox', $places)
        ->assertJsonPath('meta.truncated', true)
        ->assertJsonCount($drawn, 'data.pins');
})->with(['pins' => [16, 303, 300], 'squares' => [14, 403, 400]]);

it('does not count apart what did fit', function (int $zoom) {
    promoted('Uno');
    promoted('Dos');
    $counts = 0;
    DB::listen(function ($query) use (&$counts): void {
        $counts += (int) str_contains($query->sql, 'select count(*)');
    });

    $this->getJson('/api/v1/map/places?'.LONDON."&zoom={$zoom}")->assertOk()->assertJsonPath('meta.total_in_bbox', 2);

    expect($counts)->toBe(0);
})->with([10, 16]);

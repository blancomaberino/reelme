<?php

use App\Models\Influencer;
use App\Models\Place;
use App\Models\PlaceSource;
use App\Models\Share;
use App\Models\SourcePost;
use App\Models\Tag;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    Model::preventLazyLoading();
});

afterEach(function () {
    Model::preventLazyLoading(false);
});

it('lists pending + active places, never merged, in the {data, meta} envelope', function () {
    $active = Place::factory()->active()->atPoint(38.7169, -9.1355)->create(['name' => 'Active Spot']);
    $pending = Place::factory()->atPoint(38.7180, -9.1360)->create(['name' => 'Pending Spot']);
    $survivor = Place::factory()->active()->atPoint(38.72, -9.14)->create();
    Place::factory()->atPoint(38.7169, -9.1355)->create([
        'status' => 'merged',
        'merged_into_place_id' => $survivor->id,
        'name' => 'Tombstone',
    ]);

    $res = $this->getJson('/api/v1/places')->assertOk();

    $names = collect($res->json('data'))->pluck('name');
    expect($names)->toContain('Active Spot')->toContain('Pending Spot')
        ->not->toContain('Tombstone');
    expect($res->json('meta.pagination.limit'))->toBe(25)
        ->and($res->json('meta.pagination'))->toHaveKeys(['next_cursor', 'prev_cursor', 'limit']);

    $row = collect($res->json('data'))->firstWhere('name', 'Active Spot');
    expect($row['id'])->toBe((string) $active->id)
        ->and($row['slug'])->toBe($active->slug)
        ->and($row['status'])->toBe('active')
        ->and($row['lat'])->toEqualWithDelta(38.7169, 0.0001)
        ->and($row['lng'])->toEqualWithDelta(-9.1355, 0.0001);
    expect(collect($res->json('data'))->firstWhere('name', 'Pending Spot')['status'])->toBe('pending');
});

it('sorts by recent (default) newest first with id tiebreak', function () {
    $old = Place::factory()->active()->atPoint(38.7, -9.1)->create(['created_at' => now()->subDays(2)]);
    $new = Place::factory()->active()->atPoint(38.7, -9.1)->create(['created_at' => now()->subHour()]);
    $mid = Place::factory()->active()->atPoint(38.7, -9.1)->create(['created_at' => now()->subDay()]);

    $ids = collect($this->getJson('/api/v1/places')->assertOk()->json('data'))->pluck('id')->all();

    expect($ids)->toBe([(string) $new->id, (string) $mid->id, (string) $old->id]);
});

it('sorts by popular (shares_count desc)', function () {
    // The popular winner is the OLDER row so a fall-through to the default
    // recent sort would produce the opposite order.
    $hot = Place::factory()->active()->atPoint(38.7, -9.1)->create(['shares_count' => 9, 'created_at' => now()->subDay()]);
    $quiet = Place::factory()->active()->atPoint(38.7, -9.1)->create(['shares_count' => 1]);

    $ids = collect($this->getJson('/api/v1/places?sort=popular')->assertOk()->json('data'))->pluck('id')->all();

    expect($ids)->toBe([(string) $hot->id, (string) $quiet->id]);
});

it('walks popular pages via cursor, including shares_count ties, without duplicates or gaps', function () {
    Place::factory()->active()->atPoint(38.7, -9.1)->count(5)->sequence(
        fn ($seq) => ['shares_count' => [9, 5, 5, 5, 1][$seq->index]],
    )->create();

    $page1 = $this->getJson('/api/v1/places?sort=popular&limit=2')->assertOk();
    $page2 = $this->getJson('/api/v1/places?sort=popular&limit=2&cursor='.urlencode($page1->json('meta.pagination.next_cursor')))->assertOk();
    $page3 = $this->getJson('/api/v1/places?sort=popular&limit=2&cursor='.urlencode($page2->json('meta.pagination.next_cursor')))->assertOk();

    $all = collect([...$page1->json('data'), ...$page2->json('data'), ...$page3->json('data')]);
    expect($all)->toHaveCount(5)
        ->and($all->pluck('id')->unique())->toHaveCount(5)
        ->and($all->pluck('source_count')->all())->toBe([9, 5, 5, 5, 1])
        ->and($page3->json('meta.pagination.next_cursor'))->toBeNull();
});

it('walks pages via cursor without duplicates or gaps', function () {
    Place::factory()->active()->atPoint(38.7, -9.1)->count(5)->sequence(
        fn ($seq) => ['created_at' => now()->subMinutes($seq->index)],
    )->create();

    $page1 = $this->getJson('/api/v1/places?limit=2')->assertOk();
    expect($page1->json('data'))->toHaveCount(2);
    $cursor = $page1->json('meta.pagination.next_cursor');
    expect($cursor)->not->toBeNull();

    $page2 = $this->getJson('/api/v1/places?limit=2&cursor='.urlencode($cursor))->assertOk();
    expect($page2->json('data'))->toHaveCount(2);
    $cursor2 = $page2->json('meta.pagination.next_cursor');

    $page3 = $this->getJson('/api/v1/places?limit=2&cursor='.urlencode($cursor2))->assertOk();
    expect($page3->json('data'))->toHaveCount(1)
        ->and($page3->json('meta.pagination.next_cursor'))->toBeNull();

    $all = collect([...$page1->json('data'), ...$page2->json('data'), ...$page3->json('data')])->pluck('id');
    expect($all->unique())->toHaveCount(5);
});

it('rejects a cursor minted for a different sort', function () {
    Place::factory()->active()->atPoint(38.7, -9.1)->count(3)->create();

    $cursor = $this->getJson('/api/v1/places?limit=1&sort=recent')->json('meta.pagination.next_cursor');

    $this->getJson('/api/v1/places?limit=1&sort=popular&cursor='.urlencode($cursor))
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed');
});

it('rejects a garbage cursor with 422, not 500', function () {
    $this->getJson('/api/v1/places?cursor=not-a-cursor')
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed');
});

it('rejects a structurally-valid recent cursor whose key is not a timestamp', function (string $key) {
    $crafted = rtrim(strtr(base64_encode((string) json_encode(['s' => 'recent', 'k' => [$key, 1]])), '+/', '-_'), '=');

    $this->getJson('/api/v1/places?sort=recent&cursor='.urlencode($crafted))
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed');
})->with([
    'not a date' => ['not-a-date'],
    'shape-valid but out of range' => ['2026-13-40 99:99:99.000000'],
    'year zero (valid in PHP, not in Postgres)' => ['0000-01-01 00:00:00.000000'],
]);

it('filters by q on normalized name (prefix and fuzzy)', function () {
    Place::factory()->active()->atPoint(38.7, -9.1)->create(['name' => 'Lanzhou Beef Noodle House']);
    Place::factory()->active()->atPoint(38.7, -9.1)->create(['name' => 'Sushi Corner']);

    $prefix = collect($this->getJson('/api/v1/places?q=Lanzhou')->assertOk()->json('data'))->pluck('name');
    expect($prefix)->toContain('Lanzhou Beef Noodle House')->not->toContain('Sushi Corner');

    // Typo ("lanzou") — no prefix match, caught by trigram similarity.
    $fuzzy = collect($this->getJson('/api/v1/places?q='.urlencode('lanzou beef noodle house'))->assertOk()->json('data'))->pluck('name');
    expect($fuzzy)->toContain('Lanzhou Beef Noodle House')->not->toContain('Sushi Corner');
});

it('filters by near + radius_m and reports distance_m', function () {
    // ~0.001° latitude ≈ 111 m.
    $near = Place::factory()->active()->atPoint(38.7169, -9.1355)->create(['name' => 'Near']);
    $mid = Place::factory()->active()->atPoint(38.7259, -9.1355)->create(['name' => 'Mid']);   // ~1 km
    Place::factory()->active()->atPoint(38.7619, -9.1355)->create(['name' => 'Far']);          // ~5 km

    $res = $this->getJson('/api/v1/places?near=38.7169,-9.1355')->assertOk(); // default 2000 m
    $names = collect($res->json('data'))->pluck('name');
    expect($names)->toContain('Near')->toContain('Mid')->not->toContain('Far');

    $tight = collect($this->getJson('/api/v1/places?near=38.7169,-9.1355&radius_m=500')->assertOk()->json('data'))->pluck('name');
    expect($tight)->toContain('Near')->not->toContain('Mid');

    $row = collect($res->json('data'))->firstWhere('name', 'Mid');
    expect($row['distance_m'])->toBeGreaterThan(800)->toBeLessThan(1300);
});

it('sorts by distance nearest-first and paginates stably', function () {
    $a = Place::factory()->active()->atPoint(38.7170, -9.1355)->create(['name' => 'A']);
    $b = Place::factory()->active()->atPoint(38.7220, -9.1355)->create(['name' => 'B']);
    $c = Place::factory()->active()->atPoint(38.7300, -9.1355)->create(['name' => 'C']);

    $page1 = $this->getJson('/api/v1/places?near=38.7169,-9.1355&sort=distance&limit=2')->assertOk();
    expect(collect($page1->json('data'))->pluck('name')->all())->toBe(['A', 'B']);

    $cursor = $page1->json('meta.pagination.next_cursor');
    $page2 = $this->getJson('/api/v1/places?near=38.7169,-9.1355&sort=distance&limit=2&cursor='.urlencode($cursor))->assertOk();
    expect(collect($page2->json('data'))->pluck('name')->all())->toBe(['C'])
        ->and($page2->json('meta.pagination.next_cursor'))->toBeNull();
});

it('walks every distance page without repeating or skipping a row', function () {
    // The sibling above walks three places two at a time. This one uses
    // `limit=1` over irregular offsets, so EVERY row is a page boundary and
    // every cursor round-trip is exercised — the cursor carries a float key, and
    // a float that does not survive the trip either repeats the boundary row or
    // skips past it.
    //
    // Asserted as the whole walk against the single-page order, because that is
    // the property worth holding — "pagination does not change the answer" —
    // rather than any one page's contents. Tonight pages this sort with an
    // infinite list, where a repeated row is a duplicate React key.
    //
    // Honest about what this does NOT prove: review raised a specific precision
    // bug here (`json_encode` writes 17 digits, a PHP float binds through PDO at
    // 14), and it is unreachable on this stack — PostGIS geography distances
    // read back through this driver need at most 14 significant digits, measured
    // over 500 of them. So this is a property test, not a guard for that bug;
    // see the note in `PlaceQueryBuilder::nearestFirst()`.
    $names = ['A', 'B', 'C', 'D', 'E'];
    foreach ($names as $i => $name) {
        Place::factory()->active()
            ->atPoint(38.71700 + $i * 0.0037291, -9.13550 - $i * 0.0011733)
            ->create(['name' => $name]);
    }

    $url = '/api/v1/places?near=38.7169,-9.1355&radius_m=50000&sort=distance';
    $expected = collect($this->getJson($url.'&limit=50')->assertOk()->json('data'))
        ->pluck('name')->all();

    $walked = [];
    $cursor = null;
    // Bounded so a cursor that never advances fails here rather than hanging.
    for ($page = 0; $page < 10; $page++) {
        $res = $this->getJson($url.'&limit=1'.($cursor === null ? '' : '&cursor='.urlencode($cursor)))->assertOk();
        $walked = [...$walked, ...collect($res->json('data'))->pluck('name')->all()];
        $cursor = $res->json('meta.pagination.next_cursor');
        if ($cursor === null) {
            break;
        }
    }

    expect($walked)->toBe($expected)->and($walked)->toHaveCount(count($names));
});

it('computes distance in SQL across a MULTI-PAGE result, not in PHP per row', function () {
    // The listing's counterpart to the map's one-query assertion (T-156). It is
    // paginated, which is where a per-row computation hides best: a page of two
    // rows looks fine under any implementation, and the cost only appears on a
    // corpus nobody runs in a test.
    for ($i = 0; $i < 12; $i++) {
        Place::factory()->active()->atPoint(38.7169 + ($i / 2000), -9.1355)->create();
    }

    $distanceStatements = function (string $url): int {
        DB::enableQueryLog();
        // FLUSHED, not merely enabled. The log ACCUMULATES across enable/disable
        // pairs, so a second measurement in the same test silently counts the
        // first one's statements too — which is exactly how this helper first
        // "proved" that a larger page issues more queries than a smaller one.
        DB::flushQueryLog();
        $this->getJson($url)->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        return collect($queries)->filter(fn ($q) => str_contains($q['query'], 'ST_Distance'))->count();
    };

    // NO `sort=distance`, deliberately. With it, `PlaceQueryBuilder::nearestFirst()` puts ST_Distance
    // in the ORDER BY (and in the keyset WHERE on a cursor page) of the SAME
    // statement — so "one statement mentions ST_Distance" is true whether or not
    // the SELECT column exists, and deleting the column entirely leaves this
    // green. Without the sort, the select list is the only place the expression
    // can come from, which is what the assertion claims to be measuring.
    $near = 'near=38.7169,-9.1355&radius_m=5000';

    // ONE statement, at either page size: distance is a column of the page
    // query, not a value computed per row. A PHP haversine would show zero such
    // statements; an N+1 would scale with the page.
    expect($distanceStatements("/api/v1/places?{$near}&limit=2"))->toBe(1)
        ->and($distanceStatements("/api/v1/places?{$near}&limit=10"))->toBe(1);

    // And the column actually reaches the body. Without this the test measures
    // the query and never checks that the value survives to the caller — the
    // two halves fail independently.
    $body = $this->getJson("/api/v1/places?{$near}&limit=10")->assertOk()->json('data');
    expect(collect($body)->pluck('distance_m')->filter(fn ($d) => $d !== null))->not->toBeEmpty();

    // And the cursor page is served the same way — the second page must not
    // quietly take a different route to the same column.
    $page1 = $this->getJson("/api/v1/places?{$near}&limit=5")->assertOk();
    $cursor = $page1->json('meta.pagination.next_cursor');
    expect($cursor)->not->toBeNull()
        ->and($distanceStatements("/api/v1/places?{$near}&limit=5&cursor=".urlencode($cursor)))->toBe(1);
});

it('422s sort=distance without near', function () {
    $this->getJson('/api/v1/places?sort=distance')
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed');
});

it('422s a malformed near and an out-of-range limit', function () {
    $this->getJson('/api/v1/places?near=garbage')->assertStatus(422);
    $this->getJson('/api/v1/places?near=91,0')->assertStatus(422);
    $this->getJson('/api/v1/places?limit=200')->assertStatus(422);
    $this->getJson('/api/v1/places?limit=0')->assertStatus(422);
});

it('ignores caller-supplied nearLat/nearLng on the LISTING too — same rule, both surfaces', function () {
    // The map hardened this first, and for a while only the map had it: the two
    // requests were copies, so the fix landed on the one being edited. Same
    // input, same column, two answers — a 422 from `/map/places` and a confident
    // 200 measured from (10, 20) here. Both now parse through
    // {@see App\Http\Requests\Concerns\ParsesNearPoint}, and this test exists
    // on the surface that did NOT get the fix, because that is the one a
    // diff-scoped review cannot see.
    Place::factory()->active()->atPoint(38.7169, -9.1355)->create(['name' => 'Near']);

    $this->getJson('/api/v1/places?near=38.7,-9.1,0&nearLat=10&nearLng=20')
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed');
});

it('measures from a position it has ROUNDED, not the nine decimals it was sent', function () {
    // The privacy policy says the position is kept to about ten metres. That is
    // a claim about the SERVER — a client-side rounding is a promise, and any
    // other caller of this public endpoint can send full precision. So the
    // rounding has to bite here, where it is enforced, and the test has to be
    // able to tell the two apart: 0.00004° of latitude is ~4.4 m, which
    // `NEAR_PRECISION` truncates away entirely.
    $place = Place::factory()->active()->atPoint(38.71690, -9.13550)->create(['name' => 'Near']);

    $rounded = $this->getJson('/api/v1/places?near=38.71690,-9.13550')
        ->assertOk()->json('data.0.distance_m');
    $precise = $this->getJson('/api/v1/places?near=38.716904444,-9.135504444')
        ->assertOk()->json('data.0.distance_m');

    // The control: `distance_m` is not simply always 0 — 0.001° of latitude is
    // ~111 m, well clear of the rounding, and it shows up.
    $moved = $this->getJson('/api/v1/places?near=38.71790,-9.13550')
        ->assertOk()->json('data.0.distance_m');

    expect($place)->not->toBeNull()
        ->and((float) $rounded)->toBe(0.0)
        // Identical, because the extra decimals never reached PostGIS. Without
        // the round they differ by ~0.6 m, which `distance_m`'s one decimal
        // place shows.
        ->and((float) $precise)->toBe((float) $rounded)
        ->and((float) $moved)->toBeGreaterThan(100.0);
});

it('filters by influencer_id via source attribution', function () {
    $influencer = Influencer::factory()->create();
    $other = Influencer::factory()->create();

    $mine = Place::factory()->active()->atPoint(38.7, -9.1)->create(['name' => 'Featured']);
    $theirs = Place::factory()->active()->atPoint(38.7, -9.1)->create(['name' => 'Other']);

    foreach ([[$mine, $influencer], [$theirs, $other]] as [$place, $inf]) {
        $post = SourcePost::factory()->create(['influencer_id' => $inf->id]);
        PlaceSource::factory()->create([
            'place_id' => $place->id,
            'source_post_id' => $post->id,
            'share_id' => Share::factory()->create(['source_post_id' => $post->id])->id,
        ]);
    }

    $names = collect(
        $this->getJson('/api/v1/places?influencer_id='.$influencer->id)->assertOk()->json('data')
    )->pluck('name');

    expect($names)->toContain('Featured')->not->toContain('Other');
});

it('filters by tags[] via the pivot (live since T-031)', function () {
    $ramenOnly = Place::factory()->active()->atPoint(38.7, -9.1)->create(['name' => 'RamenOnly']);
    $both = Place::factory()->active()->atPoint(38.7, -9.1)->create(['name' => 'Both']);
    Place::factory()->active()->atPoint(38.7, -9.1)->create(['name' => 'Untagged']);
    $ramen = Tag::factory()->create(['slug' => 'ramen', 'name' => 'Ramen']);
    $sushi = Tag::factory()->create(['slug' => 'sushi', 'name' => 'Sushi']);
    $ramenOnly->tags()->attach($ramen->id, ['source' => 'extraction']);
    $both->tags()->attach([$ramen->id => ['source' => 'extraction'], $sushi->id => ['source' => 'extraction']]);

    $names = collect($this->getJson('/api/v1/places?tags[]=ramen')->assertOk()->json('data'))->pluck('name');
    expect($names)->toContain('RamenOnly')->toContain('Both')->not->toContain('Untagged');

    // Multiple slugs are AND'd — a place must carry EVERY selected tag, so adding
    // a tag narrows the results (only the place with both survives).
    $anded = collect($this->getJson('/api/v1/places?tags[]=ramen&tags[]=sushi')->assertOk()->json('data'))->pluck('name');
    expect($anded)->toContain('Both')->not->toContain('RamenOnly')->not->toContain('Untagged');

    // A slug matching nothing filters everything out (no longer a no-op).
    expect($this->getJson('/api/v1/places?tags[]=nope')->assertOk()->json('data'))->toBe([]);
});

it('exposes rate-limit headers', function () {
    $this->getJson('/api/v1/places')
        ->assertOk()
        ->assertHeader('X-RateLimit-Limit', '120');
});

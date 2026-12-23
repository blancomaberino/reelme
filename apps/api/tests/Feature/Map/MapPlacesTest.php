<?php

use App\Models\Follow;
use App\Models\HiddenPlace;
use App\Models\Influencer;
use App\Models\Place;
use App\Models\PlaceList;
use App\Models\PlaceSource;
use App\Models\Share;
use App\Models\Tag;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

// A small viewport over central London for all cases.
const BBOX = '-0.20,51.45,-0.05,51.55';

function activePlace(float $lat, float $lng, array $attrs = []): Place
{
    return Place::factory()->active()->atPoint($lat, $lng)->create($attrs);
}

it('answers the whole map response from ONE instant', function () {
    // Found by CodeRabbit after the local pass had seen the same shape and let
    // it go. `respond()` built `baseQuery()` twice — once for the count, once
    // for the rows — and each response path minted its own `now()` on top, so a
    // request straddling a minute boundary could report a `total_in_bbox` that
    // counted a place the rows omitted, or a pin whose `open_state` read
    // "Abierto" while `?open_now=1` had just stopped selecting it.
    //
    // Two earlier versions of this test did not bite, and both failures are
    // worth naming because they are the usual ones:
    //
    //  1. `travelTo` FREEZES Carbon. Under a frozen clock four `now()` calls are
    //     indistinguishable from one, so the test guarded the `open_now` filter
    //     rather than the instant (caught in review).
    //  2. A clock that advanced once, at a chosen call number, depends on how
    //     many `now()` calls the middleware happens to make first — so the
    //     boundary landed before the handler and everything read "closed",
    //     which is self-consistent and green.
    //
    // So the fixture alternates instead: one-minute open windows every other
    // minute, and a clock that advances one minute per call. CONSECUTIVE reads
    // therefore always disagree about this place — and in the broken version the
    // count's `now()` and the rows' `now()` are consecutive, with nothing
    // between them that touches the clock, so the starting offset does not
    // matter. (Readers an even number of calls apart would agree; none are.)
    //
    // Fourteen windows, not more: `OpeningSchedule::salvage()` slices to
    // MAX_PERIODS = 14, so a longer list would be silently truncated and the
    // fixture would not be what the code below reads.
    $periods = [];
    for ($i = 0; $i < 14; $i++) {
        $open = 19 * 60 + $i * 2;
        $periods[] = [
            'open_day' => 2,
            'open_time' => sprintf('%02d:%02d', intdiv($open, 60), $open % 60),
            'close_day' => 2,
            'close_time' => sprintf('%02d:%02d', intdiv($open + 1, 60), ($open + 1) % 60),
        ];
    }

    // Inside BBOX (London), like every other fixture here — the TIMEZONE is what
    // puts the place on a Montevideo clock, not its coordinate.
    Place::factory()->active()->atPoint(51.50, -0.12)->create([
        'timezone' => 'America/Montevideo',
        'opening_hours_periods_json' => $periods,
    ]);

    // Installed after the fixture: creating it reads the clock too, and those
    // reads would otherwise eat the ticks this test is counting on.
    // A real closure, not an arrow fn: `fn ()` captures by VALUE, so `$calls++`
    // incremented a copy and the clock never moved — which the counter check at
    // the end caught, doing its job on its first outing.
    $calls = 0;
    Carbon::setTestNow(function () use (&$calls) {
        return Carbon::instance(
            new DateTimeImmutable('2026-09-08 19:00:30', new DateTimeZone('America/Montevideo'))
        )->addMinutes($calls++);
    });

    $res = $this->getJson('/api/v1/map/places?bbox='.BBOX.'&zoom=16&open_now=1')->assertOk();

    $total = $res->json('meta.total_in_bbox');
    $pins = $res->json('data.pins');

    // The AGREEMENT is the property, not any particular verdict: whichever
    // minute the one instant landed in, the count, the rows and the pin's own
    // open/closed answer must describe the same world. With three — `baseQuery()`
    // built twice plus the response path's own read — they describe two.
    expect($pins)->toHaveCount($total);

    if ($total === 1) {
        expect($pins[0]['open_state']['open_now'])->toBeTrue();
    }

    // The clock really did move — otherwise this is the frozen version again,
    // passing for the reason review already rejected.
    expect($calls)->toBeGreaterThan(1)
        // ...and it stayed inside the alternating window. The last one opens at
        // 19:26, so past tick 26 every reader says "closed", all three agree,
        // and this test would go quietly green against any implementation. That
        // is the third way a version of this test has managed to stop biting, so
        // the horizon is asserted rather than assumed: if something upstream
        // starts reading the clock more, this fails loudly instead.
        ->and($calls)->toBeLessThan(26);

    Carbon::setTestNow();
});

it('returns raw pins (no clusters) at high zoom', function () {
    activePlace(51.5117, -0.1300, ['name' => 'Alpha', 'shares_count' => 3]);
    activePlace(51.5000, -0.1000, ['name' => 'Beta']);

    $res = $this->getJson('/api/v1/map/places?bbox='.BBOX.'&zoom=16')->assertOk();

    $res->assertJsonPath('meta.clustered', false)
        ->assertJsonPath('meta.total_in_bbox', 2)
        ->assertJsonCount(0, 'data.clusters')
        ->assertJsonCount(2, 'data.pins');

    $pin = collect($res->json('data.pins'))->firstWhere('name', 'Alpha');
    expect($pin)->toMatchArray(['type' => 'place', 'source_count' => 3, 'has_active_offer' => false, 'status' => 'active'])
        ->and(round($pin['lat'], 4))->toBe(51.5117)
        ->and(round($pin['lng'], 4))->toBe(-0.13);
});

it('grid-clusters co-located places at low zoom and leaves distant ones as pins', function () {
    // Two places in the same grid cell → one cluster.
    activePlace(51.5117, -0.1300, ['name' => 'C1']);
    activePlace(51.5118, -0.1301, ['name' => 'C2']);
    // A far-apart place in the same bbox → a singleton pin.
    activePlace(51.4700, -0.0700, ['name' => 'Lonely']);

    $res = $this->getJson('/api/v1/map/places?bbox='.BBOX.'&zoom=12')->assertOk();

    $res->assertJsonPath('meta.clustered', true)
        ->assertJsonPath('meta.total_in_bbox', 3)
        ->assertJsonCount(1, 'data.clusters')
        ->assertJsonCount(1, 'data.pins');

    $cluster = $res->json('data.clusters.0');
    expect($cluster['type'])->toBe('cluster')
        ->and($cluster['count'])->toBe(2)
        ->and($cluster['cluster_id'])->toStartWith('12:')
        ->and($cluster['expand']['bbox'])->toHaveCount(4);
    expect($res->json('data.pins.0.name'))->toBe('Lonely');
});

it('applies cuisine and price_range filters and keeps total_in_bbox consistent', function () {
    activePlace(51.5117, -0.1300, ['name' => 'Thai Spot', 'cuisine_primary' => 'thai', 'price_range' => 2]);
    activePlace(51.5000, -0.1000, ['name' => 'Pizza Spot', 'cuisine_primary' => 'pizza', 'price_range' => 3]);

    $res = $this->getJson('/api/v1/map/places?bbox='.BBOX.'&zoom=16&cuisine=thai')->assertOk();
    expect(collect($res->json('data.pins'))->pluck('name'))->toContain('Thai Spot')->not->toContain('Pizza Spot');
    expect($res->json('meta.total_in_bbox'))->toBe(1);

    $res = $this->getJson('/api/v1/map/places?bbox='.BBOX.'&zoom=16&price_range=3')->assertOk();
    expect(collect($res->json('data.pins'))->pluck('name'))->toContain('Pizza Spot')->not->toContain('Thai Spot');
});

it('total_in_bbox equals pins + sum of cluster counts (clustered path)', function () {
    activePlace(51.5117, -0.1300);
    activePlace(51.5118, -0.1301); // same cell → cluster of 2
    activePlace(51.4700, -0.0700); // distinct cell → pin

    $res = $this->getJson('/api/v1/map/places?bbox='.BBOX.'&zoom=12')->assertOk();
    $pins = count($res->json('data.pins'));
    $clustered = collect($res->json('data.clusters'))->sum('count');

    expect($pins + $clustered)->toBe($res->json('meta.total_in_bbox'));
});

it('excludes merged and pending-elsewhere places but includes pending in-view', function () {
    activePlace(51.5117, -0.1300, ['name' => 'Active']);
    Place::factory()->atPoint(51.5100, -0.1200)->create(['name' => 'PendingInView']); // pending default
    Place::factory()->active()->atPoint(51.5100, -0.1200)->create(['name' => 'Merged', 'status' => 'merged']);
    activePlace(60.0, 10.0, ['name' => 'OutOfView']);

    $names = collect($this->getJson('/api/v1/map/places?bbox='.BBOX.'&zoom=16')->assertOk()->json('data.pins'))
        ->pluck('name');

    expect($names)->toContain('Active', 'PendingInView')
        ->not->toContain('Merged', 'OutOfView');
});

it('surfaces the primary source influencer as top_influencer', function () {
    $place = activePlace(51.5117, -0.1300, ['name' => 'WithInfluencer']);
    $share = Share::factory()->create();
    $share->sourcePost->influencer()->associate(Influencer::factory()->create(['handle' => 'noodle.hunter', 'display_name' => 'Noodle Hunter']));
    $share->sourcePost->save();
    PlaceSource::factory()->primary()->create([
        'place_id' => $place->id,
        'share_id' => $share->id,
        'source_post_id' => $share->source_post_id,
    ]);

    $pin = collect($this->getJson('/api/v1/map/places?bbox='.BBOX.'&zoom=16')->json('data.pins'))
        ->firstWhere('name', 'WithInfluencer');

    expect($pin['top_influencer'])->toMatchArray(['handle' => 'noodle.hunter', 'display_name' => 'Noodle Hunter']);
});

it('exposes the primary source poster as thumbnail_url, and null when there is none', function () {
    // A place whose primary source post carries an oEmbed poster.
    $withPhoto = activePlace(51.5117, -0.1300, ['name' => 'WithPhoto']);
    $share = Share::factory()->create();
    $share->sourcePost->update(['oembed_json' => ['thumbnail_url' => 'https://cdn.example/reel.jpg']]);
    PlaceSource::factory()->primary()->create([
        'place_id' => $withPhoto->id,
        'share_id' => $share->id,
        'source_post_id' => $share->source_post_id,
    ]);

    // A place with no source at all → no imagery.
    activePlace(51.5000, -0.1000, ['name' => 'NoPhoto']);

    $pins = collect($this->getJson('/api/v1/map/places?bbox='.BBOX.'&zoom=16')->json('data.pins'));

    expect($pins->firstWhere('name', 'WithPhoto')['thumbnail_url'])->toBe('https://cdn.example/reel.jpg')
        ->and($pins->firstWhere('name', 'NoPhoto')['thumbnail_url'])->toBeNull();
});

it('filters to the caller’s own places with filter=mine — shared ∪ saved (T-071)', function () {
    $user = User::factory()->create();
    $mine = activePlace(51.5117, -0.1300, ['name' => 'Mine']);
    $saved = activePlace(51.5050, -0.1200, ['name' => 'Saved']);
    activePlace(51.5000, -0.1000, ['name' => 'Someone else']);

    // Shared: a PUBLISHED share of mine resolving to the place.
    $share = Share::factory()->for($user)->published()->create();
    PlaceSource::factory()->create(['place_id' => $mine->id, 'share_id' => $share->id, 'source_post_id' => $share->source_post_id]);

    // Saved: the place sits in one of my lists (no share of mine).
    $list = PlaceList::factory()->for($user)->create();
    $list->items()->create(['place_id' => $saved->id, 'position' => 1]);

    Sanctum::actingAs($user);
    $names = collect($this->getJson('/api/v1/map/places?bbox='.BBOX.'&zoom=16&filter=mine')->assertOk()->json('data.pins'))
        ->pluck('name');

    expect($names)->toContain('Mine')->toContain('Saved')->not->toContain('Someone else');
});

it('excludes a place I soft-hid from filter=mine (per-place hide, T-071)', function () {
    $user = User::factory()->create();
    $hidden = activePlace(51.5117, -0.1300, ['name' => 'Hidden']);

    $share = Share::factory()->for($user)->published()->create();
    PlaceSource::factory()->create(['place_id' => $hidden->id, 'share_id' => $share->id, 'source_post_id' => $share->source_post_id]);
    // "Remove from my collection" (T-071) is a per-place hide.
    HiddenPlace::create(['user_id' => $user->id, 'place_id' => $hidden->id]);

    Sanctum::actingAs($user);
    $names = collect($this->getJson('/api/v1/map/places?bbox='.BBOX.'&zoom=16&filter=mine')->assertOk()->json('data.pins'))
        ->pluck('name');

    expect($names)->not->toContain('Hidden');
});

it('does not count a non-published share toward filter=mine (T-071)', function () {
    $user = User::factory()->create();
    $pending = activePlace(51.5117, -0.1300, ['name' => 'PendingShare']);

    // A share still in review — no published contribution yet.
    $share = Share::factory()->for($user)->review()->create();
    PlaceSource::factory()->create(['place_id' => $pending->id, 'share_id' => $share->id, 'source_post_id' => $share->source_post_id]);

    Sanctum::actingAs($user);
    $names = collect($this->getJson('/api/v1/map/places?bbox='.BBOX.'&zoom=16&filter=mine')->assertOk()->json('data.pins'))
        ->pluck('name');

    expect($names)->not->toContain('PendingShare');
});

it('requires auth for filter=mine and filter=following', function () {
    $this->getJson('/api/v1/map/places?bbox='.BBOX.'&zoom=16&filter=mine')->assertStatus(401);
    $this->getJson('/api/v1/map/places?bbox='.BBOX.'&zoom=16&filter=following')->assertStatus(401);
});

it('filters to followed accounts with filter=following (T-037)', function () {
    $me = User::factory()->create();
    $followedUser = User::factory()->create(['is_public' => true]);
    $followedInfluencer = Influencer::factory()->create();

    // Place A: shared (and PUBLISHED — attribution requires it) by a followed user.
    $a = activePlace(51.5117, -0.1300, ['name' => 'ByFollowedUser']);
    $shareA = Share::factory()->for($followedUser)->create(['status' => 'published', 'published_at' => now()]);
    PlaceSource::factory()->create(['place_id' => $a->id, 'share_id' => $shareA->id, 'source_post_id' => $shareA->source_post_id]);

    // Place B: credited to a followed influencer (shared by a stranger).
    $b = activePlace(51.5000, -0.1000, ['name' => 'ByFollowedInfluencer']);
    $shareB = Share::factory()->create(['status' => 'published', 'published_at' => now()]);
    $shareB->sourcePost->influencer()->associate($followedInfluencer);
    $shareB->sourcePost->save();
    PlaceSource::factory()->create(['place_id' => $b->id, 'share_id' => $shareB->id, 'source_post_id' => $shareB->source_post_id]);

    // Place C: unrelated.
    activePlace(51.5200, -0.1100, ['name' => 'Unrelated']);

    Follow::create(['follower_user_id' => $me->id, 'followee_type' => 'user', 'followee_id' => $followedUser->id]);
    Follow::create(['follower_user_id' => $me->id, 'followee_type' => 'influencer', 'followee_id' => $followedInfluencer->id]);

    Sanctum::actingAs($me);
    $names = collect($this->getJson('/api/v1/map/places?bbox='.BBOX.'&zoom=16&filter=following')->assertOk()->json('data.pins'))
        ->pluck('name');

    expect($names)->toContain('ByFollowedUser', 'ByFollowedInfluencer')
        ->not->toContain('Unrelated');
});

it('rejects a bad bbox with a validation_failed envelope', function () {
    $this->getJson('/api/v1/map/places?bbox=-0.05,51.45,-0.20,51.55&zoom=12') // maxLng < minLng
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed');

    $this->getJson('/api/v1/map/places?bbox='.BBOX.'&zoom=99')
        ->assertStatus(422);

    // A globe-spanning bbox would make an invalid geography envelope → guarded.
    $this->getJson('/api/v1/map/places?bbox=-180,-90,180,90&zoom=3')
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed');
});

it('exposes rate-limit headers', function () {
    $this->getJson('/api/v1/map/places?bbox='.BBOX.'&zoom=16')
        ->assertOk()
        ->assertHeader('X-RateLimit-Limit', '120');
});

it('filters map pins by tags[] via the pivot (live since T-031)', function () {
    $tagged = activePlace(51.5117, -0.1300, ['name' => 'Tagged']);
    activePlace(51.5000, -0.1000, ['name' => 'Untagged']);
    $tag = Tag::factory()->create(['slug' => 'ramen', 'name' => 'Ramen']);
    $tagged->tags()->attach($tag->id, ['source' => 'extraction']);

    $res = $this->getJson('/api/v1/map/places?bbox='.BBOX.'&zoom=16&tags[]=ramen')->assertOk();

    $names = collect($res->json('data.pins'))->pluck('name');
    expect($names)->toContain('Tagged')->not->toContain('Untagged');
    $res->assertJsonPath('meta.total_in_bbox', 1);

    // The pin payload itself now carries the tag slugs (was [] until T-031).
    $pin = collect($res->json('data.pins'))->firstWhere('name', 'Tagged');
    expect($pin['tags'])->toBe(['ramen']);
});

it('AND-filters map pins when multiple tags[] are given', function () {
    $both = activePlace(51.5117, -0.1300, ['name' => 'Both']);
    $ramenOnly = activePlace(51.5100, -0.1200, ['name' => 'RamenOnly']);
    $ramen = Tag::factory()->create(['slug' => 'ramen', 'name' => 'Ramen']);
    $sushi = Tag::factory()->create(['slug' => 'sushi', 'name' => 'Sushi']);
    $both->tags()->attach([$ramen->id => ['source' => 'extraction'], $sushi->id => ['source' => 'extraction']]);
    $ramenOnly->tags()->attach($ramen->id, ['source' => 'extraction']);

    // Selecting two tags narrows to pins carrying BOTH — not either one.
    $res = $this->getJson('/api/v1/map/places?bbox='.BBOX.'&zoom=16&tags[]=ramen&tags[]=sushi')->assertOk();

    $names = collect($res->json('data.pins'))->pluck('name');
    expect($names)->toContain('Both')->not->toContain('RamenOnly');
    $res->assertJsonPath('meta.total_in_bbox', 1);
});

it('restricts the map to an owned list when ?list is given', function () {
    $user = User::factory()->create();
    $inList = activePlace(51.50, -0.12, ['name' => 'In List']);
    activePlace(51.51, -0.13, ['name' => 'Not In List']);
    $list = PlaceList::factory()->for($user)->create();
    $list->items()->create(['place_id' => $inList->id, 'position' => 1]);

    Sanctum::actingAs($user);
    $names = collect($this->getJson('/api/v1/map/places?bbox='.BBOX."&zoom=16&list={$list->id}")->assertOk()->json('data.pins'))
        ->pluck('name');
    expect($names->all())->toEqual(['In List']);
});

it('answers a list for a frame as wide as its places', function (array $here, array $there, string $bbox, int $zoom) {
    // Frames like the ones the app opens for these two lists. The span cap is for boxes that
    // nothing else bounds; a list is bounded by its own rows.
    $user = User::factory()->create();
    $list = PlaceList::factory()->for($user)->create();
    foreach ([activePlace(...$here), activePlace(...$there)] as $place) {
        $list->items()->create(['place_id' => $place->id, 'position' => 1]);
    }
    activePlace(10.0, -30.0, ['name' => 'Not In List']);
    activePlace(...$here, attrs: ['name' => 'Not In List either']);

    Sanctum::actingAs($user);
    $res = $this->getJson("/api/v1/map/places?bbox={$bbox}&zoom={$zoom}&list={$list->id}")->assertOk();

    expect(collect($res->json('data.pins'))->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all())
        ->toBe($list->items()->pluck('place_id')->sort()->values()->all())
        ->and($res->json('meta.total_in_bbox'))->toBe(2);
})->with([
    'Montevideo and Madrid' => [[-34.9011, -56.1645], [40.4168, -3.7038], '-96.029600,-85.000000,36.169600,85.000000', 2],
    'either side of the 180° meridian' => [[-18.1416, 178.4419], [-13.8333, -171.7667], '-180.000000,-21.368000,180.000000,-10.532000', 1],
]);

it('still leaves out a place of the list that is outside a wide frame', function () {
    $user = User::factory()->create();
    $list = PlaceList::factory()->for($user)->create();
    foreach ([activePlace(-34.9, -56.16), activePlace(35.68, 139.69, ['name' => 'Tokyo'])] as $place) {
        $list->items()->create(['place_id' => $place->id, 'position' => 1]);
    }

    Sanctum::actingAs($user);
    $this->getJson("/api/v1/map/places?bbox=-96,-85,36,85&zoom=2&list={$list->id}")
        ->assertOk()->assertJsonPath('meta.total_in_bbox', 1);
});

it('keeps the span cap wherever a list does not bound the answer', function () {
    $user = User::factory()->create();
    $influencer = Influencer::factory()->create();
    $list = PlaceList::factory()->for($user)->create();
    $wide = 'bbox=-96,-85,36,85&zoom=2';
    Sanctum::actingAs($user);

    // The creator and profile maps take the same request and ignore its `list`.
    foreach ([
        "/map/places?{$wide}",
        "/map/places?{$wide}&list=0",
        "/map/places?{$wide}&filter=mine",
        // Too wide one way only.
        '/map/places?bbox=-50,0,41,10&zoom=2',
        '/map/places?bbox=0,-50,10,41&zoom=2',
        "/influencers/{$influencer->id}/map?{$wide}&list={$list->id}",
        "/users/{$user->username}/map?{$wide}&list={$list->id}",
    ] as $path) {
        $details = $this->getJson("/api/v1{$path}")->assertStatus(422)->json('error.details');
        expect($details)->toBe(['bbox' => ['The viewport is too large; zoom in.']], $path);
    }
});

it('says nothing about a list you cannot open, however wide the frame', function () {
    $list = PlaceList::factory()->create();
    $path = "/api/v1/map/places?bbox=-96,-85,36,85&zoom=2&list={$list->id}";
    $this->getJson($path)->assertUnauthorized();

    Sanctum::actingAs(User::factory()->create());
    $this->getJson($path)->assertNotFound();
});

it('requires auth for the list filter and 404s a list you do not own', function () {
    $list = PlaceList::factory()->create(); // someone else's
    $this->getJson('/api/v1/map/places?bbox='.BBOX."&zoom=16&list={$list->id}")->assertUnauthorized();

    Sanctum::actingAs(User::factory()->create());
    $this->getJson('/api/v1/map/places?bbox='.BBOX."&zoom=16&list={$list->id}")->assertNotFound();
});

it('does not open a personal list on the map to somebody with a stray membership of it', function () {
    [$owner, $other] = User::factory()->count(2)->create();
    $list = PlaceList::factory()->for($owner)->create();
    $list->members()->create(['user_id' => $other->id]);

    Sanctum::actingAs($other);
    $this->getJson('/api/v1/map/places?bbox='.BBOX."&zoom=16&list={$list->id}")->assertNotFound();
});

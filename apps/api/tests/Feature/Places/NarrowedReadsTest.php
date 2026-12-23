<?php

use App\Models\AnalysisRun;
use App\Models\Follow;
use App\Models\Influencer;
use App\Models\MediaAsset;
use App\Models\Offer;
use App\Models\Place;
use App\Models\PlaceClaim;
use App\Models\PlaceList;
use App\Models\PlaceSource;
use App\Models\Share;
use App\Models\SourcePost;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

/*
| T-184: lists and the map load the columns they show, not whole rows. A column
| that is read but was not loaded is null, so a card would lose a field without an
| error. Eloquent reports each such read; no endpoint may cause one.
*/

afterEach(function () {
    Model::preventAccessingMissingAttributes(false);
    Model::handleMissingAttributeViolationUsing(null);
});

/** A place with a video behind it, on my map, in my list, with an offer, run by me. */
function placeOnEverySurface(User $me): Place
{
    $place = Place::factory()->active()->atPoint(-34.9011, -56.1645)->create([
        'name' => 'Narrowed Bar',
        'timezone' => 'America/Montevideo',
        'opening_hours_periods_json' => [['open_day' => 0, 'open_time' => '00:00', 'close_day' => null, 'close_time' => null]],
        'gallery_json' => [['url' => 'https://img.test/gallery.jpg']],
        'google_reviews_json' => [['text' => 'Great']],
    ]);
    $share = publishedShare($place, sharer: $me);
    $share->publishedPlaceSource->update(['is_primary' => true]);
    $share->sourcePost->update(['caption' => 'Dinner at Narrowed Bar']);
    // Not a thumbnail: the card falls through to the oEmbed poster.
    MediaAsset::factory()->keyframe()->create(['source_post_id' => $share->source_post_id]);
    PlaceList::factory()->for($me)->public()->create()
        ->items()->create(['place_id' => $place->id, 'position' => 1]);
    PlaceList::factory()->for($me)->create(['is_group' => true])
        ->items()->create(['place_id' => $place->id, 'position' => 1]);
    Offer::factory()->active()->create(['place_id' => $place->id]);
    PlaceClaim::factory()->verified()->create(['place_id' => $place->id, 'user_id' => $me->id]);

    $share->sourcePost->forceFill(['transcript_json' => ['text' => 'Welcome']])->save();
    AnalysisRun::factory()->create(['share_id' => $share->id, 'result_json' => ['name' => 'Not chosen']]);
    $share->analysisRun()->associate(AnalysisRun::factory()->create(['share_id' => $share->id, 'result_json' => ['name' => 'Narrowed Bar']]))->save();

    return $place;
}

it('loads every column its response reads, and no large one it does not', function (string $url) {
    $me = User::factory()->create(['is_public' => true, 'username' => 'narrow']);
    placeOnEverySurface($me);
    $url = strtr($url, ['{place}' => Place::sole()->id, '{list}' => PlaceList::firstWhere('is_group', false)->id, '{slug}' => PlaceList::firstWhere('is_group', false)->public_slug, '{group}' => PlaceList::firstWhere('is_group', true)->id, '{share}' => Share::sole()->id, '{influencer}' => Share::sole()->sourcePost->influencer_id]);
    Sanctum::actingAs($me);

    // Aliases a query adds only on some surfaces (`distance`, `mine_saved`) are
    // absent by design; a column of the table is not.
    $unloaded = [];
    Model::preventAccessingMissingAttributes();
    Model::handleMissingAttributeViolationUsing(function (Model $model, string $key) use (&$unloaded) {
        if (Schema::hasColumn($model->getTable(), $key)) {
            $unloaded[] = $model->getTable().'.'.$key;
        }
    });

    // A URL about one place loads that place whole.
    $onePlace = str_starts_with($url, 'places/');
    $large = [];
    // Every read counts, except in search: the engine the tests run on reads whole
    // places to match them, which Meilisearch does not, so there only the last does.
    $lastOnly = str_starts_with($url, 'search');
    $unused = function (string $class, array $columns) use (&$large, $lastOnly) {
        $class::retrieved(function (Model $model) use (&$large, $lastOnly, $columns) {
            $found = array_values(array_intersect($columns, array_keys($model->getAttributes())));
            $large[$model::class] = $lastOnly ? $found : [...$large[$model::class] ?? [], ...$found];
        });
    };
    $unused(SourcePost::class, ['transcript_json']);
    if (! $onePlace) {
        $unused(Place::class, ['gallery_json', 'google_reviews_json']);
        $unused(PlaceSource::class, ['extraction_snapshot_json']);
    }
    $results = [];
    AnalysisRun::retrieved(function (AnalysisRun $run) use (&$results) {
        $results[] = $run->getAttributes()['result_json'] ?? '';
    });

    $body = $this->getJson('/api/v1/'.$url)->assertOk()->getContent();

    expect($body)->toContain('Narrowed Bar')
        ->and(array_unique($unloaded))->toBe([])
        ->and(array_filter($large))->toBe([])
        ->and(implode($results))->not->toContain('Not chosen');
})->with([
    'map' => ['map/places?bbox=-56.20,-34.95,-56.10,-34.85&zoom=16&near=-34.9,-56.16'],
    'place with its sources' => ['places/{place}?include=sources,offers'],
    'sources of a place' => ['places/{place}/sources'],
    'browse' => ['places?near=-34.9,-56.16'],
    'my places' => ['me/places'],
    'my venues' => ['me/venues'],
    'a user\'s places' => ['users/narrow/places'],
    'an influencer\'s places' => ['influencers/{influencer}/places'],
    'my list' => ['me/lists/{list}'],
    'my group' => ['me/lists/{group}'],
    'a group\'s map' => ['map/places?bbox=-179,-80,179,80&zoom=16&list={group}'],
    'a public list' => ['lists/{slug}'],
    'feed' => ['feed'],
    'profile' => ['users/narrow'],
    'my shares' => ['shares'],
    'one share' => ['shares/{share}'],
    'offers' => ['offers'],
    'search' => ['search?q=Narrowed'],
]);

// These are read with `??`, which hides an unloaded column from the test above.
it('falls back from the place\'s picture to its main image to the video\'s poster', function () {
    $me = User::factory()->create();
    $place = placeOnEverySurface($me);
    $place->update(['thumbnail_url' => 'https://img.test/marker.jpg', 'image_url' => 'https://img.test/main.jpg', 'google_rating' => 4.5, 'google_rating_count' => 77]);
    Share::sole()->sourcePost->update(['oembed_json' => ['thumbnail_url' => 'https://img.test/poster.jpg']]);
    Sanctum::actingAs($me);

    $pictures = fn () => [
        $this->getJson('/api/v1/me/places')->json('data.0.thumbnail_url'),
        $this->getJson('/api/v1/map/places?bbox=-56.20,-34.95,-56.10,-34.85&zoom=16')->json('data.pins.0.thumbnail_url'),
    ];

    expect($pictures())->each->toBe('https://img.test/marker.jpg')
        ->and($this->getJson('/api/v1/me/places')->json('data.0'))
        ->rating->google->toBe(['value' => 4.5, 'count' => 77])
        ->open_state->open_now->toBeTrue();
    $place->update(['thumbnail_url' => null]);
    expect($pictures())->each->toBe('https://img.test/main.jpg');
    $place->update(['image_url' => null]);
    expect($pictures())->each->toBe('https://img.test/poster.jpg')
        ->and($this->getJson('/api/v1/feed')->json('data.0.source_post.thumbnail_url'))->toBe('https://img.test/poster.jpg');
});

it('shows the oldest thumbnail of a video, and does not load its frames', function () {
    $me = User::factory()->create();
    $share = publishedShare(Place::factory()->active()->atPoint(-34.9011, -56.1645)->create(), sharer: $me);
    $share->publishedPlaceSource->update(['is_primary' => true]);
    $asset = fn (int $id, string $kind, string $path) => MediaAsset::factory()
        ->create(['id' => $id, 'source_post_id' => $share->source_post_id, 'kind' => $kind, 'storage_path' => $path]);
    // The older one is written last, where an unordered read finds it second.
    $asset(900003, 'thumbnail', 'newer.jpg');
    $asset(900002, 'thumbnail', 'oldest.jpg');
    $asset(900001, 'keyframe', 'frame.jpg');
    Sanctum::actingAs($me);
    $loaded = [];
    MediaAsset::retrieved(function (MediaAsset $asset) use (&$loaded) {
        $loaded[] = $asset->kind->value;
    });

    expect($this->getJson('/api/v1/me/places')->json('data.0.thumbnail_url'))->toContain('oldest.jpg')
        ->and($this->getJson('/api/v1/feed')->json('data.0.source_post.thumbnail_url'))->toContain('oldest.jpg')
        ->and($this->getJson('/api/v1/map/places?bbox=-56.20,-34.95,-56.10,-34.85&zoom=16')->json('data.pins.0.thumbnail_url'))->toContain('oldest.jpg')
        ->and($this->getJson('/api/v1/places/'.Place::sole()->id.'/sources')->json('data.0.source_post.thumbnail_url'))->toContain('oldest.jpg')
        ->and(array_unique($loaded))->toBe(['thumbnail']);
});

it('keeps out of my places what another person shared or saved, and what I did not publish', function () {
    [$me, $other] = User::factory()->count(2)->create();
    $place = fn (string $name, array $attrs = []) => Place::factory()->active()->create(['name' => $name, ...$attrs]);

    publishedShare($place('Mine'), sharer: $me);
    publishedShare($place('Theirs'), sharer: $other);
    publishedShare($place('Not published'), sharer: $me)->forceFill(['status' => 'review'])->save();
    publishedShare($place('Merged', ['merged_into_place_id' => $place('Survivor')->id]), sharer: $me);
    PlaceList::factory()->for($me)->create()->items()->create(['place_id' => $place('Saved')->id, 'position' => 1]);
    PlaceList::factory()->for($other)->create()->items()->create(['place_id' => $place('Saved by them')->id, 'position' => 1]);

    expect(Place::query()->publiclyVisible()->mine($me)->orderBy('name')->pluck('name')->all())->toBe(['Mine', 'Saved']);
});

it('credits a followed account only for its own published shares', function () {
    [$me, $other] = User::factory()->count(2)->create();
    // Each account I follow has the id of one of the other kind that I do not.
    $followed = Influencer::factory()->create(['id' => 900002]);
    $sameIdUser = User::factory()->create(['id' => 900002]);
    $sharer = User::factory()->create(['id' => 900001]);
    $sameId = Influencer::factory()->create(['id' => 900001]);

    $share = function (string $name, ?User $by = null, ?Influencer $credit = null, string $status = 'published') {
        $share = publishedShare(Place::factory()->active()->create(['name' => $name]), sharer: $by ?? User::factory()->create());
        $share->sourcePost->influencer()->associate($credit)->save();
        $share->forceFill(['status' => $status])->save();
    };
    $share('By person', by: $sharer);
    $share('By influencer', credit: $followed);
    $share('Influencer with the person\'s id', credit: $sameId);
    $share('Person with the influencer\'s id', by: $sameIdUser);
    $share('Unpublished by person', by: $sharer, status: 'review');
    $share('Unpublished by influencer', credit: $followed, status: 'failed');
    $share('Followed by somebody else', by: $other);

    $follow = fn (User $who, string $type, int $id) => Follow::create(['follower_user_id' => $who->id, 'followee_type' => $type, 'followee_id' => $id]);
    $follow($me, 'user', $sharer->id);
    $follow($me, 'influencer', $followed->id);
    $follow($sharer, 'user', $other->id);

    expect(Place::query()->followedBy($me)->orderBy('name')->pluck('name')->all())->toBe(['By influencer', 'By person']);
});

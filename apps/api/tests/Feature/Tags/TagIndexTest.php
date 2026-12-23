<?php

use App\Enums\PlaceStatus;
use App\Enums\TagKind;
use App\Models\Place;
use App\Models\Tag;
use App\Repositories\Contracts\TagRepository;
use App\Support\KeysetCursor;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Every row of a tag list, walked one per page. Stops after ten pages, more than
 * any test here makes, so a cursor that never ends fails instead of hanging.
 *
 * @return list<array<string, mixed>>
 */
function tagsOneByOne(string $query): array
{
    $rows = [];
    $cursor = '';
    $pages = 0;
    do {
        $page = test()->getJson("/api/v1/tags?limit=1&{$query}&cursor=".urlencode($cursor))->assertOk();
        array_push($rows, ...$page->json('data'));
        $cursor = $page->json('meta.pagination.next_cursor');
    } while ($cursor !== null && ++$pages < 10);

    return $rows;
}

it('lists tags alphabetically in the {data, meta} envelope', function () {
    Tag::factory()->ofKind(TagKind::Cuisine)->create(['name' => 'Noodles', 'slug' => 'noodles']);
    Tag::factory()->ofKind(TagKind::Vibe)->create(['name' => 'Casual', 'slug' => 'casual']);

    $res = $this->getJson('/api/v1/tags')->assertOk();

    expect(collect($res->json('data'))->pluck('slug')->all())->toBe(['casual', 'noodles'])
        ->and($res->json('data.0.kind'))->toBe('vibe')
        ->and($res->json('meta.pagination'))->toHaveKeys(['next_cursor', 'prev_cursor', 'limit']);
});

it('prefix-matches ?q= against slug and name', function () {
    Tag::factory()->create(['name' => 'Noodles', 'slug' => 'noodles']);
    Tag::factory()->create(['name' => 'Hand-Pulled Noodles', 'slug' => 'hand-pulled-noodles']);
    Tag::factory()->create(['name' => 'Sushi', 'slug' => 'sushi']);

    $slugs = collect($this->getJson('/api/v1/tags?q=noo')->assertOk()->json('data'))->pluck('slug');

    expect($slugs)->toContain('noodles')->not->toContain('sushi', 'hand-pulled-noodles');

    // name prefix (case-insensitive) also matches.
    $byName = collect($this->getJson('/api/v1/tags?q=hand')->assertOk()->json('data'))->pluck('slug');
    expect($byName)->toContain('hand-pulled-noodles');
});

it('orders by usage with ?popular=1 and paginates through ties', function () {
    // Creation order is deliberately NOT popularity order (asc or desc), so an
    // id-ordered fall-through produces different pages.
    $warm = Tag::factory()->create(['slug' => 'warm']);      // 1 use, id 1
    $hot = Tag::factory()->create(['slug' => 'zzz-hot']);    // 3 uses, id 2
    $tied = Tag::factory()->create(['slug' => 'tied']);      // 1 use, id 3
    Tag::factory()->create(['slug' => 'aaa-cold']);          // 0 uses, id 4

    $places = Place::factory()->active()->atPoint(51.5, -0.13)->count(3)->create();
    $hot->places()->attach($places->pluck('id'));
    $warm->places()->attach($places->take(1)->pluck('id'));
    $tied->places()->attach($places->take(1)->pluck('id'));

    // The warm/tied tie (both count=1, id-desc tiebreak) crosses the boundary.
    $page1 = $this->getJson('/api/v1/tags?popular=1&limit=2')->assertOk();
    expect(collect($page1->json('data'))->pluck('slug')->all())->toBe(['zzz-hot', 'tied'])
        ->and($page1->json('data.0.places_count'))->toBe(3);

    $cursor = $page1->json('meta.pagination.next_cursor');
    $page2 = $this->getJson('/api/v1/tags?popular=1&limit=2&cursor='.urlencode($cursor))->assertOk();
    expect(collect($page2->json('data'))->pluck('slug')->all())->toBe(['warm', 'aaa-cold'])
        ->and($page2->json('meta.pagination.next_cursor'))->toBeNull();
});

it('walks alpha pages via cursor without duplicates or gaps', function () {
    foreach (['delta', 'alpha', 'charlie', 'bravo', 'echo'] as $slug) {
        Tag::factory()->create(['slug' => $slug, 'name' => ucfirst($slug)]);
    }

    $page1 = $this->getJson('/api/v1/tags?limit=2')->assertOk();
    expect(collect($page1->json('data'))->pluck('slug')->all())->toBe(['alpha', 'bravo']);

    $page2 = $this->getJson('/api/v1/tags?limit=2&cursor='.urlencode($page1->json('meta.pagination.next_cursor')))->assertOk();
    expect(collect($page2->json('data'))->pluck('slug')->all())->toBe(['charlie', 'delta']);

    $page3 = $this->getJson('/api/v1/tags?limit=2&cursor='.urlencode($page2->json('meta.pagination.next_cursor')))->assertOk();
    expect(collect($page3->json('data'))->pluck('slug')->all())->toBe(['echo'])
        ->and($page3->json('meta.pagination.next_cursor'))->toBeNull();
});

it('rejects a cursor minted for the other tag ordering', function () {
    Tag::factory()->count(3)->create();

    $cursor = $this->getJson('/api/v1/tags?limit=1')->json('meta.pagination.next_cursor');

    $this->getJson('/api/v1/tags?popular=1&limit=1&cursor='.urlencode($cursor))
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed');
});

it('exposes rate-limit headers', function () {
    $this->getJson('/api/v1/tags')
        ->assertOk()
        ->assertHeader('X-RateLimit-Limit', '120');
});

it('treats LIKE metacharacters in ?q= as literals', function () {
    Tag::factory()->create(['name' => 'Noodles', 'slug' => 'noodles']);
    Tag::factory()->create(['name' => '100% Vegan', 'slug' => '100-vegan']);

    // "%" must not act as a wildcard that matches everything.
    expect($this->getJson('/api/v1/tags?q='.urlencode('%'))->assertOk()->json('data'))->toBe([]);
    expect($this->getJson('/api/v1/tags?q='.urlencode('100% v'))->assertOk()->json('data'))
        ->toHaveCount(1);

    // "_" must not act as a single-char wildcard either.
    Tag::factory()->create(['name' => 'a_b', 'slug' => 'ab-lit']);
    Tag::factory()->create(['name' => 'axb', 'slug' => 'axb']);
    expect(collect($this->getJson('/api/v1/tags?q='.urlencode('a_'))->assertOk()->json('data'))->pluck('slug')->all())
        ->toBe(['ab-lit']);
});

it('counts only places people can see, and pages the popular list by that same count', function () {
    // Seen by id alone, or by every place, these come out in another order.
    [$one, $none, $two] = array_map(
        fn (string $slug) => Tag::factory()->create(['slug' => $slug]),
        ['one-visible', 'only-hidden', 'two-visible'],
    );
    $visible = Place::factory()->active()->atPoint(51.5, -0.13)->count(2)->create();
    $unseen = [
        Place::factory()->atPoint(51.5, -0.13)->create(['status' => PlaceStatus::Hidden])->id,
        Place::factory()->active()->atPoint(51.5, -0.13)->create(['merged_into_place_id' => $visible[0]->id])->id,
    ];
    $one->places()->attach([$visible[0]->id, ...$unseen]);
    $none->places()->attach($unseen);
    $two->places()->attach($visible->pluck('id'));

    $rows = tagsOneByOne('popular=1');

    expect(array_column($rows, 'places_count', 'slug'))
        ->toBe(['two-visible' => 2, 'one-visible' => 1, 'only-hidden' => 0])
        ->and($rows)->toHaveCount(3);
});

it('keeps the search on every page of it', function (string $popular) {
    // One that does not match on each side of the others, by name and by id.
    foreach (['arroz', 'pasta', 'pasta-seca', 'pastel', 'zumo'] as $slug) {
        Tag::factory()->create(['slug' => $slug, 'name' => ucfirst($slug)]);
    }

    $slugs = array_column(tagsOneByOne("q=past{$popular}"), 'slug');
    sort($slugs);
    expect($slugs)->toBe(['pasta', 'pasta-seca', 'pastel']);
})->with(['by name' => [''], 'most used' => ['&popular=1']]);

it('takes a backslash in ?q= literally', function () {
    Tag::factory()->create(['name' => 'a\\b', 'slug' => 'with-backslash']);
    Tag::factory()->create(['name' => 'ab', 'slug' => 'without']);

    expect(array_column($this->getJson('/api/v1/tags?q='.urlencode('a\\'))->assertOk()->json('data'), 'slug'))
        ->toBe(['with-backslash']);
});

it('answers 422 to a cursor with an impossible number', function (string $sort, array $keys, string $query) {
    $this->getJson("/api/v1/tags?limit=1{$query}&cursor=".KeysetCursor::encode($sort, $keys))
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed');
})->with([
    'alphabetical, the id' => ['tags-alpha', ['a', 1e300], ''],
    'the first integer too big' => ['tags-alpha', ['a', 9223372036854775808], ''],
    'popular, the count' => ['tags-popular', [1e300, 1], '&popular=1'],
    'popular, the id' => ['tags-popular', [1, 1e300], '&popular=1'],
]);

it('finds a tag by its slug alone, whatever the case', function (string $popular) {
    Tag::factory()->create(['slug' => 'bbq', 'name' => 'Parrilla']);
    Tag::factory()->create(['slug' => 'sushi', 'name' => 'Sushi']);

    expect(array_column($this->getJson("/api/v1/tags?q=BB{$popular}")->assertOk()->json('data'), 'slug'))
        ->toBe(['bbq']);
})->with(['by name' => [''], 'most used' => ['&popular=1']]);

it('does not skip a tag that shares its slug with the last one of a page', function () {
    $twins = [
        Tag::factory()->ofKind(TagKind::Cuisine)->create(['slug' => 'casual']),
        Tag::factory()->ofKind(TagKind::Vibe)->create(['slug' => 'casual']),
    ];

    expect(array_column(tagsOneByOne(''), 'id'))->toBe(array_map(fn (Tag $tag) => (string) $tag->id, $twins));
});

it('counts a search by the places people can see too', function () {
    $tag = Tag::factory()->create(['slug' => 'pasta']);
    $tag->places()->attach([
        Place::factory()->active()->atPoint(51.5, -0.13)->create()->id,
        Place::factory()->atPoint(51.5, -0.13)->create(['status' => PlaceStatus::Hidden])->id,
    ]);

    $this->getJson('/api/v1/tags?q=pas&popular=1')->assertOk()->assertJsonPath('data.0.places_count', 1);
});

it('reads no more tags than asked for', function () {
    Tag::factory()->count(3)->create();
    $tags = app(TagRepository::class);

    expect($tags->alphabetical('', 2))->toHaveCount(2)->and($tags->mostUsed('', 2))->toHaveCount(2);
});

<?php

use App\Enums\PlaceStatus;
use App\Models\HiddenPlace;
use App\Models\Place;
use App\Models\PlaceList;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

it('creates a list, adds places, and returns them map-ready', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);
    $a = Place::factory()->active()->atPoint(-34.9, -56.16)->create(['name' => 'Clara Café']);
    $b = Place::factory()->active()->atPoint(41.15, -8.61)->create(['name' => 'Manteigaria']);

    $list = $this->postJson('/api/v1/me/lists', ['name' => 'Trip 2026'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Trip 2026')
        ->assertJsonPath('data.slug', 'trip-2026')
        ->assertJsonPath('data.items_count', 0)
        ->json('data.id');

    $this->postJson("/api/v1/me/lists/{$list}/places/{$a->id}", ['note' => 'coffee'])->assertCreated();
    $res = $this->postJson("/api/v1/me/lists/{$list}/places/{$b->id}")->assertCreated();

    $res->assertJsonPath('data.items_count', 2);
    $items = collect($res->json('data.items'));
    expect($items->pluck('place.name')->all())->toEqual(['Clara Café', 'Manteigaria']);
    // Map-ready: each place carries lat/lng.
    expect($items[0]['place']['lat'])->toEqualWithDelta(-34.9, 0.001)
        ->and($items[0]['note'])->toBe('coffee');
});

it('is idempotent when adding the same place twice', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);
    $place = Place::factory()->active()->atPoint(0, 0)->create();
    $list = PlaceList::factory()->for($user)->create();

    $this->postJson("/api/v1/me/lists/{$list->id}/places/{$place->id}")->assertCreated();
    $this->postJson("/api/v1/me/lists/{$list->id}/places/{$place->id}")
        ->assertOk()
        ->assertJsonPath('data.items_count', 1);
});

it('removes a place from a list', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);
    $place = Place::factory()->active()->atPoint(0, 0)->create();
    $list = PlaceList::factory()->for($user)->create();
    $this->postJson("/api/v1/me/lists/{$list->id}/places/{$place->id}")->assertCreated();

    $this->deleteJson("/api/v1/me/lists/{$list->id}/places/{$place->id}")
        ->assertOk()
        ->assertJsonPath('data.items_count', 0);
});

it('tombstones a sourceless place when its last list drops it (T-073)', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);
    // A place kept alive only by the save (no published source of its own).
    $place = Place::factory()->active()->atPoint(0, 0)->create();
    $list = PlaceList::factory()->for($user)->create();
    $this->postJson("/api/v1/me/lists/{$list->id}/places/{$place->id}")->assertCreated();

    $this->deleteJson("/api/v1/me/lists/{$list->id}/places/{$place->id}")->assertOk();

    // No source and no list holds it now → orphaned ghost pin → tombstoned.
    expect($place->fresh()->status)->toBe(PlaceStatus::Removed);
});

it('keeps a sourceless place saved in another list alive (no tombstone)', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);
    $place = Place::factory()->active()->atPoint(0, 0)->create();
    $a = PlaceList::factory()->for($user)->create();
    $b = PlaceList::factory()->for($user)->create();
    $this->postJson("/api/v1/me/lists/{$a->id}/places/{$place->id}")->assertCreated();
    $this->postJson("/api/v1/me/lists/{$b->id}/places/{$place->id}")->assertCreated();

    $this->deleteJson("/api/v1/me/lists/{$a->id}/places/{$place->id}")->assertOk();

    // Still saved in B → not orphaned.
    expect($place->fresh()->status)->toBe(PlaceStatus::Active);
});

it('updates and deletes a list', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);
    $list = PlaceList::factory()->for($user)->create(['name' => 'Old']);

    $this->patchJson("/api/v1/me/lists/{$list->id}", ['name' => 'New', 'is_public' => true])
        ->assertOk()
        ->assertJsonPath('data.name', 'New')
        ->assertJsonPath('data.is_public', true);

    $this->deleteJson("/api/v1/me/lists/{$list->id}")->assertOk();
    $this->assertDatabaseMissing('place_lists', ['id' => $list->id]);
});

it('scopes lists to the owner — another user gets 404, not 403', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $list = PlaceList::factory()->for($owner)->create();
    $place = Place::factory()->active()->atPoint(0, 0)->create();

    Sanctum::actingAs($other);
    $this->getJson("/api/v1/me/lists/{$list->id}")->assertNotFound();
    $this->patchJson("/api/v1/me/lists/{$list->id}", ['name' => 'x'])->assertNotFound();
    $this->deleteJson("/api/v1/me/lists/{$list->id}")->assertNotFound();
    $this->postJson("/api/v1/me/lists/{$list->id}/places/{$place->id}")->assertNotFound();

    // The owner's index never shows another user's lists.
    $this->getJson('/api/v1/me/lists')->assertOk()->assertJsonCount(0, 'data');
});

it('derives a unique slug per owner', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->postJson('/api/v1/me/lists', ['name' => 'Lisbon'])->assertJsonPath('data.slug', 'lisbon');
    $this->postJson('/api/v1/me/lists', ['name' => 'Lisbon'])->assertJsonPath('data.slug', 'lisbon-2');
});

it('flags which lists contain a place via ?contains', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);
    $place = Place::factory()->active()->atPoint(0, 0)->create();
    $withIt = PlaceList::factory()->for($user)->create(['name' => 'Has it']);
    $without = PlaceList::factory()->for($user)->create(['name' => 'Empty']);
    $this->postJson("/api/v1/me/lists/{$withIt->id}/places/{$place->id}")->assertCreated();

    $data = collect($this->getJson("/api/v1/me/lists?contains={$place->id}")->assertOk()->json('data'))
        ->keyBy('name');
    expect($data['Has it']['contains'])->toBeTrue()
        ->and($data['Empty']['contains'])->toBeFalse();

    // Without the param, `contains` is omitted entirely.
    $plain = $this->getJson('/api/v1/me/lists')->assertOk()->json('data.0');
    expect($plain)->not->toHaveKey('contains');
});

it('requires authentication', function () {
    $this->postJson('/api/v1/me/lists', ['name' => 'x'])->assertUnauthorized();
});

it('404s taking a place out of somebody else’s list, and leaves it there', function () {
    $list = PlaceList::factory()->create();
    $place = Place::factory()->active()->atPoint(0, 0)->create();
    $list->items()->create(['place_id' => $place->id]);
    Sanctum::actingAs(User::factory()->create());

    $this->deleteJson("/api/v1/me/lists/{$list->id}/places/{$place->id}")->assertNotFound();
    expect($list->items()->count())->toBe(1);
});

it('lists the last changed first, and changing its places counts', function (string $verb) {
    $user = User::factory()->create();
    $place = Place::factory()->active()->atPoint(0, 0)->create();
    [$old, $new] = array_map(
        fn (string $name, int $days) => PlaceList::factory()->for($user)->create(['name' => $name, 'updated_at' => now()->subDays($days)]),
        ['Vieja', 'Nueva'],
        [2, 1],
    );
    $verb === 'DELETE' && $old->items()->create(['place_id' => $place->id]);
    Sanctum::actingAs($user);
    expect($this->getJson('/api/v1/me/lists')->json('data.*.name'))->toBe(['Nueva', 'Vieja']);

    $this->json($verb, "/api/v1/me/lists/{$old->id}/places/{$place->id}")->assertSuccessful();

    expect($this->getJson('/api/v1/me/lists')->json('data.*.name'))->toBe(['Vieja', 'Nueva']);
})->with(['POST', 'DELETE']);

it('keeps the first note and place in the order when a place is added again', function () {
    $user = User::factory()->create();
    $list = PlaceList::factory()->for($user)->create();
    [$first, $second] = Place::factory()->active()->atPoint(0, 0)->count(2)->create();
    Sanctum::actingAs($user);
    $this->postJson("/api/v1/me/lists/{$list->id}/places/{$first->id}", ['note' => 'la primera'])->assertCreated();
    $this->postJson("/api/v1/me/lists/{$list->id}/places/{$second->id}", ['note' => '  '])->assertCreated();

    $items = $this->postJson("/api/v1/me/lists/{$list->id}/places/{$first->id}", ['note' => 'otra'])
        ->assertOk()->json('data.items');

    expect(array_column($items, 'note'))->toBe(['la primera', null])
        ->and(array_column($items, 'position'))->toBe([1, 2]);
});

it('un-hides a place I save again: that one, for me', function () {
    [$me, $other] = User::factory()->count(2)->create();
    [$saved, $kept] = Place::factory()->active()->atPoint(0, 0)->count(2)->create();
    foreach ([[$me, $saved], [$me, $kept], [$other, $saved]] as [$user, $place]) {
        HiddenPlace::create(['user_id' => $user->id, 'place_id' => $place->id]);
    }
    $list = PlaceList::factory()->for($me)->create();
    Sanctum::actingAs($me);

    $this->postJson("/api/v1/me/lists/{$list->id}/places/{$saved->id}")->assertCreated();

    expect(HiddenPlace::query()->orderBy('id')->get()->map->only('user_id', 'place_id')->all())->toBe([
        ['user_id' => $me->id, 'place_id' => $kept->id],
        ['user_id' => $other->id, 'place_id' => $saved->id],
    ]);
});

it('shows the owner a saved place that is hidden from everybody else', function () {
    $user = User::factory()->create();
    $list = PlaceList::factory()->for($user)->create();
    $hidden = Place::factory()->atPoint(0, 0)->create(['status' => PlaceStatus::Hidden]);
    $list->items()->create(['place_id' => $hidden->id]);
    Sanctum::actingAs($user);

    $this->getJson("/api/v1/me/lists/{$list->id}")->assertOk()->assertJsonPath('data.items.*.place.id', [(string) $hidden->id]);
    $this->getJson('/api/v1/me/lists')->assertJsonPath('data.0.items_count', 1);
});

it('creates a list that is public from the start', function () {
    Sanctum::actingAs(User::factory()->create());

    $slug = $this->postJson('/api/v1/me/lists', ['name' => 'Para todos', 'is_public' => true])
        ->assertCreated()->assertJsonPath('data.is_public', true)->json('data.public_slug');

    $this->getJson("/api/v1/lists/{$slug}")->assertOk()->assertJsonPath('data.name', 'Para todos');
});

it('does not write down who added a place to a personal list', function () {
    $user = User::factory()->create();
    $list = PlaceList::factory()->for($user)->create();
    $place = Place::factory()->active()->atPoint(0, 0)->create();
    Sanctum::actingAs($user);

    $this->postJson("/api/v1/me/lists/{$list->id}/places/{$place->id}")->assertCreated();

    expect($list->items()->pluck('added_by_user_id')->all())->toBe([null]);
});

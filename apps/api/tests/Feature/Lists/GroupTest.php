<?php

use App\Enums\PlaceStatus;
use App\Models\HiddenPlace;
use App\Models\Place;
use App\Models\PlaceList;
use App\Models\PlaceMerge;
use App\Models\User;
use App\Repositories\Contracts\PlaceListRepository;
use App\Repositories\Contracts\UserBlockRepository;
use App\Services\Gdpr\AccountDeletion;
use App\Services\Gdpr\UserDataExporter;
use App\Services\Gdpr\UserDataPurger;
use App\Services\Lists\GroupMembership;
use App\Services\Moderation\BanUser;
use App\Services\Moderation\BlockUsers;
use App\Services\Places\PlaceMerger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\Engine;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @param  list<User>  $members */
function groupOf(User $owner, array $members = [], string $name = 'Viaje'): PlaceList
{
    $group = PlaceList::factory()->for($owner)->create(['name' => $name, 'is_group' => true]);
    foreach ($members as $member) {
        $group->members()->create(['user_id' => $member->id]);
    }

    return $group->fresh();
}

/** @param  array<int, User>  $people  by membership id, written in this order */
function joinedInOrder(PlaceList $group, array $people): void
{
    foreach ($people as $id => $person) {
        $group->members()->forceCreate(['id' => $id, 'user_id' => $person->id]);
    }
}

function liveToken(PlaceList $group): string
{
    return app(GroupMembership::class)->invite($group, $group->user);
}

function spot(string $name = 'Clara'): Place
{
    return Place::factory()->active()->atPoint(-34.9, -56.16)->create(['name' => $name]);
}

/** @return list<int> the lists whose rows `$work` locks, in the order it locks them */
function listsLockedBy(Closure $work): array
{
    $locked = [];
    DB::listen(function ($query) use (&$locked): void {
        if (str_starts_with($query->sql, 'select * from "place_lists"') && str_ends_with($query->sql, ' for update')) {
            array_push($locked, ...DB::select(substr($query->sql, 0, -strlen(' for update')), $query->bindings));
        }
    });
    $work();

    return array_column($locked, 'id');
}

beforeEach(function () {
    [$this->ana, $this->beto, $this->eva] = User::factory()->count(3)->create(['is_public' => false])->all();
});

it('walks the whole flow: create, invite, join, both add places, both see one map', function () {
    Sanctum::actingAs($this->ana);
    $created = $this->postJson('/api/v1/me/lists', ['name' => 'Asado', 'is_group' => true])
        ->assertCreated()->json('data');
    expect($created)->toMatchArray(['is_group' => true, 'role' => 'owner', 'members_count' => 1]);
    $id = $created['id'];
    $token = $this->postJson("/api/v1/me/lists/{$id}/invite")->assertOk()->json('data.token');
    $this->postJson("/api/v1/me/lists/{$id}/places/".spot('Parrilla')->id)->assertCreated();

    Sanctum::actingAs($this->beto);
    $preview = $this->postJson('/api/v1/group-invites/preview', ['token' => $token])->assertOk()->json('data');
    assertMatchesContract($preview, 'group-invite');
    expect($preview)->toBe([
        'name' => 'Asado', 'owner_username' => $this->ana->username,
        'members_count' => 1, 'items_count' => 1, 'list_id' => null,
    ]);

    $joined = $this->postJson('/api/v1/group-invites/accept', ['token' => $token])->assertOk()->json('data');
    assertMatchesContract($joined, 'place-list');
    expect($joined)->toMatchArray(['id' => $id, 'role' => 'member', 'members_count' => 2]);

    $detail = $this->postJson("/api/v1/me/lists/{$id}/places/".spot('Bar')->id, ['note' => 'hoy'])
        ->assertCreated()->json('data');
    assertMatchesContract($detail, 'place-list-detail');
    expect(array_column($detail['members'], 'username'))->toBe([$this->ana->username, $this->beto->username])
        ->and(array_column($detail['members'], 'role'))->toBe(['owner', 'member'])
        ->and(array_column(array_column($detail['items'], 'added_by'), 'username'))
        ->toBe([$this->ana->username, $this->beto->username]);

    foreach ([$this->ana, $this->beto] as $person) {
        Sanctum::actingAs($person);
        $pins = $this->getJson("/api/v1/map/places?bbox=-57,-35,-56,-34&zoom=16&list={$id}")->assertOk();
        expect(collect($pins->json('data.pins'))->pluck('name')->sort()->values()->all())->toBe(['Bar', 'Parrilla']);
    }
});

it('shows a stranger nothing on any verb', function () {
    $group = groupOf($this->ana, [$this->beto]);
    $place = spot();
    Sanctum::actingAs($this->eva);
    $base = "/api/v1/me/lists/{$group->id}";

    $this->getJson($base)->assertNotFound();
    $this->patchJson($base, ['name' => 'x'])->assertNotFound();
    // An invalid body must not answer 422 where a missing list answers 404.
    $this->patchJson($base, ['name' => ''])->assertNotFound();
    $this->deleteJson($base)->assertNotFound();
    $this->postJson("{$base}/places/{$place->id}")->assertNotFound();
    $this->deleteJson("{$base}/places/{$place->id}")->assertNotFound();
    $this->postJson("{$base}/invite")->assertNotFound();
    $this->deleteJson("{$base}/invite")->assertNotFound();
    $this->deleteJson("{$base}/members/{$this->beto->id}")->assertNotFound();
    $this->deleteJson("{$base}/members/{$this->eva->id}")->assertNotFound();
    $this->getJson("/api/v1/map/places?bbox=-57,-35,-56,-34&zoom=16&list={$group->id}")->assertNotFound();
    $this->getJson('/api/v1/me/lists')->assertOk()->assertJsonCount(0, 'data');

    expect($group->members()->count())->toBe(1);
});

it('keeps renaming, deleting, inviting and putting people out to the owner', function () {
    $group = groupOf($this->ana, [$this->beto, $this->eva]);
    Sanctum::actingAs($this->beto);
    $base = "/api/v1/me/lists/{$group->id}";

    $this->patchJson($base, ['name' => 'x'])->assertNotFound();
    $this->deleteJson($base)->assertNotFound();
    $this->postJson("{$base}/invite")->assertNotFound();
    $this->deleteJson("{$base}/members/{$this->eva->id}")->assertNotFound();
    $this->deleteJson("{$base}/members/{$this->ana->id}")->assertNotFound();

    expect($group->fresh()->name)->toBe('Viaje')->and($group->members()->count())->toBe(2);
});

it('lets the owner rename a group and delete it with everything in it', function () {
    $group = groupOf($this->ana, [$this->beto]);
    $group->items()->create(['place_id' => spot()->id, 'added_by_user_id' => $this->beto->id]);
    $other = groupOf($this->ana, [$this->beto], 'Otro');
    Sanctum::actingAs($this->ana);

    $this->patchJson("/api/v1/me/lists/{$group->id}", ['name' => 'Finde'])->assertOk()
        ->assertJsonPath('data.items_count', 1)
        ->assertJsonPath('data.name', 'Finde')->assertJsonPath('data.members_count', 2);
    $this->deleteJson("/api/v1/me/lists/{$group->id}")->assertSuccessful();

    expect(DB::table('place_list_members')->pluck('place_list_id')->all())->toBe([$other->id])
        ->and(DB::table('place_list_items')->count())->toBe(0);
});

it('lets a member take out a place somebody else added, and only that one', function () {
    $group = groupOf($this->ana, [$this->beto]);
    [$out, $stays] = [spot('Sale'), spot('Queda')];
    foreach ([$out, $stays] as $place) {
        $group->items()->create(['place_id' => $place->id, 'added_by_user_id' => $this->ana->id]);
    }
    Sanctum::actingAs($this->beto);

    $this->deleteJson("/api/v1/me/lists/{$group->id}/places/{$out->id}")->assertOk()
        ->assertJsonPath('data.items.*.place.name', ['Queda']);
    expect($group->items()->pluck('place_id')->all())->toBe([$stays->id]);
});

it('refuses a place from somebody put out while their request was on its way', function () {
    $group = groupOf($this->ana, [$this->beto]);
    $spot = spot();
    // Out right after the request is let in, before it takes the group's lock.
    $out = false;
    DB::listen(function ($query) use ($group, &$out): void {
        if (! $out && str_contains($query->sql, 'exists') && str_contains($query->sql, 'place_list_members')) {
            $out = true;
            DB::table('place_list_members')->where('place_list_id', $group->id)->delete();
        }
    });
    Sanctum::actingAs($this->beto);

    $this->postJson("/api/v1/me/lists/{$group->id}/places/{$spot->id}")->assertNotFound();
    expect($out)->toBeTrue()->and($group->items()->count())->toBe(0);
});

it('answers 422 to a note that does not fit and 404 to an impossible member id', function () {
    $group = groupOf($this->ana);
    Sanctum::actingAs($this->ana);

    $this->postJson("/api/v1/me/lists/{$group->id}/places/".spot()->id, ['note' => str_repeat('a', 281)])
        ->assertUnprocessable();
    $this->deleteJson("/api/v1/me/lists/{$group->id}/members/99999999999999999999")->assertNotFound();
});

it('never lets a membership row open a personal list', function () {
    $personal = PlaceList::factory()->for($this->ana)->create();
    $personal->members()->create(['user_id' => $this->beto->id]);
    Sanctum::actingAs($this->beto);

    $place = spot();
    $personal->items()->create(['place_id' => $place->id]);

    $base = "/api/v1/me/lists/{$personal->id}";
    $this->getJson($base)->assertNotFound();
    $this->postJson("{$base}/places/".spot('Otro')->id)->assertNotFound();
    $this->deleteJson("{$base}/places/{$place->id}")->assertNotFound();
    $this->deleteJson("{$base}/members/{$this->beto->id}")->assertNotFound();
    $this->getJson('/api/v1/me/lists')->assertJsonCount(0, 'data');
    expect($personal->items()->pluck('place_id')->all())->toBe([$place->id]);
});

it('cannot be public, nor stop or start being a group', function () {
    Sanctum::actingAs($this->ana);
    $group = groupOf($this->ana);
    $personal = PlaceList::factory()->for($this->ana)->create();

    $this->postJson('/api/v1/me/lists', ['name' => 'x', 'is_group' => true, 'is_public' => true])->assertUnprocessable();
    $this->patchJson("/api/v1/me/lists/{$group->id}", ['is_public' => true])->assertUnprocessable();
    $this->patchJson("/api/v1/me/lists/{$personal->id}", ['is_group' => true])->assertUnprocessable();
    $this->patchJson("/api/v1/me/lists/{$personal->id}", ['is_public' => true])->assertOk();

    expect(fn () => DB::transaction(fn () => DB::table('place_lists')->where('id', $group->id)->update(['is_public' => true])))
        ->toThrow(QueryException::class);
});

it('reuses a live link and replaces a dead one', function () {
    $group = groupOf($this->ana);
    $first = liveToken($group);
    $this->travel(GroupMembership::INVITE_DAYS - 1)->days();
    expect(liveToken($group))->toBe($first);

    // Extended by the second share, so still good past the first deadline.
    $this->travel(2)->days();
    Sanctum::actingAs($this->beto);
    $this->postJson('/api/v1/group-invites/preview', ['token' => $first])->assertOk();

    $this->travel(GroupMembership::INVITE_DAYS)->days();
    $this->postJson('/api/v1/group-invites/preview', ['token' => $first])->assertNotFound();
    $this->postJson('/api/v1/group-invites/accept', ['token' => $first])->assertNotFound();
    expect(liveToken($group))->not->toBe($first);
});

it('gives the same 404 for an unknown, a revoked, a blocked and an ownerless invite', function () {
    $group = groupOf($this->ana);
    $token = liveToken($group);
    Sanctum::actingAs($this->beto);
    $try = fn (string $t) => $this->postJson('/api/v1/group-invites/accept', ['token' => $t]);

    $unknown = $try('nope')->assertNotFound()->json();
    app(BlockUsers::class)->block($this->ana, $this->beto);
    $blocked = $try($token)->assertNotFound()->json();
    app(BlockUsers::class)->unblock($this->ana, $this->beto);

    $this->ana->delete();
    $ownerless = $try($token)->assertNotFound()->json();
    $this->ana->restore();

    Sanctum::actingAs($this->ana);
    $this->deleteJson("/api/v1/me/lists/{$group->id}/invite")->assertSuccessful();
    Sanctum::actingAs($this->beto);
    $revoked = $try($token)->assertNotFound()->json();

    expect([$blocked['error']['message'] ?? $blocked, $ownerless['error']['message'] ?? $ownerless, $revoked['error']['message'] ?? $revoked])
        ->each->toBe($unknown['error']['message'] ?? $unknown)
        ->and($group->members()->count())->toBe(0);
});

it('joins once, and points a member who opens the link again at the group', function () {
    $group = groupOf($this->ana, [$this->beto]);
    $token = liveToken($group);
    Sanctum::actingAs($this->beto);

    $this->postJson('/api/v1/group-invites/accept', ['token' => $token])->assertOk();
    $this->postJson('/api/v1/group-invites/preview', ['token' => $token])
        ->assertJsonPath('data.list_id', (string) $group->id);
    expect($group->members()->count())->toBe(1);
});

it('stops at the cap, counting only people who are still here', function () {
    $people = User::factory()->count(GroupMembership::MAX_PEOPLE - 1)->create()->all();
    $group = groupOf($this->ana, $people);
    $token = liveToken($group);
    Sanctum::actingAs($this->beto);

    $this->postJson('/api/v1/group-invites/accept', ['token' => $token])->assertUnprocessable();

    $people[0]->delete();
    $this->postJson('/api/v1/group-invites/accept', ['token' => $token])->assertOk();
});

it('kills the link when the owner puts someone out, and not when they leave', function () {
    $group = groupOf($this->ana, [$this->beto, $this->eva]);
    $token = liveToken($group);

    Sanctum::actingAs($this->beto);
    $this->deleteJson("/api/v1/me/lists/{$group->id}/members/{$this->beto->id}")->assertOk();
    $this->getJson("/api/v1/me/lists/{$group->id}")->assertNotFound();
    $this->postJson('/api/v1/group-invites/preview', ['token' => $token])->assertOk();

    Sanctum::actingAs($this->ana);
    $this->deleteJson("/api/v1/me/lists/{$group->id}/members/{$this->ana->id}")->assertUnprocessable();
    $this->deleteJson("/api/v1/me/lists/{$group->id}/members/{$this->eva->id}")->assertOk();
    $this->deleteJson("/api/v1/me/lists/{$group->id}/members/{$this->eva->id}")->assertNotFound();

    Sanctum::actingAs($this->eva);
    $this->postJson('/api/v1/group-invites/accept', ['token' => $token])->assertNotFound();
    expect($group->members()->count())->toBe(0);
});

/** Bans `$owner` right after the first query with `$after` in it: the request is let in, its lock not taken. */
function banOnceLetIn(User $owner, string $after = 'exists(select * from "place_list_members"'): void
{
    $banned = false;
    DB::listen(function ($query) use (&$banned, $owner, $after): void {
        if (! $banned && str_contains($query->sql, $after)) {
            $banned = true;
            app(BanUser::class)->handle(User::query()->findOrFail($owner->id));
        }
    });
}

it('does not say somebody left the group that has just become theirs', function () {
    $group = groupOf($this->ana, [$this->beto, $this->eva]);
    Sanctum::actingAs($this->beto);
    banOnceLetIn($this->ana);

    $this->deleteJson("/api/v1/me/lists/{$group->id}/members/{$this->beto->id}")->assertUnprocessable();

    expect($group->fresh()->user_id)->toBe($this->beto->id);
});

it('answers a change of places with who is in charge now', function (string $verb) {
    $place = spot();
    $group = groupOf($this->ana, [$this->beto, $this->eva]);
    $verb === 'DELETE' && $group->items()->create(['place_id' => $place->id]);
    Sanctum::actingAs($this->beto);
    banOnceLetIn($this->ana);

    $data = $this->json($verb, "/api/v1/me/lists/{$group->id}/places/{$place->id}")->assertSuccessful()->json('data');

    expect($data['role'])->toBe('owner')
        ->and($data['items'])->toHaveCount($verb === 'POST' ? 1 : 0)
        ->and(array_column($data['members'], 'username'))->toBe([$this->beto->username, $this->eva->username]);
})->with(['POST', 'DELETE']);

it('stops naming someone who left, and keeps their place', function () {
    $group = groupOf($this->ana, [$this->beto]);
    $group->items()->create(['place_id' => spot()->id, 'note' => 'rico', 'added_by_user_id' => $this->beto->id]);
    app(GroupMembership::class)->leave($group, $this->beto);
    Sanctum::actingAs($this->ana);

    $this->getJson("/api/v1/me/lists/{$group->id}")
        ->assertJsonPath('data.items.0.added_by', null)
        ->assertJsonPath('data.items.0.note', 'rico');
});

it('leaves hidden places out of the group, its counts and its writes', function () {
    $group = groupOf($this->ana, [$this->beto]);
    $hidden = Place::factory()->state(['status' => PlaceStatus::Hidden])->atPoint(-34.9, -56.16)->create();
    $group->items()->create(['place_id' => $hidden->id, 'added_by_user_id' => $this->ana->id]);
    $group->items()->create(['place_id' => spot()->id, 'added_by_user_id' => $this->ana->id]);
    Sanctum::actingAs($this->beto);

    $this->getJson("/api/v1/me/lists/{$group->id}")
        ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items_count', 1);
    $this->getJson('/api/v1/me/lists')->assertJsonPath('data.0.items_count', 1);

    $other = Place::factory()->state(['status' => PlaceStatus::Hidden])->atPoint(-34.9, -56.16)->create();
    $this->postJson("/api/v1/me/lists/{$group->id}/places/{$other->id}")->assertNotFound();
});

it('keeps group places off everybody’s own map', function () {
    $group = groupOf($this->ana, [$this->beto]);
    $shared = spot('Del grupo');
    $own = spot('Mío');
    $list = PlaceList::factory()->for($this->ana)->create();
    $list->items()->create(['place_id' => $own->id]);
    Sanctum::actingAs($this->ana);
    $this->postJson("/api/v1/me/lists/{$group->id}/places/{$shared->id}")->assertCreated();

    expect($this->getJson('/api/v1/me/places')->assertOk()->json('data.*.name'))->toBe(['Mío']);

    // Removing the place from MY collection says nothing about the group's.
    $group->items()->create(['place_id' => $own->id]);
    $this->deleteJson("/api/v1/me/places/{$own->id}?mode=full")->assertNoContent();
    expect($group->items()->where('place_id', $own->id)->exists())->toBeTrue()
        ->and($list->items()->count())->toBe(0);
});

it('does not call a place saved, or un-hide it, because a group of mine has it', function () {
    $group = groupOf($this->ana);
    $shared = spot('Compartido');
    publishedShare($shared, sharer: $this->ana);
    $hidden = spot('Oculto');
    publishedShare($hidden, sharer: $this->ana);
    HiddenPlace::create(['user_id' => $this->ana->id, 'place_id' => $hidden->id]);
    Sanctum::actingAs($this->ana);

    foreach ([$shared, $hidden] as $place) {
        $this->postJson("/api/v1/me/lists/{$group->id}/places/{$place->id}")->assertCreated();
    }

    $mine = $this->getJson('/api/v1/me/places')->assertOk()->json('data');
    expect(array_column($mine, 'name'))->toBe(['Compartido'])
        ->and($mine[0]['mine']['saved'])->toBeFalse();
});

it('refuses a join whose invite is cancelled while it waits for the group', function () {
    $group = groupOf($this->ana);
    $token = liveToken($group);
    // Cancel right after the token is looked up, before the join takes the lock.
    $cancelled = false;
    DB::listen(function ($query) use ($group, &$cancelled): void {
        if (! $cancelled && str_contains($query->sql, '"invite_token" = ?')) {
            $cancelled = true;
            DB::table('place_lists')->where('id', $group->id)->update(['invite_token' => null]);
        }
    });
    Sanctum::actingAs($this->beto);

    $this->postJson('/api/v1/group-invites/accept', ['token' => $token])->assertNotFound();
    expect($cancelled)->toBeTrue()->and($group->members()->count())->toBe(0);
});

it('refuses a join from somebody blocked while it waits for the group', function () {
    $group = groupOf($this->ana);
    $token = liveToken($group);
    // Blocked right after the join asked about it, before it takes the lock.
    $blocked = false;
    DB::listen(function ($query) use (&$blocked): void {
        if (! $blocked && str_contains($query->sql, 'exists(select * from "user_blocks"')) {
            $blocked = true;
            app(UserBlockRepository::class)->record($this->ana, $this->beto);
        }
    });
    Sanctum::actingAs($this->beto);

    $this->postJson('/api/v1/group-invites/accept', ['token' => $token])->assertNotFound();
    expect($blocked)->toBeTrue()->and($group->members()->count())->toBe(0);
});

it('tells a member who is handed the group while opening its invite where to go', function () {
    $group = groupOf($this->ana, [$this->beto]);
    $token = liveToken($group);
    // Handed over right after the invite was found, before the group is counted.
    $handed = false;
    DB::listen(function ($query) use (&$handed, $token): void {
        if (! $handed && in_array($token, $query->bindings, true)) {
            $handed = true;
            app(GroupMembership::class)->handOver($this->ana);
        }
    });
    Sanctum::actingAs($this->beto);

    $preview = $this->postJson('/api/v1/group-invites/preview', ['token' => $token])->assertOk();

    expect($handed)->toBeTrue()
        ->and($preview->json('data.owner_username'))->toBe($this->beto->username)
        ->and($preview->json('data.list_id'))->toBe((string) $group->id);
});

it('has no invites to a personal list', function () {
    $personal = PlaceList::factory()->for($this->ana)->create();
    Sanctum::actingAs($this->ana);
    $this->postJson("/api/v1/me/lists/{$personal->id}/invite")->assertNotFound();
    expect(fn () => app(GroupMembership::class)->invite($personal, $this->ana))->toThrow(NotFoundHttpException::class);

    $personal->forceFill(['invite_token' => 'suelto', 'invite_expires_at' => now()->addDay()])->save();
    Sanctum::actingAs($this->beto);
    $this->postJson('/api/v1/group-invites/preview', ['token' => 'suelto'])->assertNotFound();
    $this->postJson('/api/v1/group-invites/accept', ['token' => 'suelto'])->assertNotFound();
});

describe('blocks', function () {
    it('takes each person out of the other’s groups and kills the link they held', function () {
        $anas = groupOf($this->ana, [$this->beto, $this->eva]);
        $betos = groupOf($this->beto, [$this->ana]);
        $untouched = groupOf($this->ana, [$this->eva], 'Otro');
        foreach ([$anas, $betos, $untouched] as $g) {
            liveToken($g);
        }

        app(BlockUsers::class)->block($this->ana, $this->beto);

        expect($anas->members()->pluck('user_id')->all())->toBe([$this->eva->id])
            ->and($betos->members()->count())->toBe(0)
            ->and($anas->fresh()->invite_token)->toBeNull()
            ->and($betos->fresh()->invite_token)->toBeNull()
            ->and($untouched->fresh()->invite_token)->not->toBeNull();
    });

    it('hides both people, their notes and the arithmetic in a third person’s group', function () {
        $group = groupOf($this->eva, [$this->ana, $this->beto]);
        $group->items()->create(['place_id' => spot()->id, 'note' => 'secreto', 'added_by_user_id' => $this->beto->id]);
        app(BlockUsers::class)->block($this->ana, $this->beto);

        foreach ([[$this->ana, null], [$this->eva, 'secreto']] as [$viewer, $note]) {
            Sanctum::actingAs($viewer);
            $detail = $this->getJson("/api/v1/me/lists/{$group->id}")->assertOk()->json('data');
            $seesBeto = in_array($this->beto->username, array_column($detail['members'], 'username'), true);

            expect($detail['items'][0]['note'])->toBe($note)
                ->and($seesBeto)->toBe($note !== null)
                ->and($detail['items'][0]['added_by'] !== null)->toBe($note !== null)
                ->and($this->getJson('/api/v1/me/lists')->json('data.0.members_count'))->toBe(count($detail['members']));
        }
    });
});

describe('account deletion', function () {
    it('still opens for members while the owner is in the grace period', function () {
        $group = groupOf($this->ana, [$this->beto]);
        $this->ana->delete();
        Sanctum::actingAs($this->beto);

        $detail = $this->getJson("/api/v1/me/lists/{$group->id}")->assertOk()->json('data');
        assertMatchesContract($detail, 'place-list-detail');
        expect(array_column($detail['members'], 'username'))->toBe([$this->beto->username])
            ->and($this->getJson('/api/v1/me/lists')->assertOk()->json('data.0.members_count'))->toBe(1);
    });

    it('hands the group to its oldest member, wiping the leaver’s words', function () {
        // Beto already owns a "Viaje": the slug is unique per owner, so moving the
        // group with its old one would abort the whole erasure.
        PlaceList::factory()->for($this->beto)->create(['name' => 'Viaje']);
        $group = groupOf($this->ana, [$this->beto, $this->eva]);
        liveToken($group);
        $group->items()->create(['place_id' => spot('A')->id, 'note' => 'de ana', 'added_by_user_id' => $this->ana->id]);
        $group->items()->create(['place_id' => spot('B')->id, 'note' => 'de eva', 'added_by_user_id' => $this->eva->id]);
        $alone = groupOf($this->ana, [], 'Sola');
        $joined = groupOf($this->eva, [$this->ana], 'De Eva');

        app(UserDataPurger::class)->purge($this->ana);

        $group->refresh();
        expect($group->user_id)->toBe($this->beto->id)
            ->and($group->slug)->toBe('viaje-2')
            ->and($group->invite_token)->toBeNull()
            ->and($group->members()->pluck('user_id')->all())->toBe([$this->eva->id])
            ->and($group->items()->orderBy('id')->pluck('note')->all())->toBe([null, 'de eva'])
            ->and($group->items()->orderBy('id')->pluck('added_by_user_id')->all())->toBe([null, $this->eva->id])
            ->and(PlaceList::query()->whereKey($alone->id)->exists())->toBeFalse()
            ->and($joined->members()->count())->toBe(0);
    });

    it('keeps the group for a member who can still change their mind about leaving', function (string $how) {
        $group = groupOf($this->ana, [$this->beto]);
        $group->items()->create(['place_id' => spot()->id, 'note' => 'de beto', 'added_by_user_id' => $this->beto->id]);
        app(AccountDeletion::class)->request($this->beto);

        $how === 'purge' ? app(UserDataPurger::class)->purge($this->ana) : app(BanUser::class)->handle($this->ana);
        app(AccountDeletion::class)->cancel($this->beto->fresh());

        Sanctum::actingAs($this->beto->fresh());
        $this->getJson("/api/v1/me/lists/{$group->id}")->assertOk()
            ->assertJsonPath('data.role', 'owner')
            ->assertJsonPath('data.items.0.note', 'de beto');
    })->with(['purge', 'ban']);

    it('hands it to someone still here before someone on their way out', function () {
        $group = groupOf($this->ana, [$this->beto, $this->eva]);
        app(AccountDeletion::class)->request($this->beto);

        app(UserDataPurger::class)->purge($this->ana);

        expect($group->fresh()->user_id)->toBe($this->eva->id)
            ->and($group->members()->pluck('user_id')->all())->toBe([$this->beto->id]);
    });

    it('deletes it when nobody in it can ever come back', function () {
        $group = groupOf($this->ana, [$this->beto]);
        app(AccountDeletion::class)->request($this->beto);
        $this->travel((int) config('gdpr.purge_grace_days') + 1)->days();

        app(UserDataPurger::class)->purge($this->ana);

        expect(PlaceList::query()->whereKey($group->id)->exists())->toBeFalse();
    });

    it('keeps a banned owner’s group when the member who took it over is erased', function (bool $leavingAlready) {
        $group = groupOf($this->ana, [$this->beto]);
        $group->items()->create(['place_id' => spot('A')->id, 'note' => 'de ana', 'added_by_user_id' => $this->ana->id]);
        $group->items()->create(['place_id' => spot('B')->id, 'note' => 'de beto', 'added_by_user_id' => $this->beto->id]);
        $leavingAlready && app(AccountDeletion::class)->request($this->beto);
        app(BanUser::class)->handle($this->ana);
        expect($group->fresh()->user_id)->toBe($this->beto->id);
        $leavingAlready || app(AccountDeletion::class)->request($this->beto->fresh());
        $this->travel((int) config('gdpr.purge_grace_days') + 1)->days();

        app(UserDataPurger::class)->purge(User::withTrashed()->findOrFail($this->beto->id));
        $this->ana->fresh()->restore();

        Sanctum::actingAs($this->ana->fresh());
        $this->getJson("/api/v1/me/lists/{$group->id}")->assertOk()
            ->assertJsonPath('data.role', 'owner')
            ->assertJsonCount(1, 'data.members')
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.note', 'de ana')
            ->assertJsonPath('data.items.1.note', null);
        $this->postJson("/api/v1/me/lists/{$group->id}/invite")->assertOk();
    })->with(['on their way out before the ban' => true, 'after it' => false]);

    it('hands it to a banned member only when nobody else can take it', function (bool $pending) {
        $group = groupOf($this->ana, [$this->beto, $this->eva]);
        app(BanUser::class)->handle($this->beto);
        $pending && app(AccountDeletion::class)->request($this->eva);

        app(UserDataPurger::class)->purge($this->ana);

        expect($group->fresh()->user_id)->toBe($this->eva->id);
    })->with(['one on their way out' => true, 'one still here' => false]);

    it('does not swap one banned owner for another', function () {
        $group = groupOf($this->ana, [$this->beto]);
        app(BanUser::class)->handle($this->beto);

        app(BanUser::class)->handle($this->ana);

        expect($group->fresh()->user_id)->toBe($this->ana->id);
    });

    it('does not leave the new owner with somebody they blocked', function () {
        $group = groupOf($this->ana, [$this->beto, $this->eva]);
        app(BlockUsers::class)->block($this->eva, $this->beto);

        app(UserDataPurger::class)->purge($this->ana);

        expect($group->fresh()->user_id)->toBe($this->beto->id)->and($group->members()->count())->toBe(0);
    });

    it('does not bring an erased note back when a merge is undone', function () {
        [$loser, $winner] = [spot('Clara 1'), spot('Clara 2')];
        $group = groupOf($this->ana, [$this->beto]);
        $group->items()->create(['place_id' => $winner->id]);
        $group->items()->create(['place_id' => $loser->id, 'note' => 'de beto', 'added_by_user_id' => $this->beto->id]);
        app(PlaceMerger::class)->merge($winner, $loser);
        app(UserDataPurger::class)->purge($this->beto);

        app(PlaceMerger::class)->unmerge(PlaceMerge::query()->latest('id')->firstOrFail());

        $back = $group->items()->where('place_id', $loser->id)->firstOrFail();
        expect($back->note)->toBeNull()->and($back->added_by_user_id)->toBeNull();
    });

    it('erases their notes from the merge history, nobody else’s, and the merge can still be undone', function () {
        [$loser, $winner] = [spot('Clara 1'), spot('Clara 2')];
        $save = function (PlaceList $list, ?User $author, string $note) use ($loser, $winner): PlaceList {
            // On both places, so the merge drops the loser's row and keeps it in the snapshot.
            $list->items()->create(['place_id' => $winner->id]);
            $list->items()->create(['place_id' => $loser->id, 'note' => $note, 'added_by_user_id' => $author?->id]);

            return $list;
        };
        $save(groupOf($this->ana, [$this->beto]), $this->beto, 'grupo de beto');
        $anas = $save(groupOf($this->ana, [$this->beto], 'Otro'), $this->ana, 'grupo de ana');
        $save(PlaceList::factory()->for($this->beto)->create(), null, 'lista de beto');
        $gone = $save(PlaceList::factory()->for($this->beto)->create(), null, 'lista borrada de beto');
        $evas = $save(PlaceList::factory()->for($this->eva)->create(), null, 'lista de eva');
        app(PlaceMerger::class)->merge($winner, $loser);
        $gone->delete();
        $kept = fn (): array => collect(PlaceMerge::query()->sole()->source_snapshot['collections']['place_list_items']['dropped_rows'])
            ->map(fn (array $row): array => [$row['note'], $row['added_by_user_id']])->all();
        expect($kept())->toHaveCount(5)->and($kept()[0])->toBe(['grupo de beto', $this->beto->id]);

        app(UserDataPurger::class)->purge($this->beto);

        expect($kept())->toBe([
            [null, null], ['grupo de ana', $this->ana->id], [null, null], [null, null], ['lista de eva', null],
        ]);

        app(PlaceMerger::class)->unmerge(PlaceMerge::query()->sole());

        $back = DB::table('place_list_items')->where('place_id', $loser->id)->orderBy('id')->get();
        expect($back->pluck('note')->all())->toBe([null, 'grupo de ana', 'lista de eva'])
            ->and($anas->items()->count())->toBe(2)->and($evas->items()->count())->toBe(2);
    });

    it('does not let a merge or an undo in flight carry a note past the purge', function () {
        [$loser, $winner] = [spot('Clara 1'), spot('Clara 2')];
        $group = groupOf($this->ana, [$this->beto]);
        $group->items()->create(['place_id' => $winner->id]);
        $group->items()->create(['place_id' => $loser->id, 'note' => 'de beto', 'added_by_user_id' => $this->beto->id]);
        // One connection cannot race itself, so: what is locked, and in which order?
        $sql = [];
        DB::listen(function ($query) use (&$sql): void {
            $sql[] = $query->sql;
        });
        $at = function (string $start, string $end = '') use (&$sql): array {
            return array_keys(array_filter($sql, fn (string $q): bool => str_starts_with($q, $start) && str_ends_with($q, $end)));
        };

        app(PlaceMerger::class)->merge($winner, $loser);
        expect($at('select * from "place_list_items"', ' for update'))->toHaveCount(1);

        $sql = [];
        app(UserDataPurger::class)->purge($this->beto);
        $erased = $at('update place_merges set source_snapshot');
        expect($erased)->toHaveCount(2)
            ->and($erased[0])->toBeLessThan($at('update "place_list_items"')[0])
            ->and($erased[1])->toBeGreaterThan($at('delete from "place_lists"')[0]);
    });

    it('exports the groups they are in and only the places they added', function () {
        $group = groupOf($this->ana, [$this->beto]);
        $group->items()->create(['place_id' => spot('De Ana')->id, 'note' => 'ajena', 'added_by_user_id' => $this->ana->id]);
        $group->items()->create(['place_id' => spot('De Beto')->id, 'note' => 'mía', 'added_by_user_id' => $this->beto->id]);

        $groups = app(UserDataExporter::class)->collect($this->beto)['groups'];

        expect(array_column($groups['joined'], 'group'))->toBe(['Viaje'])
            ->and(array_column($groups['places_added'], 'place'))->toBe(['De Beto'])
            ->and(array_column($groups['places_added'], 'note'))->toBe(['mía'])
            ->and(array_column($groups['places_added'], 'group'))->toBe(['Viaje']);
        // The name is still theirs to read once the group is.
        $group->members()->delete();
        $group->forceFill(['user_id' => $this->beto->id])->save();
        expect(array_column(app(UserDataExporter::class)->collect($this->beto)['groups']['places_added'], 'group'))->toBe(['Viaje']);
    });

    it('exports what somebody added to a group they left, without its name of today', function () {
        $group = groupOf($this->ana, [$this->beto, $this->eva]);
        $group->items()->create(['place_id' => spot('De Beto')->id, 'note' => 'mía', 'added_by_user_id' => $this->beto->id]);
        app(GroupMembership::class)->leave($group, $this->beto);
        $group->update(['name' => 'Secreto']);

        $added = app(UserDataExporter::class)->collect($this->beto)['groups']['places_added'];

        expect($added)->toHaveCount(1)
            ->and($added[0])->toMatchArray(['group' => null, 'place' => 'De Beto', 'note' => 'mía']);
    });
});

it('serves an invite page that never asks for the token', function () {
    $this->get('/g')->assertOk()->assertSee('location.hash', false)->assertSee('reelmap://group/', false);
});

it('requires an account to open or accept an invite', function () {
    $this->postJson('/api/v1/group-invites/preview', ['token' => 'x'])->assertUnauthorized();
    $this->postJson('/api/v1/group-invites/accept', ['token' => 'x'])->assertUnauthorized();
});

it('passes a banned owner’s group on, keeps them as an unseen member and hides what they wrote', function () {
    $group = groupOf($this->ana, [$this->beto, $this->eva]);
    $group->items()->create(['place_id' => spot()->id, 'added_by_user_id' => $this->ana->id, 'note' => 'insulto']);

    app(BanUser::class)->handle($this->ana);

    Sanctum::actingAs($this->beto);
    $this->getJson("/api/v1/me/lists/{$group->id}")->assertOk()
        ->assertJsonPath('data.role', 'owner')
        ->assertJsonCount(2, 'data.members')
        ->assertJsonPath('data.items.0.added_by', null)
        ->assertJsonPath('data.items.0.note', null);

    // Unbanned, they are back in it, not back in charge of it.
    $this->ana->restore();
    Sanctum::actingAs($this->ana);
    $this->getJson("/api/v1/me/lists/{$group->id}")->assertOk()
        ->assertJsonPath('data.role', 'member')
        ->assertJsonPath('data.items.0.note', 'insulto');
});

it('refuses an owner’s change when they are banned while it is on its way', function (string $verb, string $path, array $body, bool $heir) {
    // Eva is banned already where there is no heir: still a member, never an owner.
    $group = groupOf($this->ana, $heir ? [$this->beto, $this->eva] : [$this->eva]);
    $heir || app(BanUser::class)->handle($this->eva);
    // Banned right after the group is read for the request, before its lock is taken.
    banOnceLetIn($this->ana, 'from "place_lists"');
    Sanctum::actingAs($this->ana);

    $this->json($verb, "/api/v1/me/lists/{$group->id}".str_replace('{eva}', (string) $this->eva->id, $path), $body)
        ->assertNotFound();

    $after = PlaceList::query()->findOrFail($group->id);
    expect($this->ana->fresh()->trashed())->toBeTrue()
        ->and($after->user_id)->toBe($heir ? $this->beto->id : $this->ana->id)
        ->and($after->name)->toBe('Viaje')
        ->and($after->invite_token)->toBeNull()
        ->and($after->members()->where('user_id', $this->eva->id)->exists())->toBeTrue();
})->with([
    'invite' => ['POST', '/invite', []],
    'turn the link off' => ['DELETE', '/invite', []],
    'put someone out' => ['DELETE', '/members/{eva}', []],
    'rename' => ['PATCH', '', ['name' => 'Otro']],
    'delete' => ['DELETE', '', []],
])->with(['with an heir' => true, 'with nobody else' => false]);

it('waits for a group that is changing hands before separating two of its members', function () {
    $group = groupOf($this->eva, [$this->ana, $this->beto]);
    // One connection cannot race itself, so: which groups does the block lock?
    $locked = listsLockedBy(fn () => app(BlockUsers::class)->block($this->ana, $this->beto));

    // Eva's group is locked although neither owns it, and both stay in it.
    expect($locked)->toBe([$group->id])->and($group->members()->count())->toBe(2);
});

it('undoes a merge although a group in it was deleted meanwhile', function () {
    [$winner, $loser] = [spot('Uno'), spot('Dos')];
    $group = groupOf($this->ana);
    $kept = groupOf($this->ana, [], 'Otro');
    foreach ([$group, $kept] as $g) {
        foreach ([$winner, $loser] as $place) {
            $g->items()->create(['place_id' => $place->id, 'added_by_user_id' => $this->ana->id]);
        }
    }
    app(PlaceMerger::class)->merge($winner, $loser);
    $group->delete();

    app(PlaceMerger::class)->unmerge(PlaceMerge::query()->sole());

    expect($kept->items()->count())->toBe(2)
        ->and(DB::table('place_list_items')->count())->toBe(2);
});

it('bans although search is down, and only once however often it is asked', function () {
    app(EngineManager::class)->extend('down', fn () => Mockery::mock(Engine::class)
        ->shouldReceive('delete')->andThrow(new RuntimeException('no search'))->getMock());
    config(['scout.driver' => 'down']);
    $group = groupOf($this->ana, [$this->beto, $this->eva]);
    $this->ana->createToken('phone');
    // Another admin's ban of the same account lands while this one waits its turn.
    $again = false;
    $tokens = null;
    DB::listen(function ($query) use (&$again, &$tokens, $group): void {
        if (! $again && str_contains($query->sql, 'pg_advisory_xact_lock')) {
            $again = true;
            $tokens = $this->ana->tokens()->count();
            $group->members()->where('user_id', $this->beto->id)->delete();
            DB::table('place_lists')->where('id', $group->id)->update(['user_id' => $this->beto->id, 'slug' => 'de-beto']);
            $group->members()->create(['user_id' => $this->ana->id]);
        }
    });

    app(BanUser::class)->handle($this->ana);

    // Nothing is deleted, so nothing is held, while it waits: a purge would deadlock with it.
    expect($tokens)->toBe(1)
        ->and($this->ana->fresh()->trashed())->toBeTrue()
        ->and($this->ana->tokens()->count())->toBe(0)
        ->and($group->fresh()->user_id)->toBe($this->beto->id);
});

it('locks the group before it changes anything in it', function (string $who, string $verb, string $path, array $body) {
    $group = groupOf($this->ana, [$this->beto, $this->eva]);
    $token = liveToken($group);
    $place = spot();
    $this->dani = User::factory()->create();
    // So that sharing the link again has a new expiry to write.
    $this->travel(1)->days();
    Sanctum::actingAs($this->{$who});
    $path = strtr($path, [
        '{group}' => "/me/lists/{$group->id}", '{place}' => (string) $place->id,
        '{beto}' => (string) $this->beto->id, '{eva}' => (string) $this->eva->id,
    ]);
    $body = array_map(fn (string $value) => str_replace('{token}', $token, $value), $body);

    $changes = [];
    $locked = listsLockedBy(function () use (&$changes, $verb, $path, $body): void {
        DB::listen(function ($query) use (&$changes): void {
            if (preg_match('/^(insert into|update|delete from) "place_list|for update$/', $query->sql)) {
                $changes[] = str_ends_with($query->sql, ' for update') ? 'lock' : 'write';
            }
        });
        $this->json($verb, "/api/v1{$path}", $body)->assertSuccessful();
    });

    expect($locked)->toBe([$group->id])
        ->and($changes[0])->toBe('lock')
        ->and($changes)->toContain('write');
})->with([
    'join' => ['dani', 'POST', '/group-invites/accept', ['token' => '{token}']],
    'add a place' => ['beto', 'POST', '{group}/places/{place}', []],
    'take one out' => ['beto', 'DELETE', '{group}/places/{place}', []],
    'leave' => ['beto', 'DELETE', '{group}/members/{beto}', []],
    'put someone out' => ['ana', 'DELETE', '{group}/members/{eva}', []],
    'invite' => ['ana', 'POST', '{group}/invite', []],
    'turn the link off' => ['ana', 'DELETE', '{group}/invite', []],
    'rename' => ['ana', 'PATCH', '{group}', ['name' => 'Otro']],
    'delete' => ['ana', 'DELETE', '{group}', []],
]);

it('locks several groups in id order, whoever asks', function (Closure $work) {
    // Sorted by id they come neither as written nor as an index on the slug has them.
    foreach ([900_003 => 'B', 900_002 => 'A', 900_001 => 'C'] as $id => $name) {
        PlaceList::factory()->for($this->ana)->create(['id' => $id, 'name' => $name, 'is_group' => true])
            ->members()->create(['user_id' => $this->beto->id]);
    }

    expect(listsLockedBy(fn () => $work($this->ana, $this->beto)))->toBe([900_001, 900_002, 900_003]);
})->with([
    'a block' => [fn (User $ana, User $beto) => app(BlockUsers::class)->block($ana, $beto)],
    'a hand-over' => [fn (User $ana) => app(GroupMembership::class)->handOver($ana)],
]);

it('hands a group to whoever joined it first, not to the oldest account', function () {
    $group = groupOf($this->ana);
    // Beto's row is written first, but Eva's is the older membership.
    joinedInOrder($group, [900_002 => $this->beto, 900_001 => $this->eva]);

    app(GroupMembership::class)->handOver($this->ana);

    expect($group->fresh()->user_id)->toBe($this->eva->id)
        ->and($group->members()->orderBy('id')->pluck('user_id')->sort()->values()->all())->toBe([$this->ana->id, $this->beto->id]);
});

it('lists the owner first and then people as they joined', function () {
    $group = groupOf($this->eva);
    joinedInOrder($group, [900_002 => $this->ana, 900_001 => $this->beto]);
    Sanctum::actingAs($this->ana);

    expect($this->getJson("/api/v1/me/lists/{$group->id}")->assertOk()->json('data.members.*.username'))
        ->toBe([$this->eva->username, $this->beto->username, $this->ana->username]);
});

it('takes an erased account out of every group it joined, and nobody else', function () {
    $groups = [groupOf($this->ana, [$this->beto, $this->eva]), groupOf($this->eva, [$this->beto], 'Otro')];

    expect(app(GroupMembership::class)->withdraw($this->beto))->toBe(2)
        ->and($groups[0]->members()->pluck('user_id')->all())->toBe([$this->eva->id])
        ->and($groups[1]->members()->count())->toBe(0);
});

it('takes somebody out of the group they leave or are put out of, and of no other', function (string $who) {
    $left = groupOf($this->ana, [$this->beto, $this->eva]);
    $other = groupOf($this->ana, [$this->beto], 'Otro');
    Sanctum::actingAs($this->{$who});

    $this->deleteJson("/api/v1/me/lists/{$left->id}/members/{$this->beto->id}")->assertOk();

    expect($left->members()->pluck('user_id')->all())->toBe([$this->eva->id])
        ->and($other->members()->pluck('user_id')->all())->toBe([$this->beto->id]);
})->with(['they leave' => 'beto', 'they are put out' => 'ana']);

it('never hands over a personal list, nor locks one', function () {
    $personal = PlaceList::factory()->for($this->ana)->create();
    $personal->members()->create(['user_id' => $this->beto->id]);

    $locked = listsLockedBy(function (): void {
        app(BlockUsers::class)->block($this->ana, $this->eva);
        app(GroupMembership::class)->handOver($this->ana);
    });

    expect($locked)->toBe([])->and($personal->fresh()->user_id)->toBe($this->ana->id);
});

it('does not hand a group to an account that was erased', function () {
    $group = groupOf($this->ana, [$this->beto]);
    $this->beto->delete();
    // Erased without having asked, so only this tells it from a ban.
    DB::table('users')->where('id', $this->beto->id)->update(['purged_at' => now()]);

    app(UserDataPurger::class)->purge($this->ana);

    expect(PlaceList::query()->whereKey($group->id)->exists())->toBeFalse();
});

it('counts only the people the viewer would find inside', function () {
    $group = groupOf($this->ana, [$this->beto, $this->eva]);
    $count = fn (): int => app(PlaceListRepository::class)->countedFor($group, $this->beto)->visiblePeopleCount();
    expect($count())->toBe(3);

    $this->eva->delete();
    expect($count())->toBe(2);

    // The row alone: blocking would have taken Beto out of her group.
    app(UserBlockRepository::class)->record($this->ana, $this->beto);
    expect($count())->toBe(1);
});

it('locks the groups of two people it separates even when neither is in the other’s', function () {
    // Somebody may be joining one of them right now, and only its lock can tell.
    $groups = [groupOf($this->ana), groupOf($this->beto)];
    groupOf($this->eva);

    expect(listsLockedBy(fn () => app(BlockUsers::class)->block($this->ana, $this->beto)))
        ->toBe([$groups[0]->id, $groups[1]->id]);
});

it('says whose group it is on joining, if they are public about it', function (bool $public) {
    $this->ana->update(['is_public' => $public]);
    $token = liveToken(groupOf($this->ana));
    Sanctum::actingAs($this->beto);

    $data = $this->postJson('/api/v1/group-invites/accept', ['token' => $token])->assertOk()->json('data');

    expect($data)->toHaveKey('owner')
        ->and($data['owner']['username'] ?? null)->toBe($public ? $this->ana->username : null);
})->with([true, false]);

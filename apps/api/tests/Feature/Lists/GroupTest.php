<?php

use App\Enums\PlaceStatus;
use App\Models\HiddenPlace;
use App\Models\Place;
use App\Models\PlaceList;
use App\Models\PlaceMerge;
use App\Models\User;
use App\Services\Gdpr\UserDataExporter;
use App\Services\Gdpr\UserDataPurger;
use App\Services\Lists\GroupMembership;
use App\Services\Moderation\BlockUsers;
use App\Services\Places\PlaceMerger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/** @param  list<User>  $members */
function groupOf(User $owner, array $members = [], string $name = 'Viaje'): PlaceList
{
    $group = PlaceList::factory()->for($owner)->create(['name' => $name, 'is_group' => true]);
    foreach ($members as $member) {
        $group->members()->create(['user_id' => $member->id]);
    }

    return $group->fresh();
}

function liveToken(PlaceList $group): string
{
    return app(GroupMembership::class)->invite($group);
}

function spot(string $name = 'Clara'): Place
{
    return Place::factory()->active()->atPoint(-34.9, -56.16)->create(['name' => $name]);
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

it('never lets a membership row open a personal list', function () {
    $personal = PlaceList::factory()->for($this->ana)->create();
    $personal->members()->create(['user_id' => $this->beto->id]);
    Sanctum::actingAs($this->beto);

    $this->getJson("/api/v1/me/lists/{$personal->id}")->assertNotFound();
    $this->getJson('/api/v1/me/lists')->assertJsonCount(0, 'data');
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

    app(GroupMembership::class)->revokeInvite($group);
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

    it('exports the groups they are in and only the places they added', function () {
        $group = groupOf($this->ana, [$this->beto]);
        $group->items()->create(['place_id' => spot('De Ana')->id, 'note' => 'ajena', 'added_by_user_id' => $this->ana->id]);
        $group->items()->create(['place_id' => spot('De Beto')->id, 'note' => 'mía', 'added_by_user_id' => $this->beto->id]);

        $groups = app(UserDataExporter::class)->collect($this->beto)['groups'];

        expect(array_column($groups['joined'], 'group'))->toBe(['Viaje'])
            ->and(array_column($groups['places_added'], 'place'))->toBe(['De Beto'])
            ->and(array_column($groups['places_added'], 'note'))->toBe(['mía']);
    });
});

it('serves an invite page that never asks for the token', function () {
    $this->get('/g')->assertOk()->assertSee('location.hash', false)->assertSee('reelmap://group/', false);
});

it('requires an account to open or accept an invite', function () {
    $this->postJson('/api/v1/group-invites/preview', ['token' => 'x'])->assertUnauthorized();
    $this->postJson('/api/v1/group-invites/accept', ['token' => 'x'])->assertUnauthorized();
});

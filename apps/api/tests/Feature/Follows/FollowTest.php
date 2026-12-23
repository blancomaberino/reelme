<?php

use App\Models\Follow;
use App\Models\Influencer;
use App\Models\Place;
use App\Models\PlaceSource;
use App\Models\Share;
use App\Models\User;
use App\Notifications\NewFollower;
use App\Repositories\Contracts\FollowRepository;
use App\Support\KeysetCursor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

it('follows a user: edge + counters + notification, morph alias in the DB', function () {
    Notification::fake();
    $me = User::factory()->create();
    $target = User::factory()->create(['is_public' => true]);

    Sanctum::actingAs($me);
    $res = $this->postJson('/api/v1/follows', ['followable_type' => 'user', 'followable_id' => $target->id])
        ->assertStatus(201);

    expect($res->json('data.id'))->not->toBeNull();
    $this->assertDatabaseHas('follows', [
        'follower_user_id' => $me->id,
        'followee_type' => 'user', // alias, never FQCN
        'followee_id' => $target->id,
    ]);
    expect($me->fresh()->following_count)->toBe(1)
        ->and($target->fresh()->followers_count)->toBe(1);
    Notification::assertSentTo($target, NewFollower::class);
});

it('follows an influencer and notifies the claimer only when claimed', function () {
    Notification::fake();
    $me = User::factory()->create();
    $claimer = User::factory()->create();
    $claimed = Influencer::factory()->create();
    $claimed->forceFill(['claimed_by_user_id' => $claimer->id])->save();
    $unclaimed = Influencer::factory()->create();

    Sanctum::actingAs($me);
    $this->postJson('/api/v1/follows', ['followable_type' => 'influencer', 'followable_id' => $claimed->id])->assertStatus(201);
    $this->postJson('/api/v1/follows', ['followable_type' => 'influencer', 'followable_id' => $unclaimed->id])->assertStatus(201);

    expect($claimed->fresh()->followers_count)->toBe(1)
        ->and($unclaimed->fresh()->followers_count)->toBe(1)
        ->and($me->fresh()->following_count)->toBe(2);
    Notification::assertSentTo($claimer, NewFollower::class);
    Notification::assertCount(1); // the unclaimed influencer notified no one
});

it('writes a real database notification (unfaked)', function () {
    $me = User::factory()->create(['username' => 'thefollower']);
    $target = User::factory()->create(['is_public' => true]);

    Sanctum::actingAs($me);
    $this->postJson('/api/v1/follows', ['followable_type' => 'user', 'followable_id' => $target->id])->assertStatus(201);

    $row = $target->notifications()->first();
    expect($row)->not->toBeNull()
        ->and($row->data['type'])->toBe('social.follow')
        ->and($row->data['follower_username'])->toBe('thefollower');
});

it('rejects self-follow, directly and via own claimed influencer', function () {
    $me = User::factory()->create(['is_public' => true]);
    $myInfluencer = Influencer::factory()->create();
    $myInfluencer->forceFill(['claimed_by_user_id' => $me->id])->save();

    Sanctum::actingAs($me);
    $this->postJson('/api/v1/follows', ['followable_type' => 'user', 'followable_id' => $me->id])->assertStatus(422);
    $this->postJson('/api/v1/follows', ['followable_type' => 'influencer', 'followable_id' => $myInfluencer->id])->assertStatus(422);
});

it('409s a duplicate follow with the existing id, without double-counting', function () {
    $me = User::factory()->create();
    $target = User::factory()->create(['is_public' => true]);

    Sanctum::actingAs($me);
    $first = $this->postJson('/api/v1/follows', ['followable_type' => 'user', 'followable_id' => $target->id])->assertStatus(201);
    $dup = $this->postJson('/api/v1/follows', ['followable_type' => 'user', 'followable_id' => $target->id])->assertStatus(409);

    expect($dup->json('data.id'))->toBe($first->json('data.id'))
        ->and($target->fresh()->followers_count)->toBe(1)
        ->and(Follow::count())->toBe(1);
});

it('404s unknown and private targets; 422s unknown types; 401 unauthenticated', function () {
    $this->postJson('/api/v1/follows', ['followable_type' => 'user', 'followable_id' => 1])->assertStatus(401);

    Sanctum::actingAs(User::factory()->create());
    $private = User::factory()->create(['is_public' => false]);

    $this->postJson('/api/v1/follows', ['followable_type' => 'user', 'followable_id' => 999999])->assertStatus(404);
    $this->postJson('/api/v1/follows', ['followable_type' => 'user', 'followable_id' => $private->id])->assertStatus(404);
    $this->postJson('/api/v1/follows', ['followable_type' => 'place', 'followable_id' => 1])->assertStatus(422);
});

it('unfollows own edge (counters roll back); denies someone else’s with 403', function () {
    $me = User::factory()->create();
    $target = User::factory()->create(['is_public' => true]);

    Sanctum::actingAs($me);
    $id = $this->postJson('/api/v1/follows', ['followable_type' => 'user', 'followable_id' => $target->id])->json('data.id');

    $stranger = User::factory()->create();
    Sanctum::actingAs($stranger);
    $this->deleteJson("/api/v1/follows/{$id}")->assertStatus(403);

    Sanctum::actingAs($me);
    $this->deleteJson("/api/v1/follows/{$id}")->assertOk();

    expect(Follow::count())->toBe(0)
        ->and($me->fresh()->following_count)->toBe(0)
        ->and($target->fresh()->followers_count)->toBe(0);
});

it('lists who I follow, cursor-paginated with typed followees', function () {
    $me = User::factory()->create();
    $u = User::factory()->create(['is_public' => true, 'username' => 'followee-user']);
    $i = Influencer::factory()->create();

    Sanctum::actingAs($me);
    $this->postJson('/api/v1/follows', ['followable_type' => 'user', 'followable_id' => $u->id])->assertStatus(201);
    $this->postJson('/api/v1/follows', ['followable_type' => 'influencer', 'followable_id' => $i->id])->assertStatus(201);

    $page1 = $this->getJson('/api/v1/me/follows?limit=1')->assertOk();
    $page2 = $this->getJson('/api/v1/me/follows?limit=1&cursor='.urlencode($page1->json('meta.pagination.next_cursor')))->assertOk();

    $all = collect([...$page1->json('data'), ...$page2->json('data')]);
    expect($all)->toHaveCount(2)
        ->and($all->pluck('followable_type')->all())->toEqualCanonicalizing(['user', 'influencer'])
        ->and($all->firstWhere('followable_type', 'user')['followee']['username'])->toBe('followee-user')
        ->and($all->firstWhere('followable_type', 'influencer')['followee']['handle'])->toBe($i->handle)
        ->and($page2->json('meta.pagination.next_cursor'))->toBeNull();
});

it('reflects follow state in profile meta.viewer and live counters', function () {
    $me = User::factory()->create();
    $target = User::factory()->create(['is_public' => true, 'username' => 'startlet']);

    Sanctum::actingAs($me);
    $before = $this->getJson('/api/v1/users/startlet')->assertOk();
    expect($before->json('meta.viewer.following'))->toBeFalse();

    $this->postJson('/api/v1/follows', ['followable_type' => 'user', 'followable_id' => $target->id])->assertStatus(201);

    $after = $this->getJson('/api/v1/users/startlet')->assertOk();
    expect($after->json('meta.viewer.following'))->toBeTrue()
        ->and($after->json('meta.viewer.follow_id'))->not->toBeNull()
        ->and($after->json('data.profile.counters.followers'))->toBe(1);
});

it('stores Sanctum tokens under the morph alias so revocation flows see them', function () {
    $user = User::factory()->create();
    $user->createToken('device-a');

    // The morph map writes the alias — and tokens() queries by it, so
    // password reset / login dedupe / admin revocation all keep working.
    $this->assertDatabaseHas('personal_access_tokens', [
        'tokenable_type' => 'user',
        'tokenable_id' => $user->id,
    ]);
    expect($user->tokens()->count())->toBe(1);
});

it('withholds a followee who went private since the follow (contract parity)', function () {
    $me = User::factory()->create();
    $target = User::factory()->create(['is_public' => true]);

    Sanctum::actingAs($me);
    $this->postJson('/api/v1/follows', ['followable_type' => 'user', 'followable_id' => $target->id])->assertStatus(201);

    $target->update(['is_public' => false]);

    $row = $this->getJson('/api/v1/me/follows')->assertOk()->json('data.0');
    expect($row['followee'])->toBeNull()          // identity withheld
        ->and($row['id'])->not->toBeNull();       // but the edge (and unfollow id) remains
});

it('excludes unpublished shares from following-map attribution', function () {
    $me = User::factory()->create();
    $followed = User::factory()->create(['is_public' => true]);
    Follow::create(['follower_user_id' => $me->id, 'followee_type' => 'user', 'followee_id' => $followed->id]);

    $place = Place::factory()->active()->atPoint(51.5117, -0.13)->create(['name' => 'ResolvedNotPublished']);
    // A resolved-but-FAILED share: place_source exists, share never published.
    $share = Share::factory()->for($followed)->create(['status' => 'failed']);
    PlaceSource::factory()->create([
        'place_id' => $place->id,
        'share_id' => $share->id,
        'source_post_id' => $share->source_post_id,
    ]);

    Sanctum::actingAs($me);
    $names = collect($this->getJson('/api/v1/map/places?bbox=-0.20,51.45,-0.05,51.55&zoom=16&filter=following')
        ->assertOk()->json('data.pins'))->pluck('name');

    expect($names)->not->toContain('ResolvedNotPublished');
});

/** A user and an influencer that share an id, both followed by `$fan`. */
function sameIdFollowees(User $fan): array
{
    $user = User::factory()->create(['is_public' => true]);
    $influencer = Influencer::factory()->create(['id' => $user->id]);
    $follows = app(FollowRepository::class);

    return [$user, $influencer, $follows->follow($fan, $user), $follows->follow($fan, $influencer)];
}

it('never takes a user for the influencer with the same id', function () {
    $me = User::factory()->create();
    $influencerFan = User::factory()->create();
    [$user, $influencer, $toUser, $toInfluencer] = sameIdFollowees($me);
    $follows = app(FollowRepository::class);
    $follows->follow($influencerFan, $influencer);

    expect($follows->edgeBetween($me, $user)->id)->toBe($toUser->id)
        ->and($follows->edgeBetween($me, $influencer)->id)->toBe($toInfluencer->id)
        ->and($follows->edgeBetween($influencerFan, $user))->toBeNull()
        ->and($follows->followersOf($user, 10)->pluck('id')->all())->toBe([$toUser->id]);

    Sanctum::actingAs($me);
    $this->deleteJson("/api/v1/follows/{$toInfluencer->id}")->assertOk();
    expect($influencer->fresh()->followers_count)->toBe(1)
        ->and($user->fresh()->followers_count)->toBe(1)
        ->and($me->fresh()->following_count)->toBe(1);
});

it('leaves the influencer with the same id alone when a deleted user is unfollowed', function () {
    $me = User::factory()->create();
    [$user, $influencer, $toUser] = sameIdFollowees($me);
    $user->delete();

    Sanctum::actingAs($me);
    $this->deleteJson("/api/v1/follows/{$toUser->id}")->assertOk();

    expect($influencer->fresh()->followers_count)->toBe(1);
});

it('keeps listing the follow of a deleted account, so it can still be removed', function () {
    $me = User::factory()->create();
    $target = User::factory()->create(['is_public' => true]);
    $follow = app(FollowRepository::class)->follow($me, $target);
    $target->delete();

    Sanctum::actingAs($me);
    expect($this->getJson('/api/v1/me/follows')->assertOk()->json('data'))
        ->toBe([['id' => (string) $follow->id, 'followable_type' => 'user', 'followee' => null]]);
});

it('moves the counters once when a follow, or an unfollow, is repeated', function () {
    $me = User::factory()->create();
    $target = User::factory()->create(['is_public' => true]);
    $other = User::factory()->create(['is_public' => true]);
    $follows = app(FollowRepository::class);
    $follows->follow($me, $other);

    $won = $follows->follow($me, $target);
    $lost = $follows->follow($me, $target);

    expect($won->wasRecentlyCreated)->toBeTrue()
        ->and($lost->wasRecentlyCreated)->toBeFalse()
        ->and($me->fresh()->following_count)->toBe(2)
        ->and($target->fresh()->followers_count)->toBe(1);

    $follows->follow(User::factory()->create(), $target);
    $follows->unfollow($won);
    $follows->unfollow($won);

    expect($me->fresh()->following_count)->toBe(1)
        ->and($target->fresh()->followers_count)->toBe(1);
});

it('422s a bad cursor on every follow list', function (string $path, string $namespace) {
    $me = User::factory()->create(['is_public' => true, 'username' => 'cursored']);
    Sanctum::actingAs($me);

    foreach (['garbage', KeysetCursor::encode('feed', [1]), KeysetCursor::encode($namespace, [1e300])] as $cursor) {
        $this->getJson($path.'?cursor='.urlencode($cursor))->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    }
    $this->getJson($path.'?cursor='.urlencode(KeysetCursor::encode($namespace, [1])))->assertOk();
})->with([
    ['/api/v1/me/follows', 'me-follows'],
    ['/api/v1/users/cursored/followers', 'profile-follows'],
    ['/api/v1/users/cursored/following', 'profile-follows'],
]);

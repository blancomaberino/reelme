<?php

use App\Enums\ShareStatus;
use App\Models\FeedDismissal;
use App\Models\Place;
use App\Models\Share;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

// publishedShare() lives in tests/Helpers/PipelineHelpers.php (loaded via Pest.php).

it('hides a dismissed share from the viewer feed only, not guests', function () {
    $place = Place::factory()->active()->atPoint(38.7, -9.1)->create(['name' => 'Ramiro']);
    $keep = publishedShare($place, publishedAt: now()->subHour()->toDateTimeString());
    $hide = publishedShare($place, publishedAt: now()->subMinutes(30)->toDateTimeString());

    $me = User::factory()->create();
    Sanctum::actingAs($me);

    // Before hiding: both shares show for the authed viewer.
    expect(collect($this->getJson('/api/v1/feed')->json('data'))->pluck('id')->all())
        ->toEqualCanonicalizing([(string) $keep->id, (string) $hide->id]);

    $this->postJson('/api/v1/feed/hidden', ['share_id' => $hide->id])->assertStatus(201);

    // After: the authed viewer no longer sees it…
    expect(collect($this->getJson('/api/v1/feed')->json('data'))->pluck('id')->all())
        ->toBe([(string) $keep->id]);

    // …but a guest (no token) still sees both — the hide is per-user.
    $this->app['auth']->forgetGuards();
    expect(collect($this->getJson('/api/v1/feed')->json('data'))->pluck('id')->all())
        ->toEqualCanonicalizing([(string) $keep->id, (string) $hide->id]);
});

it('un-hides a share and restores it to the feed', function () {
    $place = Place::factory()->active()->atPoint(38.7, -9.1)->create();
    $share = publishedShare($place);
    $me = User::factory()->create();
    Sanctum::actingAs($me);

    $this->postJson('/api/v1/feed/hidden', ['share_id' => $share->id])->assertStatus(201);
    expect($this->getJson('/api/v1/feed')->json('data'))->toBeEmpty();

    $this->deleteJson("/api/v1/feed/hidden/{$share->id}")->assertOk();
    expect(collect($this->getJson('/api/v1/feed')->json('data'))->pluck('id')->all())
        ->toBe([(string) $share->id]);
});

it('is idempotent — hiding twice keeps one row and 200s the second time', function () {
    $place = Place::factory()->active()->atPoint(38.7, -9.1)->create();
    $share = publishedShare($place);
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/v1/feed/hidden', ['share_id' => $share->id])->assertStatus(201);
    $this->postJson('/api/v1/feed/hidden', ['share_id' => $share->id])->assertStatus(200);
    expect(FeedDismissal::count())->toBe(1);
});

it('scopes dismissals per user — one user hiding does not affect another', function () {
    $place = Place::factory()->active()->atPoint(38.7, -9.1)->create();
    $share = publishedShare($place);

    Sanctum::actingAs(User::factory()->create());
    $this->postJson('/api/v1/feed/hidden', ['share_id' => $share->id])->assertStatus(201);

    Sanctum::actingAs(User::factory()->create());
    expect(collect($this->getJson('/api/v1/feed')->json('data'))->pluck('id')->all())
        ->toBe([(string) $share->id]);
});

it('rejects a guest dismiss (401) and a bad share_id (422)', function () {
    $this->postJson('/api/v1/feed/hidden', ['share_id' => 1])->assertStatus(401);

    Sanctum::actingAs(User::factory()->create());
    $this->postJson('/api/v1/feed/hidden', ['share_id' => 999999])->assertStatus(422);
    $this->postJson('/api/v1/feed/hidden', [])->assertStatus(422);
});

it('rejects hiding a non-published share (422 — not feed-visible)', function () {
    $unpublished = Share::factory()->create(['status' => ShareStatus::Review]);
    Sanctum::actingAs(User::factory()->create());

    $this->postJson('/api/v1/feed/hidden', ['share_id' => $unpublished->id])->assertStatus(422);
});

it('un-hides one share for one user, and leaves every other dismissal in place', function () {
    $place = Place::factory()->active()->atPoint(38.7, -9.1)->create();
    [$first, $second] = [publishedShare($place), publishedShare($place)];
    [$me, $other] = User::factory()->count(2)->create();
    foreach ([$me, $other] as $viewer) {
        foreach ([$first, $second] as $share) {
            FeedDismissal::create(['user_id' => $viewer->id, 'share_id' => $share->id]);
        }
    }

    Sanctum::actingAs($me);
    $this->deleteJson("/api/v1/feed/hidden/{$first->id}")->assertOk();

    expect(FeedDismissal::query()->where('user_id', $me->id)->pluck('share_id')->all())->toBe([$second->id])
        ->and(FeedDismissal::query()->where('user_id', $other->id)->count())->toBe(2);
});

it('still shows a share I hid from my feed on its author’s profile', function () {
    $author = User::factory()->create(['is_public' => true, 'username' => 'hidden-author']);
    $share = publishedShare(Place::factory()->active()->atPoint(38.7, -9.1)->create(), $author);

    Sanctum::actingAs(User::factory()->create());
    $this->postJson('/api/v1/feed/hidden', ['share_id' => $share->id])->assertStatus(201);

    expect($this->getJson('/api/v1/users/hidden-author')->assertOk()->json('data.shares.*.id'))->toBe([(string) $share->id]);
});

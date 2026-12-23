<?php

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\PlaceList;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

// --- Panel access control ---

it('redirects guests from the admin panel to login', function () {
    $this->get('/admin')->assertRedirect('/admin/login');
});

it('forbids non-admin users from the admin panel', function () {
    $this->actingAs(User::factory()->create()); // is_admin = false

    $this->get('/admin')->assertForbidden();
});

it('allows admins into the admin panel', function () {
    $this->actingAs(User::factory()->admin()->create());

    $this->get('/admin')->assertOk();
});

it('blocks non-admins from the Users resource directly (not just /admin)', function () {
    $this->actingAs(User::factory()->create());

    // Hardens against panel-middleware regression: the resource page itself is denied.
    $this->get('/admin/users')->assertForbidden();
});

// --- Users resource ---

it('lists users and searches by username', function () {
    $this->actingAs(User::factory()->admin()->create());

    $target = User::factory()->create(['username' => 'findme']);
    $other = User::factory()->create(['username' => 'somebodyelse']);

    Livewire::test(ListUsers::class)
        ->searchTable('findme')
        ->assertCanSeeTableRecords([$target])
        ->assertCanNotSeeTableRecords([$other]);
});

it('creates a user with a usable (hashed) password via the panel', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(CreateUser::class)
        ->fillForm([
            'name' => 'New Person',
            'username' => 'newperson',
            'email' => 'new@example.com',
            'password' => 'secret123!',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $user = User::where('email', 'new@example.com')->first();
    expect($user)->not->toBeNull()
        ->and(Hash::check('secret123!', $user->password))->toBeTrue()
        ->and($user->is_public)->toBeTrue(); // default matches the DB default
});

it('requires a password when creating a user (no dead accounts)', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(CreateUser::class)
        ->fillForm(['name' => 'No Pass', 'username' => 'nopass', 'email' => 'nopass@example.com'])
        ->call('create')
        ->assertHasFormErrors(['password' => 'required']);

    expect(User::where('email', 'nopass@example.com')->exists())->toBeFalse();
});

it('rejects a duplicate email on user creation with a validation error (not a 500)', function () {
    $this->actingAs(User::factory()->admin()->create());
    User::factory()->create(['email' => 'taken@example.com']);

    Livewire::test(CreateUser::class)
        ->fillForm([
            'name' => 'Dup',
            'username' => 'dupuser',
            'email' => 'taken@example.com',
            'password' => 'secret123!',
        ])
        ->call('create')
        ->assertHasFormErrors(['email']);
});

it('edits role flags and persists them', function () {
    $this->actingAs(User::factory()->admin()->create());

    $user = User::factory()->create(['is_influencer' => false]);

    Livewire::test(EditUser::class, ['record' => $user->getKey()])
        ->fillForm(['is_influencer' => true])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($user->refresh()->is_influencer)->toBeTrue();
});

// --- Ban / unban ---

it('bans a user: revokes tokens, soft-deletes, and blocks API login', function () {
    $this->actingAs(User::factory()->admin()->create());

    $user = User::factory()->create([
        'email' => 'victim@example.com',
        'password' => 'secret123!',
    ]);
    $token = $user->createToken('phone')->plainTextToken;
    $group = PlaceList::factory()->create(['user_id' => $user->id, 'is_group' => true]);
    $group->members()->create(['user_id' => ($friend = User::factory()->create())->id]);

    Livewire::test(ListUsers::class)->callAction(TestAction::make('ban')->table($user));

    // Soft-deleted + tokens revoked.
    expect($user->fresh()->trashed())->toBeTrue()
        ->and($user->tokens()->count())->toBe(0)
        // Not left with somebody who is gone for good.
        ->and($group->fresh()->user_id)->toBe($friend->id);

    // The old bearer token no longer authenticates.
    $this->app['auth']->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/me')->assertStatus(401);

    // A fresh API login is rejected (soft-deleted user is out of scope).
    $this->postJson('/api/v1/auth/login', [
        'email' => 'victim@example.com',
        'password' => 'secret123!',
        'device_name' => 'phone',
    ])->assertStatus(422);
});

it('unbans a soft-deleted user', function () {
    $this->actingAs(User::factory()->admin()->create());

    $user = User::factory()->create();
    $user->delete();

    Livewire::test(ListUsers::class)->callAction(TestAction::make('unban')->table($user));

    expect($user->fresh()->trashed())->toBeFalse();
});

it('prevents an admin from banning themselves', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    // Self-ban action is disabled; the account stays active.
    Livewire::test(ListUsers::class)
        ->assertActionDisabled(TestAction::make('ban')->table($admin));

    expect($admin->fresh()->trashed())->toBeFalse();
});

// --- Country (T-110) ---

it('edits a user country from the panel, and shows it by name in the table', function () {
    $this->actingAs(User::factory()->admin()->create());

    $user = User::factory()->create(['country_code' => null]);

    Livewire::test(EditUser::class, ['record' => $user->getKey()])
        ->assertFormFieldExists('country_code')
        ->fillForm(['country_code' => 'ES'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($user->fresh()->country_code)->toBe('ES');

    // The column renders the name, not the stored code — an admin scanning the
    // list should not have to know that BQ is Bonaire.
    Livewire::test(ListUsers::class)->assertSee('Spain');
});

it('clears a country back to null from the panel', function () {
    $this->actingAs(User::factory()->admin()->create());

    // Starting FROM a value: setting null on a row that was already null proves
    // nothing about whether the field can be emptied.
    $user = User::factory()->create(['country_code' => 'ES']);

    Livewire::test(EditUser::class, ['record' => $user->getKey()])
        ->fillForm(['country_code' => null])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($user->fresh()->country_code)->toBeNull();
});

/**
 * The Places form validates a country with `maxLength(2)`, which accepts "ZZ".
 * This resource must not inherit that: a Select can only ever submit an option,
 * and the option list is the API's own allow-list.
 */
it('offers only real ISO countries — the loose place-form check is not copied here', function () {
    $this->actingAs(User::factory()->admin()->create());

    // Starting FROM a value. With a null country, `not->toBe('ZZ')` passes
    // whether the submit was REJECTED or silently coerced to null by the
    // model mutator — the two outcomes this test exists to tell apart.
    $user = User::factory()->create(['country_code' => 'ES']);

    Livewire::test(EditUser::class, ['record' => $user->getKey()])
        ->fillForm(['country_code' => 'ZZ'])
        ->call('save')
        ->assertHasFormErrors(['country_code']);

    expect($user->fresh()->country_code)->toBe('ES');
});

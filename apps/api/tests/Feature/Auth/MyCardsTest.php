<?php

use App\Models\User;
use App\Repositories\Contracts\PaymentCardRepository;
use App\Services\Gdpr\UserDataExporter;
use App\Services\Gdpr\UserDataPurger;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

function withCards(string ...$cards): User
{
    $user = User::factory()->create();
    app(PaymentCardRepository::class)->change($user, array_values($cards), []);

    return $user->refresh();
}

/** @return list<string>|null */
function savedCards(User $user): ?array
{
    return User::withTrashed()->findOrFail($user->id)->payment_cards;
}

it('asks for an account', function () {
    $this->patchJson('/api/v1/me/cards', ['add' => ['OCA'], 'remove' => []])->assertUnauthorized();
});

it('answers with the list when nothing changes', function () {
    Sanctum::actingAs(User::factory()->create());
    $this->patchJson('/api/v1/me/cards', ['add' => [], 'remove' => []])
        ->assertOk()->assertExactJson(['data' => ['cards' => []], 'meta' => []]);

    Sanctum::actingAs(withCards('OCA'));
    $this->patchJson('/api/v1/me/cards', ['add' => [], 'remove' => []])->assertJsonPath('data.cards', ['OCA']);
});

it('adds and takes off the caller\'s cards, whatever their case, and nobody else\'s', function () {
    $other = withCards('BBVA', 'OCA');
    Sanctum::actingAs($user = withCards('Santander', 'OCA'));

    $change = ['add' => [' Itaú ', 'itaú', 'SANTANDER'], 'remove' => ['oca', 'Never had']];
    $this->patchJson('/api/v1/me/cards', $change)->assertOk()->assertJsonPath('data.cards', ['Santander', 'Itaú']);
    // The phone repeats it when the answer never arrived.
    $this->patchJson('/api/v1/me/cards', $change)->assertJsonPath('data.cards', ['Santander', 'Itaú']);

    expect(savedCards($user))->toBe(['Santander', 'Itaú'])
        ->and(savedCards($other))->toBe(['BBVA', 'OCA']);
});

it('keeps what another phone saved after this one last looked', function () {
    $stale = withCards('OCA');
    app(PaymentCardRepository::class)->change(User::findOrFail($stale->id), ['BBVA'], []);
    DB::enableQueryLog();

    expect(app(PaymentCardRepository::class)->change($stale, ['Itaú'], ['OCA']))->toBe(['BBVA', 'Itaú'])
        // Two at the same time wait for each other.
        ->and(implode(' ', array_column(DB::getQueryLog(), 'query')))->toContain('for update');
});

it('does not take two names for one because they are equal as numbers', function () {
    expect(savedCards(withCards('10', '1e1')))->toBe(['10', '1e1']);
});

it('stops at the limit of the filter instead of refusing', function () {
    $cards = array_map(fn (int $n): string => "Card {$n}", range(1, 49));
    Sanctum::actingAs($user = withCards(...$cards));

    $this->patchJson('/api/v1/me/cards', ['add' => ['Fits', 'Does not'], 'remove' => []])
        ->assertOk()->assertJsonCount(50, 'data.cards')->assertJsonPath('data.cards.49', 'Fits');

    expect(savedCards($user))->toHaveCount(50);
});

it('refuses names it could not filter by, and keeps the saved list', function (array $body, string $field) {
    Sanctum::actingAs($user = withCards('OCA'));

    $response = $this->patchJson('/api/v1/me/cards', $body + ['add' => ['BBVA'], 'remove' => ['OCA']])->assertUnprocessable();

    expect($response->json('error.details'))->toHaveKey($field)
        ->and(savedCards($user))->toBe(['OCA']);
})->with([
    'not a list' => [['add' => ['a' => 'OCA']], 'add'],
    'too many' => [['add' => array_map(strval(...), range(1, 51))], 'add'],
    'a name too long' => [['remove' => [str_repeat('a', 65)]], 'remove.0'],
    'a card number' => [['add' => ['4111 1111-1111.1111']], 'add.0'],
    'a blank name' => [['add' => ['  ']], 'add.0'],
    'not a name' => [['add' => [['OCA']]], 'add.0'],
]);

it('keeps them out of the profile, for everybody and for the person too', function () {
    $user = withCards('Banco Secreto');
    $user->update(['is_public' => true]);

    $this->getJson("/api/v1/users/{$user->username}")->assertOk()->assertDontSee('Banco Secreto');

    Sanctum::actingAs($user->fresh() ?? $user);
    // The app saves this answer on the phone unencrypted.
    $this->getJson('/api/v1/me')->assertOk()->assertDontSee('Banco Secreto');
    // Nor by the way a profile is edited.
    $this->patchJson('/api/v1/me', ['name' => 'Ana', 'payment_cards' => ['BBVA']])->assertOk()->assertDontSee('BBVA');

    expect(savedCards($user))->toBe(['Banco Secreto'])
        ->and($user->fresh()?->toArray())->not->toHaveKey('payment_cards')
        // Encrypted, so the text of a failed query says nothing.
        ->and(DB::table('users')->where('id', $user->id)->value('payment_cards'))->toBeString()->not->toContain('Secreto');
});

it('gives them in the copy of the data, and erases them with the account', function () {
    $user = withCards('OCA')->fresh() ?? throw new RuntimeException('no user');

    expect(app(UserDataExporter::class)->collect($user)['profile']['payment_cards'])->toBe(['OCA']);

    app(UserDataPurger::class)->purge($user);

    expect(DB::table('users')->where('id', $user->id)->value('payment_cards'))->toBeNull();
});

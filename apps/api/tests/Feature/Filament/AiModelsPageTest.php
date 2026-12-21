<?php

use App\Filament\Pages\AiModels;
use App\Models\AiModelChain;
use App\Models\User;
use App\Repositories\AiModelChainRepository;
use App\Services\AI\RoutingChain;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/**
 * /admin/ai-models: the only place where the models that analyse shared videos
 * are chosen. That a saved order drives a real run is pinned in
 * ModelRouterClaudeFirstTest.
 */
const SERVER_ORDER = ['claude-haiku-5-5', 'claude-sonnet-5-5', 'local', 'claude-opus-5-5'];

beforeEach(function () {
    Cache::flush();
    config()->set('ai.anthropic.api_key', 'test-key');
    Http::fake(['*/api/tags' => Http::response(['models' => []])]);
    $this->admin = User::factory()->admin()->create(['username' => 'ops']);
});

/** @param  list<string>  $steps */
function aiModelsForm(array $steps): array
{
    return ['steps' => array_map(fn (string $step): array => ['step' => $step], $steps)];
}

it('is reachable from the panel for an admin and refused to everyone else', function () {
    $this->actingAs($this->admin)->get('/admin/ai-models')->assertOk()->assertSee('Save order');
    $this->actingAs(User::factory()->create())->get('/admin/ai-models')->assertForbidden();
});

it('refuses a save sent by an admin who lost the role with the page open', function () {
    $this->actingAs($this->admin);
    $page = Livewire::test(AiModels::class)->set('data', aiModelsForm(['local']));
    $this->admin->forceFill(['is_admin' => false])->save();

    $page->call('save')->assertForbidden();
    expect(AiModelChain::count())->toBe(0);
});

it('refuses a non-admin who opens the component directly', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test(AiModels::class)->assertForbidden();
});

it('starts from the server order, with the price of each model', function () {
    $this->actingAs($this->admin);

    $page = Livewire::test(AiModels::class)
        ->assertSee('the order from the server configuration')
        ->assertSee('Claude Haiku 5.5, about $0.006 per video')
        ->assertActionHidden('useServerOrder');

    expect(array_values(array_map(fn (array $row): string => $row['step'], $page->get('data.steps'))))->toBe(SERVER_ORDER);
});

it('puts the saved order in force and names who saved it', function () {
    $this->actingAs($this->admin);

    Livewire::test(AiModels::class)
        ->set('data', aiModelsForm(['claude-sonnet-5-5', 'local']))
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('the order saved by ops');

    expect(app(RoutingChain::class)->steps())->toBe(['claude-sonnet-5-5', 'local'])
        ->and(AiModelChain::sole()->set_by_user_id)->toBe($this->admin->id);
});

it('returns to the server order', function () {
    $this->actingAs($this->admin);
    app(AiModelChainRepository::class)->record('anthropic', ['local'], $this->admin);

    Livewire::test(AiModels::class)->callAction('useServerOrder')->assertSee('restored by ops')->assertActionHidden('useServerOrder');

    expect(app(RoutingChain::class)->steps())->toBe(SERVER_ORDER)
        ->and(AiModelChain::count())->toBe(2); // the earlier order stays on record
});

it('refuses an order that is empty, repeated or not on the allowlist', function (array $steps, string $message) {
    $this->actingAs($this->admin);

    Livewire::test(AiModels::class)->set('data', aiModelsForm($steps))->call('save')->assertHasErrors()->assertSee($message);

    expect(AiModelChain::count())->toBe(0);
})->with([
    'empty' => [[], 'Keep at least one model'],
    'repeated' => [['local', 'local'], 'already in the list'],
    'unknown model' => [['local', 'gpt-9'], 'is invalid'],
    'model of the other provider' => [['local', 'google/gemini-2.0-flash-001'], 'is invalid'],
    'blank row' => [['local', ''], 'is required'],
]);

it('refuses an order in which no model can run, and says why each one cannot', function () {
    $this->actingAs($this->admin);
    config()->set('ai.max_cost_per_run', 0.10); // Opus is over it
    Http::swap(new Factory);
    Http::fake(fn () => throw new ConnectionException('down'));

    Livewire::test(AiModels::class)
        ->assertSee('(over the limit per video)')
        ->assertSee('(not responding)')
        ->set('data', aiModelsForm(['claude-opus-5-5', 'local']))
        ->call('save')
        ->assertHasErrors('data.steps')
        ->assertSee('None of these models can run right now');

    expect(AiModelChain::count())->toBe(0);
});

it('accepts an order with a model that is down when another one can run (excluded case)', function () {
    $this->actingAs($this->admin);
    config()->set('ai.anthropic.api_key', '');

    Livewire::test(AiModels::class)
        ->assertSee('(no API key)')
        ->set('data', aiModelsForm(['claude-haiku-5-5', 'local']))
        ->call('save')
        ->assertHasNoErrors();

    expect(app(RoutingChain::class)->steps())->toBe(['claude-haiku-5-5', 'local']);
});

it('warns about a model that costs more than one user may spend in a day', function () {
    $this->actingAs($this->admin);
    config()->set('ai.daily_user_budget', 0.20);

    Livewire::test(AiModels::class)
        ->assertSee('(over the daily limit per user)')
        ->set('data', aiModelsForm(['claude-opus-5-5']))
        ->call('save')
        ->assertHasErrors('data.steps');

    expect(AiModelChain::count())->toBe(0);
});

it('records nothing when the order in use is saved again', function () {
    $this->actingAs($this->admin);
    app(AiModelChainRepository::class)->record('anthropic', ['local'], $this->admin);

    Livewire::test(AiModels::class)->call('save')->assertHasNoErrors()->assertNotified('Nothing to save: this order is already in use');

    expect(AiModelChain::count())->toBe(1);
});

it('does not undo a change another admin made while the page was open', function () {
    $this->actingAs($this->admin);
    $page = Livewire::test(AiModels::class);
    app(AiModelChainRepository::class)->record('anthropic', ['local'], User::factory()->admin()->create());

    $page->set('data', aiModelsForm(SERVER_ORDER))->call('save')->assertNotified('Not saved: the order changed while this page was open');
    expect(app(RoutingChain::class)->steps())->toBe(['local']);

    // The page now holds the current order, so the next save goes through.
    $page->set('data', aiModelsForm(['claude-sonnet-5-5']))->call('save');
    expect(app(RoutingChain::class)->steps())->toBe(['claude-sonnet-5-5']);
});

it('does not restore the server order over a change made while the page was open', function () {
    $this->actingAs($this->admin);
    $orders = app(AiModelChainRepository::class);
    $orders->record('anthropic', ['claude-haiku-5-5'], $this->admin);
    $page = Livewire::test(AiModels::class);
    $orders->record('anthropic', ['local'], User::factory()->admin()->create());

    $page->callAction('useServerOrder')->assertNotified('Not saved: the order changed while this page was open');

    expect(app(RoutingChain::class)->steps())->toBe(['local']);
});

it('says the server order is in use when no saved model is available any more', function () {
    $this->actingAs($this->admin);
    app(AiModelChainRepository::class)->record('anthropic', ['claude-retired'], $this->admin);

    Livewire::test(AiModels::class)
        ->assertSee('No model of the order saved by ops')
        ->assertDontSee('In use: the order saved');
});

it('ignores the order saved for the other provider', function () {
    app(AiModelChainRepository::class)->record('openrouter', ['local'], $this->admin);

    expect(app(RoutingChain::class)->steps())->toBe(SERVER_ORDER);
});

it('drops a saved model that is no longer on the allowlist, and falls back when none is left', function () {
    $orders = app(AiModelChainRepository::class);

    $orders->record('anthropic', ['claude-retired', 'claude-sonnet-5-5'], $this->admin);
    expect(app(RoutingChain::class)->steps())->toBe(['claude-sonnet-5-5']);

    $orders->record('anthropic', ['claude-retired'], $this->admin);
    expect(app(RoutingChain::class)->steps())->toBe(SERVER_ORDER);
});

it('gives users no way to see or choose a model', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->getJson('/api/v1/analysis/models')->assertNotFound();
    $this->putJson('/api/v1/me/analysis-preference', ['model' => 'claude-opus-5-5'])->assertNotFound();
    expect($this->getJson('/api/v1/me')->assertOk()->json('data.user'))->toHaveKey('username')->not->toHaveKey('preferred_analysis_model')
        ->and(Schema::hasColumn('users', 'preferred_analysis_model'))->toBeFalse();
});

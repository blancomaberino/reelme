<?php

use App\Models\User;
use App\Support\Contracts\ApiSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('ai.ollama.url', 'http://ollama.test:11434');
});

it('requires authentication for the models endpoint', function () {
    $this->getJson('/api/v1/analysis/models')->assertUnauthorized();
});

it('returns auto first, live local vision models, then curated remote models', function () {
    Http::fake(['*/api/tags' => Http::response(['models' => [
        ['name' => 'qwen2.5-vl:7b', 'details' => ['family' => 'qwen2']],
        ['name' => 'qwen2.5:14b', 'details' => ['family' => 'qwen2']], // text-only, filtered out
    ]])]);
    Sanctum::actingAs(User::factory()->create());

    $response = $this->getJson('/api/v1/analysis/models')->assertOk();
    $models = $response->json('data.models');

    expect($models[0]['id'])->toBe('auto')
        ->and($models[0]['default'])->toBeTrue();

    $ids = array_column($models, 'id');
    expect($ids)->toContain('qwen2.5-vl:7b')     // vision local surfaced
        ->and($ids)->not->toContain('qwen2.5:14b') // text-only local filtered
        ->and($ids)->toContain('claude-opus-5-5'); // curated remote (Claude)

    $local = collect($models)->firstWhere('id', 'qwen2.5-vl:7b');
    expect($local['engine'])->toBe('local')->and($local['cost_class'])->toBe('free');
});

it('serves every catalog entry in the contract shape the mobile picker is typed from', function (string $driver) {
    config()->set('ai.remote_driver', $driver);
    Http::fake(['*/api/tags' => Http::response(['models' => [
        ['name' => 'qwen2.5-vl:7b', 'details' => ['family' => 'qwen2']],
    ]])]);
    Sanctum::actingAs(User::factory()->create());

    $models = $this->getJson('/api/v1/analysis/models')->assertOk()->json('data.models');

    // One entry of each kind — auto, local, hosted — or the loop proves less than it says.
    expect(array_unique(array_column($models, 'engine')))->toContain('auto', 'local', $driver);
    foreach ($models as $model) {
        expect(ApiSchema::errors(ApiSchema::validate($model, 'analysis-model')))->toBe([]);
    }
})->with(['anthropic', 'openrouter']);

it('degrades gracefully to no local section when Ollama is down', function () {
    Http::fake(fn () => throw new ConnectionException('down'));
    Sanctum::actingAs(User::factory()->create());

    $models = $this->getJson('/api/v1/analysis/models')->assertOk()->json('data.models');
    $engines = array_column($models, 'engine');

    expect($engines)->not->toContain('local')      // no local entries
        ->and($engines)->toContain('anthropic');  // remote still listed
});

it('persists a valid preferred model via PUT /me/analysis-preference', function () {
    Http::fake(['*/api/tags' => Http::response(['models' => []])]);
    $user = User::factory()->create(['preferred_analysis_model' => null]);
    Sanctum::actingAs($user);

    $this->putJson('/api/v1/me/analysis-preference', ['model' => 'claude-sonnet-5-5'])
        ->assertOk()
        ->assertJsonPath('data.user.preferred_analysis_model', 'claude-sonnet-5-5');

    expect($user->fresh()->preferred_analysis_model)->toBe('claude-sonnet-5-5');
});

it('resets the preference to null when auto is chosen', function () {
    Http::fake(['*/api/tags' => Http::response(['models' => []])]);
    $user = User::factory()->create(['preferred_analysis_model' => 'claude-sonnet-5-5']);
    Sanctum::actingAs($user);

    $this->putJson('/api/v1/me/analysis-preference', ['model' => 'auto'])->assertOk();

    expect($user->fresh()->preferred_analysis_model)->toBeNull();
});

it('rejects an unknown model id with 422', function () {
    Http::fake(['*/api/tags' => Http::response(['models' => []])]);
    Sanctum::actingAs(User::factory()->create());

    // Canonical error envelope: {"error": {code, message, details, ...}} (03 §1).
    $this->putJson('/api/v1/me/analysis-preference', ['model' => 'evil/not-a-real-model'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonPath('error.details.model.0', fn ($msg) => is_string($msg));
});

it('prices auto as what it runs first: cheap Haiku by default, free under local_first', function () {
    Http::fake(['*/api/tags' => Http::response(['models' => []])]);
    Sanctum::actingAs(User::factory()->create());

    config()->set('ai.local_first', false);
    expect($this->getJson('/api/v1/analysis/models')->json('data.models.0.cost_class'))->toBe('cheap');

    config()->set('ai.local_first', true);
    expect($this->getJson('/api/v1/analysis/models')->json('data.models.0.cost_class'))->toBe('free');
});

it('serves a pin to a retired OpenRouter model as auto (null), so the picker shows auto selected', function () {
    Sanctum::actingAs(User::factory()->create(['preferred_analysis_model' => 'google/gemini-2.0-flash-001']));

    expect($this->getJson('/api/v1/me')->assertOk()->json('data.user.preferred_analysis_model'))->toBeNull();
});

it('keeps serving a pin to an active Claude model or a local tag (excluded cases)', function (string $pin) {
    Sanctum::actingAs(User::factory()->create(['preferred_analysis_model' => $pin]));

    expect($this->getJson('/api/v1/me')->assertOk()->json('data.user.preferred_analysis_model'))->toBe($pin);
})->with(['claude-sonnet-5-5', 'qwen2.5-vl:7b']);

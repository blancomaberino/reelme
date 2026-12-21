<?php

use App\Services\AI\CuratedModels;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

uses(TestCase::class);

/*
| CuratedModels::chain() turns AI_ENGINE_CHAIN into the order `auto` tries the
| engines in. The value is operator-typed, so a typo must drop a step, never
| send an unknown id to a paid API or leave `auto` with nothing to run.
*/

beforeEach(function () {
    config()->set('ai.remote_driver', 'anthropic');
    config()->set('ai.local_first', false);
    config()->set('ai.anthropic.default_model', 'claude-haiku-5-5');
});

it('ships cheapest first, with the free local engine before Opus', function () {
    // The committed default, whatever this machine's .env says.
    expect(file_get_contents(config_path('ai.php')))
        ->toContain("env('AI_ENGINE_CHAIN', 'claude-haiku-5-5,claude-sonnet-5-5,local,claude-opus-5-5')");
});

it('parses the configured chain', function (mixed $configured, array $expected) {
    config()->set('ai.anthropic.chain', $configured);

    expect((new CuratedModels)->chain())->toBe($expected);
})->with([
    'the default' => ['claude-haiku-5-5,claude-sonnet-5-5,local,claude-opus-5-5', ['claude-haiku-5-5', 'claude-sonnet-5-5', 'local', 'claude-opus-5-5']],
    'spaces around the ids' => [' claude-sonnet-5-5 , local ', ['claude-sonnet-5-5', 'local']],
    'an unknown id is dropped' => ['claude-haiku-9,local', ['local']],
    'another driver\'s id is dropped' => ['google/gemini-2.0-flash-001,claude-haiku-5-5', ['claude-haiku-5-5']],
    'a repeated step runs once' => ['claude-haiku-5-5,local,claude-haiku-5-5', ['claude-haiku-5-5', 'local']],
    'empty falls back to local, then the default model' => ['', ['local', 'claude-haiku-5-5']],
    'all unknown falls back too' => ['nope,,also-nope', ['local', 'claude-haiku-5-5']],
    'null falls back too' => [null, ['local', 'claude-haiku-5-5']],
]);

it('lets local_first override the chain', function () {
    config()->set('ai.local_first', true);
    config()->set('ai.anthropic.chain', 'claude-opus-5-5');

    expect((new CuratedModels)->chain())->toBe(['local', 'claude-haiku-5-5']);
});

it('keeps the OpenRouter rollback hosted-first, with Ollama behind it', function () {
    config()->set('ai.remote_driver', 'openrouter');

    expect((new CuratedModels)->chain())->toBe([(string) config('ai.openrouter.default_model'), 'local']);
});

it('warns about a step it drops, and about nothing in a clean chain', function () {
    Log::spy();
    config()->set('ai.anthropic.chain', 'claude-haiku-5-5,local');
    (new CuratedModels)->chain();
    Log::shouldNotHaveReceived('warning');

    config()->set('ai.anthropic.chain', 'claude-haiku-5.5,claude-sonnet-5-5'); // a typo in the cheap step
    (new CuratedModels)->chain();
    Log::shouldHaveReceived('warning')->once()
        ->with('ai.chain: unknown step ignored', ['step' => 'claude-haiku-5.5', 'driver' => 'anthropic']);
});

it('keeps a hosted step under the OpenRouter rollback when the configured default is not curated', function () {
    config()->set('ai.remote_driver', 'openrouter');
    config()->set('ai.openrouter.default_model', 'vendor/not-curated');

    $models = new CuratedModels;

    expect($models->chain())->toBe([$models->cheapest()['id'], 'local']);
});

it('says so when the configured default model is not curated', function () {
    Log::spy();
    config()->set('ai.anthropic.default_model', 'claude-haiku-9');

    expect((new CuratedModels)->defaultModel())->toBe((new CuratedModels)->cheapest()['id']);

    Log::shouldHaveReceived('warning')->with('ai.default_model: not curated, using the cheapest', ['model' => 'claude-haiku-9', 'driver' => 'anthropic']);
});

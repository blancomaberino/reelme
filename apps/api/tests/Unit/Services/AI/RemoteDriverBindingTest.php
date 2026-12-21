<?php

use App\Services\AI\ClaudeClient;
use App\Services\AI\Contracts\AnalysisEngine;
use App\Services\AI\CuratedModels;
use App\Services\AI\OpenRouterClient;
use Tests\TestCase;

uses(TestCase::class);

/*
| `ai.remote_driver` decides which hosted engine sits behind the AnalysisEngine
| seam, and whose curated list prices runs and fills the model picker.
*/

it('binds Claude as the remote engine by default', function () {
    config()->set('ai.remote_driver', 'anthropic');
    app()->forgetInstance(AnalysisEngine::class);

    expect(app(AnalysisEngine::class))->toBeInstanceOf(ClaudeClient::class)
        ->and(app(CuratedModels::class)->defaultModel())->toBe('claude-haiku-5-5')
        ->and(app(CuratedModels::class)->has('claude-haiku-5-5'))->toBeTrue()
        ->and(app(CuratedModels::class)->has('google/gemini-2.0-flash-001'))->toBeFalse();
});

it('binds OpenRouter when the driver says so — a rollback is an env change', function () {
    config()->set('ai.remote_driver', 'openrouter');
    app()->forgetInstance(AnalysisEngine::class);

    expect(app(AnalysisEngine::class))->toBeInstanceOf(OpenRouterClient::class)
        ->and(app(CuratedModels::class)->defaultModel())->toBe((string) config('ai.openrouter.default_model'))
        ->and(app(CuratedModels::class)->has('claude-opus-5-5'))->toBeFalse();
});

it('falls back to Claude for an unknown driver value', function () {
    config()->set('ai.remote_driver', 'gpt');
    app()->forgetInstance(AnalysisEngine::class);

    expect(app(AnalysisEngine::class))->toBeInstanceOf(ClaudeClient::class);
});

it('marks only the inactive driver\'s models as retired', function () {
    config()->set('ai.remote_driver', 'anthropic');
    $curated = new CuratedModels;

    expect($curated->isRetired('google/gemini-2.0-flash-001'))->toBeTrue() // stored before the switch
        ->and($curated->isRetired('claude-opus-5-5'))->toBeFalse()         // active
        ->and($curated->isRetired('qwen2.5-vl:7b'))->toBeFalse();          // a local tag
});

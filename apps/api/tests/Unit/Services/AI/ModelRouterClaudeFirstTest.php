<?php

use App\Enums\AnalysisEngine as AnalysisEngineEnum;
use App\Enums\AnalysisStatus;
use App\Models\AnalysisRun;
use App\Models\Share;
use App\Models\User;
use App\Services\AI\Contracts\AnalysisEngine;
use App\Services\AI\CuratedModels;
use App\Services\AI\Data\GenerationPart;
use App\Services\AI\Data\GenerationRequest;
use App\Services\AI\Data\ValidationOutcome;
use App\Services\AI\Exceptions\AllEnginesFailed;
use App\Services\AI\Exceptions\CostCapExceeded;
use App\Services\AI\Exceptions\GenerationFailed;
use App\Services\AI\LocalEngine;
use App\Services\AI\ModelRouter;
use App\Services\AI\OllamaClient;
use App\Services\AI\SpendTracker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeRemoteEngine;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
| The default routing: `auto` sends a share to Claude first and only falls back
| to the local Ollama engine when Claude cannot serve it.
*/

beforeEach(function () {
    config()->set('ai.local_first', false);
    config()->set('ai.remote_driver', 'anthropic');
    config()->set('ai.ollama.url', 'http://ollama.test:11434');
    config()->set('ai.min_confidence', 0.5);
    config()->set('ai.max_cost_per_run', 0.40);
    config()->set('ai.daily_user_budget', 2.00);
    Cache::flush();
});

function claudeFirstRouter(AnalysisEngine $remote): ModelRouter
{
    return new ModelRouter(new LocalEngine(new OllamaClient), $remote, new CuratedModels, new SpendTracker);
}

function claudeRemote(?string $raw = '{"remote":true}', float $cost = 0.004): FakeRemoteEngine
{
    return new FakeRemoteEngine(rawText: $raw, model: 'claude-opus-5-5', engine: AnalysisEngineEnum::Anthropic, costUsd: $cost);
}

/** A validator that always asks for one repair, then accepts whatever comes back. */
function repairOnce(): Closure
{
    return function (string $raw, callable $resend) {
        try {
            $resend([GenerationPart::text('fix it')], 0.0);
        } catch (GenerationFailed) {
            return ValidationOutcome::invalid();
        }

        return ValidationOutcome::valid(['place' => ['name' => 'X']], 0.9);
    };
}

function claudeFirstRequest(int $images = 1): GenerationRequest
{
    return new GenerationRequest(
        systemPrompt: 'extract',
        userParts: [GenerationPart::text('caption'), ...array_fill(0, $images, GenerationPart::image('QkFTRTY0'))],
    );
}

function ollamaUp(): void
{
    Http::fake([
        '*/api/tags' => Http::response(['models' => []]),
        '*/api/chat' => Http::response(['message' => ['content' => '{"local":true}'], 'prompt_eval_count' => 10, 'eval_count' => 5]),
    ]);
}

$valid = fn (float $c) => fn (string $raw) => ValidationOutcome::valid(['place' => ['name' => 'X']], $c);
$invalid = fn () => fn (string $raw) => ValidationOutcome::invalid();

it('sends an auto share to Claude first even when Ollama is up — one Claude row, Ollama never called', function () use ($valid) {
    ollamaUp();
    $remote = claudeRemote();

    $run = claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(), $valid(0.9));

    expect($run->engine)->toBe(AnalysisEngineEnum::Anthropic)
        ->and($run->status)->toBe(AnalysisStatus::Succeeded)
        ->and($remote->calledWithModels)->toBe(['claude-opus-5-5'])
        ->and(AnalysisRun::count())->toBe(1);

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/chat'));
});

it('falls back to Ollama when Claude produces no accepted result', function () {
    ollamaUp();
    $calls = 0;
    // Claude's output is invalid; the local one is valid.
    $validate = function (string $raw) use (&$calls) {
        $calls++;

        return $raw === '{"local":true}'
            ? ValidationOutcome::valid(['place' => ['name' => 'X']], 0.9)
            : ValidationOutcome::invalid();
    };

    $run = claudeFirstRouter(claudeRemote())->route(Share::factory()->create(), claudeFirstRequest(), $validate);

    $rows = AnalysisRun::orderBy('id')->get();
    expect($run->engine)->toBe(AnalysisEngineEnum::Local)
        ->and($run->status)->toBe(AnalysisStatus::Succeeded)
        ->and($rows)->toHaveCount(2)
        ->and($rows[0]->engine)->toBe(AnalysisEngineEnum::Anthropic)
        ->and($rows[0]->error)->toStartWith('fallback:invalid_json');
});

it('serves locally without a Claude row when no API key is configured', function () use ($valid) {
    ollamaUp();
    $remote = claudeRemote(null); // unhealthy: no key

    $run = claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(), $valid(0.9));

    // No engine ran remotely and nothing was spent: no row that the cost
    // widgets would count as a paid run.
    expect($run->engine)->toBe(AnalysisEngineEnum::Local)
        ->and($remote->calledWithModels)->toBe([]) // no doomed call
        ->and(AnalysisRun::where('engine', '<>', 'local')->count())->toBe(0)
        ->and(AnalysisRun::count())->toBe(1);
});

it('accepts a low-confidence Claude answer under remote-first instead of falling to the weaker local model', function () use ($valid) {
    ollamaUp();

    $run = claudeFirstRouter(claudeRemote())->route(Share::factory()->create(), claudeFirstRequest(), $valid(0.3));

    expect($run->engine)->toBe(AnalysisEngineEnum::Anthropic)
        ->and($run->status)->toBe(AnalysisStatus::Succeeded)
        ->and((float) $run->overall_confidence)->toBe(0.3);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/chat'));
});

it('still escalates a low-confidence local answer under local_first (excluded case)', function () use ($valid) {
    config()->set('ai.local_first', true);
    ollamaUp();
    $remote = claudeRemote();

    expect(fn () => claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(), $valid(0.3)))
        ->toThrow(AllEnginesFailed::class);

    // local was unsure → escalated to Claude (same validator, also unsure,
    // and escalated in turn): the old ADR-005 behaviour is untouched.
    expect(AnalysisRun::where('engine', 'local')->sole()->error)->toStartWith('fallback:low_confidence')
        ->and(AnalysisRun::where('engine', 'anthropic')->sole()->error)->toStartWith('fallback:low_confidence')
        ->and($remote->calledWithModels)->toBe(['claude-opus-5-5']);
});

it('books the spend of a billed Claude failure (refusal / max_tokens) against the daily budget', function () {
    Http::fake(fn () => throw new ConnectionException('down'));
    $remote = claudeRemote();
    $remote->failOnCall[0] = new GenerationFailed('Anthropic stopped before finishing the answer (max_tokens).', 0.25, 30000, 10000);
    $share = Share::factory()->create();

    expect(fn () => claudeFirstRouter($remote)->route($share, claudeFirstRequest(), fn () => ValidationOutcome::invalid()))
        ->toThrow(AllEnginesFailed::class);

    $row = AnalysisRun::where('engine', 'anthropic')->sole();
    expect((float) $row->cost_usd)->toBe(0.25)
        ->and($row->output_tokens)->toBe(10000)
        ->and($row->error)->toStartWith('fallback:ollama_error')
        ->and((new SpendTracker)->todaySpendUsd($share->user_id))->toBe(0.25);
});

it('books a failed repair re-send onto the run', function () {
    $remote = claudeRemote(cost: 0.05);
    $remote->failOnCall[1] = new GenerationFailed('refusal', 0.07, 100, 50);
    $share = Share::factory()->create();
    Http::fake(fn () => throw new ConnectionException('down'));

    expect(fn () => claudeFirstRouter($remote)->route($share, claudeFirstRequest(), repairOnce()))
        ->toThrow(AllEnginesFailed::class);

    expect($remote->calledWithModels)->toHaveCount(2)
        ->and((float) AnalysisRun::where('engine', 'anthropic')->sole()->cost_usd)->toBe(0.12)
        ->and((new SpendTracker)->todaySpendUsd($share->user_id))->toBe(0.12);
});

it('skips a repair re-send that would push the run past the per-run cap', function () {
    config()->set('ai.max_cost_per_run', 0.40);
    $remote = claudeRemote(cost: 0.38); // spent 0.38; any re-send estimate tips it over
    Http::fake(fn () => throw new ConnectionException('down'));

    expect(fn () => claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(12), repairOnce()))
        ->toThrow(AllEnginesFailed::class);

    expect($remote->calledWithModels)->toHaveCount(1); // no second paid call
});

it('makes the repair re-send when it fits the cap (excluded case)', function () {
    $remote = claudeRemote(cost: 0.01);

    $run = claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(1), repairOnce());

    expect($remote->calledWithModels)->toHaveCount(2)
        ->and($run->status)->toBe(AnalysisStatus::Succeeded)
        ->and((float) $run->cost_usd)->toBe(0.02);
});

it('skips a repair re-send that would push the user past the daily budget', function () {
    config()->set('ai.daily_user_budget', 0.05);
    $remote = claudeRemote(cost: 0.04);
    Http::fake(fn () => throw new ConnectionException('down'));

    expect(fn () => claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(1), repairOnce()))
        ->toThrow(AllEnginesFailed::class);

    expect($remote->calledWithModels)->toHaveCount(1);
});

it('throws AllEnginesFailed when Claude fails and Ollama is down', function () use ($invalid) {
    Http::fake(fn () => throw new ConnectionException('down'));

    claudeFirstRouter(claudeRemote())->route(Share::factory()->create(), claudeFirstRequest(), $invalid());
})->throws(AllEnginesFailed::class);

it('keeps local-first order when local_first is on', function () use ($valid) {
    config()->set('ai.local_first', true);
    ollamaUp();
    $remote = claudeRemote();

    $run = claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(), $valid(0.9));

    expect($run->engine)->toBe(AnalysisEngineEnum::Local)
        ->and($remote->calledWithModels)->toBe([]);
});

it('routes a pin stored for the retired OpenRouter driver as auto (Claude), not as an Ollama tag', function () use ($valid) {
    ollamaUp();
    $remote = claudeRemote();
    $user = User::factory()->create(['preferred_analysis_model' => 'google/gemini-2.0-flash-001']);
    $share = Share::factory()->for($user)->create();

    $run = claudeFirstRouter($remote)->route($share, claudeFirstRequest(), $valid(0.9));

    expect($run->engine)->toBe(AnalysisEngineEnum::Anthropic)
        ->and($remote->calledWithModels)->toBe(['claude-opus-5-5']);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/chat'));
});

it('still sends a pinned Claude model straight to Claude', function () use ($valid) {
    $remote = claudeRemote();
    $user = User::factory()->create(['preferred_analysis_model' => 'claude-sonnet-5-5']);

    $run = claudeFirstRouter($remote)->route(Share::factory()->for($user)->create(), claudeFirstRequest(), $valid(0.9));

    expect($run->engine)->toBe(AnalysisEngineEnum::Anthropic)
        ->and($remote->calledWithModels)->toBe(['claude-sonnet-5-5']);
});

it('keeps Opus for a 12-frame share under the default cap', function () use ($valid) {
    $remote = claudeRemote();

    claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(12), $valid(0.9));

    expect($remote->calledWithModels)->toBe(['claude-opus-5-5']); // not downgraded
});

it('falls back to Ollama when Claude is over the per-run cap, booking the blocked run', function () use ($valid) {
    config()->set('ai.max_cost_per_run', 0.000001); // no Claude model fits
    ollamaUp();
    $remote = claudeRemote();

    $run = claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(), $valid(0.9));

    $rows = AnalysisRun::orderBy('id')->get();
    expect($run->engine)->toBe(AnalysisEngineEnum::Local)
        ->and($run->status)->toBe(AnalysisStatus::Succeeded)
        ->and($remote->calledWithModels)->toBe([])
        ->and($rows[0]->engine)->toBe(AnalysisEngineEnum::Anthropic)
        ->and($rows[0]->error)->toStartWith('fallback:cost_cap_exceeded');
});

it('still fails a pinned Claude model over the cap with CostCapExceeded (no fallback for a pin)', function () use ($valid) {
    config()->set('ai.max_cost_per_run', 0.000001);
    ollamaUp();
    $user = User::factory()->create(['preferred_analysis_model' => 'claude-sonnet-5-5']);

    claudeFirstRouter(claudeRemote())->route(Share::factory()->for($user)->create(), claudeFirstRequest(), $valid(0.9));
})->throws(CostCapExceeded::class);

it('skips a repair re-send that could not finish inside the time budget', function () {
    config()->set('ai.time_budget_seconds', 840);
    config()->set('ai.anthropic.timeout', 180);
    $remote = claudeRemote(cost: 0.01);
    // the first call takes 700 s: a 180 s re-send would end past 840 s
    $remote->onGenerate = fn () => $this->travel(700)->seconds();
    Http::fake(fn () => throw new ConnectionException('down'));

    expect(fn () => claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(1), repairOnce()))
        ->toThrow(AllEnginesFailed::class);

    expect($remote->calledWithModels)->toHaveCount(1);
});

it('makes the repair re-send while it still fits the time budget (excluded case)', function () {
    config()->set('ai.time_budget_seconds', 840);
    config()->set('ai.anthropic.timeout', 180);
    $remote = claudeRemote(cost: 0.01);
    $remote->onGenerate = fn () => $this->travel(100)->seconds();

    $run = claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(1), repairOnce());

    expect($remote->calledWithModels)->toHaveCount(2)
        ->and($run->status)->toBe(AnalysisStatus::Succeeded);
});

it('does not start the local fallback when it could not finish inside the time budget', function () {
    config()->set('ai.time_budget_seconds', 840);
    config()->set('ai.ollama.timeout', 180);
    ollamaUp();
    $remote = claudeRemote();
    $remote->onGenerate = fn () => $this->travel(700)->seconds();

    expect(fn () => claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(), fn () => ValidationOutcome::invalid()))
        ->toThrow(AllEnginesFailed::class);

    expect(AnalysisRun::where('engine', 'local')->sole()->error)->toStartWith('fallback:time_budget');
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/chat'));
});

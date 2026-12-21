<?php

use App\Enums\AnalysisEngine as AnalysisEngineEnum;
use App\Enums\AnalysisStatus;
use App\Models\AnalysisRun;
use App\Models\Share;
use App\Models\User;
use App\Repositories\AiModelChainRepository;
use App\Services\AI\Contracts\AnalysisEngine;
use App\Services\AI\CuratedModels;
use App\Services\AI\Data\GenerationPart;
use App\Services\AI\Data\GenerationRequest;
use App\Services\AI\Data\ValidationOutcome;
use App\Services\AI\Exceptions\AllEnginesFailed;
use App\Services\AI\Exceptions\CostCapExceeded;
use App\Services\AI\Exceptions\EngineUnavailable;
use App\Services\AI\Exceptions\GenerationFailed;
use App\Services\AI\Exceptions\QuotaExhausted;
use App\Services\AI\LocalEngine;
use App\Services\AI\ModelRouter;
use App\Services\AI\OllamaClient;
use App\Services\AI\RoutingChain;
use App\Services\AI\SpendTracker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeRemoteEngine;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
| The default routing: a share walks a cost-ordered chain — Haiku, Sonnet, the
| local Ollama engine, then Opus — and stops at the first accepted answer.
*/

const HAIKU = 'claude-haiku-5-5';
const SONNET = 'claude-sonnet-5-5';
const OPUS = 'claude-opus-5-5';

beforeEach(function () {
    config()->set('ai.local_first', false);
    config()->set('ai.remote_driver', 'anthropic');
    config()->set('ai.anthropic.chain', 'claude-haiku-5-5,claude-sonnet-5-5,local,claude-opus-5-5');
    config()->set('ai.anthropic.default_model', HAIKU);
    config()->set('ai.ollama.url', 'http://ollama.test:11434');
    config()->set('ai.min_confidence', 0.5);
    config()->set('ai.max_cost_per_run', 0.35);
    config()->set('ai.daily_user_budget', 0.50);
    Cache::flush();
});

/** @param  list<string>|null  $steps */
function saveOrder(?array $steps): void
{
    app(AiModelChainRepository::class)->record('anthropic', $steps, User::factory()->admin()->create());
}

function claudeFirstRouter(AnalysisEngine $remote): ModelRouter
{
    return new ModelRouter(new LocalEngine(new OllamaClient), $remote, new CuratedModels, app(RoutingChain::class), new SpendTracker);
}

function claudeRemote(?string $raw = '{"remote":true}', float $cost = 0.004): FakeRemoteEngine
{
    return new FakeRemoteEngine(rawText: $raw, model: HAIKU, engine: AnalysisEngineEnum::Anthropic, costUsd: $cost);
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

/**
 * A validator reading the confidence each fake engine was told to answer with:
 * `{"c":0.3}` is valid at 0.3; anything without a `c` is invalid output.
 */
function byConfidence(): Closure
{
    return function (string $raw) {
        $c = json_decode($raw, true)['c'] ?? null;

        return $c === null
            ? ValidationOutcome::invalid()
            : ValidationOutcome::valid(['place' => ['name' => 'X']], (float) $c);
    };
}

/** @return list<string> the models tried, in order, one per run row */
function triedModels(): array
{
    return AnalysisRun::orderBy('id')->pluck('model')->all();
}

function claudeFirstRequest(int $images = 1): GenerationRequest
{
    return new GenerationRequest(
        systemPrompt: 'extract',
        userParts: [GenerationPart::text('caption'), ...array_fill(0, $images, GenerationPart::image('QkFTRTY0'))],
    );
}

function ollamaUp(string $raw = '{"local":true}'): void
{
    Http::fake([
        '*/api/tags' => Http::response(['models' => []]),
        '*/api/chat' => Http::response(['message' => ['content' => $raw], 'prompt_eval_count' => 10, 'eval_count' => 5]),
    ]);
}

$valid = fn (float $c) => fn (string $raw) => ValidationOutcome::valid(['place' => ['name' => 'X']], $c);
$invalid = fn () => fn (string $raw) => ValidationOutcome::invalid();

it('sends a share to Haiku first and stops there — nobody else is called (excluded cases)', function () use ($valid) {
    ollamaUp();
    $remote = claudeRemote();

    $run = claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(), $valid(0.9));

    expect($run->engine)->toBe(AnalysisEngineEnum::Anthropic)
        ->and($run->status)->toBe(AnalysisStatus::Succeeded)
        ->and($remote->calledWithModels)->toBe([HAIKU])
        ->and(AnalysisRun::count())->toBe(1);

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/chat'));
});

it('escalates an unsure Haiku answer to Sonnet, and stops at Sonnet when it is sure', function () {
    ollamaUp('{"c":0.9}');
    $remote = claudeRemote();
    $remote->rawByModel = [HAIKU => '{"c":0.3}', SONNET => '{"c":0.9}', OPUS => '{"c":0.9}'];

    $run = claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(), byConfidence());

    expect($run->model)->toBe(SONNET)
        ->and($run->status)->toBe(AnalysisStatus::Succeeded)
        ->and($remote->calledWithModels)->toBe([HAIKU, SONNET])
        ->and(AnalysisRun::orderBy('id')->first()->error)->toStartWith('fallback:low_confidence');
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/chat'));
});

it('accepts a Haiku answer exactly at min_confidence (excluded case)', function () {
    $remote = claudeRemote();
    $remote->rawByModel = [HAIKU => '{"c":0.5}'];

    $run = claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(), byConfidence());

    expect($run->model)->toBe(HAIKU)
        ->and($remote->calledWithModels)->toBe([HAIKU]);
});

it('tries the free local engine before Opus', function () {
    ollamaUp('{"c":0.9}');
    $remote = claudeRemote(); // both hosted answers are invalid

    $run = claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(), byConfidence());

    expect($run->engine)->toBe(AnalysisEngineEnum::Local)
        ->and($run->status)->toBe(AnalysisStatus::Succeeded)
        ->and($remote->calledWithModels)->toBe([HAIKU, SONNET]) // never Opus
        ->and(AnalysisRun::orderBy('id')->first()->error)->toStartWith('fallback:invalid_json');
});

it('reaches Opus last, and accepts its answer even when unsure', function () {
    ollamaUp('{"c":0.4}');
    $remote = claudeRemote();
    $remote->rawByModel = [HAIKU => '{"c":0.3}', SONNET => '{"c":0.3}', OPUS => '{"c":0.2}'];

    $run = claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(), byConfidence());

    expect($run->model)->toBe(OPUS)
        ->and($run->status)->toBe(AnalysisStatus::Succeeded)
        ->and((float) $run->overall_confidence)->toBe(0.2)
        ->and($remote->calledWithModels)->toBe([HAIKU, SONNET, OPUS])
        ->and(AnalysisRun::count())->toBe(4) // the local run sits between Sonnet and Opus
        ->and(AnalysisRun::orderBy('id')->get()[2]->engine)->toBe(AnalysisEngineEnum::Local);
});

it('follows a custom chain from config', function () use ($valid) {
    config()->set('ai.anthropic.chain', 'local,claude-sonnet-5-5');
    ollamaUp();
    $remote = claudeRemote();

    $run = claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(), $valid(0.9));

    expect($run->engine)->toBe(AnalysisEngineEnum::Local)
        ->and($remote->calledWithModels)->toBe([]);
});

it('stops spending mid-chain once the daily budget is gone: Sonnet and Opus are skipped', function () {
    config()->set('ai.daily_user_budget', 0.05);
    ollamaUp('{"c":0.9}');
    $remote = claudeRemote(cost: 0.06); // the Haiku attempt alone exhausts it
    $share = Share::factory()->create();

    $run = claudeFirstRouter($remote)->route($share, claudeFirstRequest(), byConfidence());

    expect($run->engine)->toBe(AnalysisEngineEnum::Local)
        ->and($remote->calledWithModels)->toBe([HAIKU])
        ->and(triedModels())->toHaveCount(2) // a budget skip leaves no row
        ->and((new SpendTracker)->todaySpendUsd($share->user_id))->toBe(0.06);
});

it('keeps escalating while the daily budget still has room (excluded case)', function () {
    config()->set('ai.daily_user_budget', 0.50);
    $remote = claudeRemote(cost: 0.06);
    $remote->rawByModel = [SONNET => '{"c":0.9}'];

    $run = claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(), byConfidence());

    expect($run->model)->toBe(SONNET);
});

it('does not start a step whose estimate no longer fits the budget, though some is left', function () {
    ollamaUp(); // invalid locally too, so the chain reaches Opus
    $remote = claudeRemote();
    $share = Share::factory()->create();
    (new SpendTracker)->record($share->user_id, 0.40); // $0.10 left: Haiku and Sonnet fit, Opus (~$0.13) does not

    expect(fn () => claudeFirstRouter($remote)->route($share, claudeFirstRequest(), byConfidence()))
        ->toThrow(QuotaExhausted::class);

    expect($remote->calledWithModels)->toBe([HAIKU, SONNET]);
});

it('reports the per-run cap when it, and nothing else, kept every hosted step from running', function () {
    config()->set('ai.max_cost_per_run', 0.000001);
    Http::fake(fn () => throw new ConnectionException('down'));

    claudeFirstRouter(claudeRemote())->route(Share::factory()->create(), claudeFirstRequest(), byConfidence());
})->throws(CostCapExceeded::class);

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

it('still escalates a low-confidence local answer under local_first (excluded case)', function () use ($valid) {
    config()->set('ai.local_first', true);
    ollamaUp();
    $remote = claudeRemote();

    $run = claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(), $valid(0.3));

    // local was unsure → escalated to Claude, the last step, whose unsure answer
    // is the best on offer (the publish gate parks it for review).
    expect(AnalysisRun::where('engine', 'local')->sole()->error)->toStartWith('fallback:low_confidence')
        ->and($run->engine)->toBe(AnalysisEngineEnum::Anthropic)
        ->and($remote->calledWithModels)->toBe([HAIKU]);
});

it('books the spend of a billed Claude failure (refusal / max_tokens) against the daily budget', function () {
    config()->set('ai.anthropic.chain', 'claude-opus-5-5,local'); // one hosted step, so the calls below are its own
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
    config()->set('ai.anthropic.chain', 'claude-opus-5-5,local'); // one hosted step, so the calls below are its own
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
    config()->set('ai.anthropic.chain', 'claude-opus-5-5,local'); // one hosted step, so the calls below are its own
    config()->set('ai.max_cost_per_run', 0.35);
    config()->set('ai.daily_user_budget', 5.0); // only the per-run cap can refuse the re-send
    $remote = claudeRemote(cost: 0.34); // spent 0.34; any re-send estimate tips it over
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
    config()->set('ai.anthropic.chain', 'claude-opus-5-5,local'); // one hosted step, so the calls below are its own
    config()->set('ai.daily_user_budget', 0.15); // the first call's estimate (~$0.13) fits; with $0.04 spent, a second does not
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

it('lets Opus run a 12-frame share under the default cap', function () {
    Http::fake(fn () => throw new ConnectionException('down'));
    // The committed defaults: requiring the file would read phpunit.xml's env instead.
    $source = (string) file_get_contents(config_path('ai.php'));
    $shipped = function (string $key) use ($source): float {
        expect(preg_match("/env\('{$key}', ([\d.]+)\)/", $source, $m))->toBe(1);

        return (float) $m[1];
    };
    config()->set('ai.max_cost_per_run', $shipped('AI_MAX_COST_PER_RUN'));
    config()->set('ai.daily_user_budget', $shipped('AI_DAILY_USER_BUDGET'));
    $remote = claudeRemote();
    $remote->rawByModel = [OPUS => '{"c":0.9}'];

    $run = claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(12), byConfidence());

    expect($run->model)->toBe(OPUS);
});

it('skips a step over the per-run cap instead of downgrading it, booking the blocked run', function () {
    config()->set('ai.max_cost_per_run', 0.02); // Haiku fits; Sonnet and Opus do not
    ollamaUp('{"c":0.9}');
    $remote = claudeRemote();

    $run = claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(), byConfidence());

    $rows = AnalysisRun::orderBy('id')->get();
    expect($run->engine)->toBe(AnalysisEngineEnum::Local)
        ->and($remote->calledWithModels)->toBe([HAIKU]) // a downgrade would call Haiku twice
        ->and($rows[1]->model)->toBe(SONNET)
        ->and($rows[1]->error)->toStartWith('fallback:cost_cap_exceeded');
});

it('skips a repair re-send that could not finish inside the time budget', function () {
    config()->set('ai.anthropic.chain', 'claude-opus-5-5,local'); // one hosted step, so the calls below are its own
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
    config()->set('ai.anthropic.chain', 'claude-opus-5-5,local'); // one hosted step, so the calls below are its own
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

it('reports a provider outage as such, not as an exhausted budget, so the job retries it', function () {
    Http::fake(fn () => throw new ConnectionException('down'));
    $remote = claudeRemote();
    $remote->failOnCall = array_fill(0, 2, new GenerationFailed('Anthropic returned HTTP 529 (overloaded_error).'));
    $share = Share::factory()->create();
    (new SpendTracker)->record($share->user_id, 0.40); // Haiku and Sonnet fit, Opus does not

    expect(fn () => claudeFirstRouter($remote)->route($share, claudeFirstRequest(), byConfidence()))
        ->toThrow(AllEnginesFailed::class);
    expect($remote->calledWithModels)->toBe([HAIKU, SONNET]);
});

it('books a paid call and closes its run even when validating the answer blows up', function () {
    config()->set('ai.anthropic.chain', 'claude-opus-5-5');
    $share = Share::factory()->create();

    expect(fn () => claudeFirstRouter(claudeRemote(cost: 0.2))->route($share, claudeFirstRequest(), fn () => throw new JsonException('Inf and NaN cannot be JSON encoded')))
        ->toThrow(AllEnginesFailed::class);

    $run = AnalysisRun::sole();
    expect((new SpendTracker)->todaySpendUsd($share->user_id))->toBe(0.2)
        ->and($run->status)->toBe(AnalysisStatus::Failed)
        ->and((float) $run->cost_usd)->toBe(0.2);
});

it('has the first call booked by the time a repair is decided', function () {
    config()->set('ai.anthropic.chain', 'claude-opus-5-5');
    $share = Share::factory()->create();
    $seen = null;

    claudeFirstRouter(claudeRemote(cost: 0.2))->route($share, claudeFirstRequest(), function () use ($share, &$seen) {
        $seen = (new SpendTracker)->todaySpendUsd($share->user_id);

        return ValidationOutcome::valid(['place' => ['name' => 'X']], 0.9);
    });

    expect($seen)->toBe(0.2)
        ->and((new SpendTracker)->todaySpendUsd($share->user_id))->toBe(0.2); // once, not twice
});

it('does not start the hosted fallback of local_first when the remaining budget cannot cover it', function () {
    config()->set('ai.local_first', true);
    config()->set('ai.anthropic.default_model', OPUS);
    ollamaUp(); // invalid locally
    $remote = claudeRemote();
    $share = Share::factory()->create();
    (new SpendTracker)->record($share->user_id, 0.45);

    expect(fn () => claudeFirstRouter($remote)->route($share, claudeFirstRequest(), byConfidence()))
        ->toThrow(QuotaExhausted::class);
    expect($remote->calledWithModels)->toBe([]);
});

it('walks the OpenRouter rollback chain and accepts an unsure local answer as the last step', function () {
    config()->set('ai.remote_driver', 'openrouter');
    config()->set('ai.openrouter.default_model', 'google/gemini-2.0-flash-001');
    ollamaUp('{"c":0.3}');
    $remote = new FakeRemoteEngine; // invalid answer

    $run = claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(), byConfidence());

    expect($remote->calledWithModels)->toBe(['google/gemini-2.0-flash-001'])
        ->and($run->engine)->toBe(AnalysisEngineEnum::Local)
        ->and($run->status)->toBe(AnalysisStatus::Succeeded);
});

it('walks the order an admin saved, not the server configuration, from the next run on', function () use ($valid) {
    ollamaUp();
    $remote = claudeRemote();
    $router = claudeFirstRouter($remote); // one instance, as in a running worker
    $router->route(Share::factory()->create(), claudeFirstRequest(), $valid(0.9));

    saveOrder([SONNET, 'local']);
    $router->route(Share::factory()->create(), claudeFirstRequest(), $valid(0.9));

    saveOrder(null);
    $router->route(Share::factory()->create(), claudeFirstRequest(), $valid(0.9));

    expect($remote->calledWithModels)->toBe([HAIKU, SONNET, HAIKU]);
});

it('never calls a model the admin left out, even when the list ends without an answer', function () use ($invalid) {
    ollamaUp();
    $remote = claudeRemote();
    saveOrder([SONNET]);

    expect(fn () => claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(), $invalid()))
        ->toThrow(AllEnginesFailed::class);

    expect(array_unique($remote->calledWithModels))->toBe([SONNET]);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/chat'));
});

it('parks an over-budget share when the admin left the local model out', function () use ($valid) {
    ollamaUp('{"c":0.9}');
    saveOrder([HAIKU]);
    $remote = claudeRemote();
    $share = Share::factory()->create();
    (new SpendTracker)->record($share->user_id, 0.60);

    expect(fn () => claudeFirstRouter($remote)->route($share, claudeFirstRequest(), $valid(0.9)))
        ->toThrow(QuotaExhausted::class);

    expect($remote->calledWithModels)->toBe([]);
});

it('puts a saved order before AI_LOCAL_FIRST', function () use ($valid) {
    config()->set('ai.local_first', true);
    ollamaUp();
    saveOrder([HAIKU, 'local']);
    $remote = claudeRemote();

    claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(), $valid(0.9));

    expect($remote->calledWithModels)->toBe([HAIKU]);
});

it('closes the run and tries the next model when the provider cannot be reached', function () {
    Http::fake(['*/api/tags' => Http::response(['models' => []])]);
    $remote = claudeRemote('{"c":0.9}');
    $remote->failOnCall[0] = new EngineUnavailable('Anthropic auth rejected (HTTP 401).');

    $run = claudeFirstRouter($remote)->route(Share::factory()->create(), claudeFirstRequest(), byConfidence());

    $failed = AnalysisRun::orderBy('id')->first();
    expect($run->model)->toBe(SONNET)
        ->and($failed->model)->toBe(HAIKU)
        ->and($failed->status)->toBe(AnalysisStatus::Failed)
        ->and($failed->error)->toContain('ollama_unreachable');
});

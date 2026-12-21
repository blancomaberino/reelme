<?php

use App\Enums\AnalysisEngine as AnalysisEngineEnum;
use App\Enums\AnalysisStatus;
use App\Enums\MediaKind;
use App\Enums\ShareStatus;
use App\Jobs\ExtractPlaceData;
use App\Models\AnalysisRun;
use App\Models\MediaAsset;
use App\Models\Share;
use App\Services\AI\CuratedModels;
use App\Services\AI\Exceptions\AllEnginesFailed;
use App\Services\AI\Exceptions\GenerationFailed;
use App\Services\AI\LocalEngine;
use App\Services\AI\ModelRouter;
use App\Services\AI\OllamaClient;
use App\Services\AI\RoutingChain;
use App\Services\AI\SpendTracker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeRemoteEngine;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('ai.local_first', true); // pins the local-first order these cases exercise
    config()->set('ai.remote_driver', 'openrouter');
    config()->set('ai.ollama.url', 'http://ollama.test:11434');
    config()->set('ai.min_confidence', 0.5);
    Storage::fake('local_media');
    Cache::flush();
});

/** The canonical valid payload, optionally overridden via dotted paths. */
function extraction(array $overrides = []): string
{
    $data = json_decode((string) file_get_contents(base_path('tests/Fixtures/extraction/valid.json')), true);
    foreach ($overrides as $path => $value) {
        data_set($data, $path, $value);
    }

    return (string) json_encode($data);
}

/** An Ollama /api/chat body carrying the given assistant content. */
function ollamaChat(string $content): array
{
    return ['message' => ['content' => $content], 'prompt_eval_count' => 10, 'eval_count' => 5];
}

/** Share parked in `fetching` with a caption, transcript, and two keyframes. */
function analyzableShare(): Share
{
    $share = Share::factory()->create(['status' => ShareStatus::Fetching]);

    $post = $share->sourcePost;
    $post->caption = 'Hand-pulled noodles in Chinatown 🍜';
    $post->transcript_json = [
        'language' => 'en',
        'text' => 'they pull the noodles right in front of you',
        'segments' => [
            ['start_ms' => 0, 'end_ms' => 2400, 'text' => 'they pull the noodles'],
            ['start_ms' => 2400, 'end_ms' => 5000, 'text' => 'right in front of you'],
        ],
        'driver' => 'whisper_cpp',
        'empty' => false,
    ];
    $post->save();

    foreach ([0, 1500] as $i => $ms) {
        $path = "media/{$share->id}/frame_{$i}.jpg";
        Storage::disk('local_media')->put($path, "jpeg-bytes-{$i}");
        MediaAsset::create([
            'source_post_id' => $post->id,
            'kind' => MediaKind::Keyframe,
            'storage_path' => $path,
            'disk' => 'local_media',
            'mime' => 'image/jpeg',
            'bytes' => 11,
            'sha256' => hash('sha256', "jpeg-bytes-{$i}"),
            'frame_at_ms' => $ms,
        ]);
    }

    return $share;
}

/** Bind a router whose local engine is faked via Http and whose remote is $remote. */
function bindExtractionRouter(FakeRemoteEngine $remote): void
{
    app()->instance(
        ModelRouter::class,
        new ModelRouter(new LocalEngine(new OllamaClient), $remote, new CuratedModels, app(RoutingChain::class), new SpendTracker),
    );
}

it('routes a clean high-confidence local extraction onward to ResolvePlace', function () {
    Http::fake([
        '*/api/tags' => Http::response(['models' => []]),
        '*/api/chat' => Http::response(ollamaChat(extraction())),
    ]);
    bindExtractionRouter(new FakeRemoteEngine);
    $share = analyzableShare();

    (new ExtractPlaceData($share->id))->handle();

    $share->refresh();
    expect($share->status)->toBe(ShareStatus::Analyzing)
        ->and($share->review_reason)->toBeNull()
        ->and($share->analysis_run_id)->not->toBeNull();

    $run = $share->analysisRun;
    expect($run->engine)->toBe(AnalysisEngineEnum::Local)
        ->and($run->status)->toBe(AnalysisStatus::Succeeded)
        ->and($run->prompt_version)->toBe('extraction.v13')
        ->and((float) $run->overall_confidence)->toBe(0.91)
        ->and($run->result_json['places'][0]['name'])->toBe('Lanzhou Beef Noodle House');
});

it('tolerantly parses output wrapped in markdown fences and prose', function () {
    $wrapped = "Sure! Here is the JSON:\n```json\n".extraction()."\n```\nHope that helps.";
    Http::fake([
        '*/api/tags' => Http::response(['models' => []]),
        '*/api/chat' => Http::response(ollamaChat($wrapped)),
    ]);
    bindExtractionRouter(new FakeRemoteEngine);
    $share = analyzableShare();

    (new ExtractPlaceData($share->id))->handle();

    expect($share->fresh()->status)->toBe(ShareStatus::Analyzing)
        ->and(AnalysisRun::count())->toBe(1);
});

it('repairs invalid output on the first repair attempt within one local run', function () {
    Http::fake([
        '*/api/tags' => Http::response(['models' => []]),
        '*/api/chat' => Http::sequence()
            ->push(ollamaChat('{"place":{"name":"missing everything else"}}')) // schema-invalid
            ->push(ollamaChat(extraction())),                                   // repaired
    ]);
    bindExtractionRouter(new FakeRemoteEngine);
    $share = analyzableShare();

    (new ExtractPlaceData($share->id))->handle();

    // A repair re-send stays inside the same engine attempt → still one run row.
    expect(AnalysisRun::count())->toBe(1);
    $run = AnalysisRun::sole();
    expect($run->engine)->toBe(AnalysisEngineEnum::Local)
        ->and($run->status)->toBe(AnalysisStatus::Succeeded);
    expect($share->fresh()->status)->toBe(ShareStatus::Analyzing);
});

it('falls back to OpenRouter after the local engine fails all repair attempts', function () {
    Http::fake([
        '*/api/tags' => Http::response(['models' => []]),
        '*/api/chat' => Http::response(ollamaChat('{"nope":true}')), // always schema-invalid
    ]);
    bindExtractionRouter(new FakeRemoteEngine(rawText: extraction()));
    $share = analyzableShare();

    (new ExtractPlaceData($share->id))->handle();

    $rows = AnalysisRun::orderBy('id')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->engine)->toBe(AnalysisEngineEnum::Local)
        ->and($rows[0]->status)->toBe(AnalysisStatus::Failed)
        ->and($rows[0]->error)->toStartWith('fallback:invalid_json')
        ->and($rows[0]->prompt_version)->toBe('extraction.v13')
        ->and($rows[1]->engine)->toBe(AnalysisEngineEnum::OpenRouter)
        ->and($rows[1]->status)->toBe(AnalysisStatus::Succeeded);
    expect($share->fresh()->status)->toBe(ShareStatus::Analyzing);
});

it('parks a low-confidence extraction in review', function () {
    Http::fake([
        '*/api/tags' => Http::response(['models' => []]),
        '*/api/chat' => Http::response(ollamaChat(extraction(['confidence.overall' => 0.6]))),
    ]);
    bindExtractionRouter(new FakeRemoteEngine);
    $share = analyzableShare();

    (new ExtractPlaceData($share->id))->handle();

    $share->refresh();
    expect($share->status)->toBe(ShareStatus::Review)
        ->and($share->review_reason)->toBe('low_confidence')
        ->and($share->analysisRun->status)->toBe(AnalysisStatus::Succeeded);
});

it('parks a no-place extraction in review with no_place_extracted', function () {
    Http::fake([
        '*/api/tags' => Http::response(['models' => []]),
        '*/api/chat' => Http::response(ollamaChat(extraction(['places.0.name' => null, 'confidence.overall' => 0.8]))),
    ]);
    bindExtractionRouter(new FakeRemoteEngine);
    $share = analyzableShare();

    (new ExtractPlaceData($share->id))->handle();

    $share->refresh();
    expect($share->status)->toBe(ShareStatus::Review)
        ->and($share->review_reason)->toBe('no_place_extracted');
});

it('fails the share invalid_model_output when both engines dead-end', function () {
    Http::fake([
        '*/api/tags' => Http::response(['models' => []]),
        '*/api/chat' => Http::response(ollamaChat('not even json')),
    ]);
    bindExtractionRouter(new FakeRemoteEngine(rawText: 'also not json'));
    $share = analyzableShare();

    $job = new ExtractPlaceData($share->id);
    try {
        $job->handle();
    } catch (AllEnginesFailed $e) {
        $job->failed($e);
    }

    $share->refresh();
    expect($share->status)->toBe(ShareStatus::Failed)
        ->and($share->failure_reason)->toBe('invalid_model_output');

    $rows = AnalysisRun::orderBy('id')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows->every(fn ($r) => $r->status === AnalysisStatus::Failed))->toBeTrue();
});

it('salvages a low-confidence extraction to review when both engines stay under the floor', function () {
    Http::fake([
        '*/api/tags' => Http::response(['models' => []]),
        '*/api/chat' => Http::response(ollamaChat(extraction(['confidence.overall' => 0.3]))),
    ]);
    bindExtractionRouter(new FakeRemoteEngine(rawText: extraction(['confidence.overall' => 0.3])));
    $share = analyzableShare();

    (new ExtractPlaceData($share->id))->handle();

    $share->refresh();
    // Both answers are schema-valid but under 0.5: the last one is still worth a
    // human's review rather than a hard failure.
    expect($share->status)->toBe(ShareStatus::Review)
        ->and($share->review_reason)->toBe('low_confidence')
        ->and($share->analysis_run_id)->not->toBeNull();

    $rows = AnalysisRun::orderBy('id')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->error)->toStartWith('fallback:low_confidence')
        ->and($share->analysis_run_id)->toBe($rows[1]->id)
        ->and($share->analysisRun->result_json['places'][0]['name'])->toBe('Lanzhou Beef Noodle House');
});

/** The Claude chain with a per-model answer; Ollama answers `$local` (null: it is down). */
function bindClaudeChain(array $rawByModel, ?string $local, float $cost = 0.004): FakeRemoteEngine
{
    config()->set('ai.local_first', false);
    config()->set('ai.remote_driver', 'anthropic');
    $local === null
        ? Http::fake(fn () => throw new ConnectionException('down'))
        : Http::fake([
            '*/api/tags' => Http::response(['models' => []]),
            '*/api/chat' => Http::response(ollamaChat($local)),
        ]);

    $remote = new FakeRemoteEngine(rawText: 'not json', engine: AnalysisEngineEnum::Anthropic, costUsd: $cost);
    $remote->rawByModel = $rawByModel;
    bindExtractionRouter($remote);

    return $remote;
}

it('salvages the surest unsure answer, not the latest one', function () {
    bindClaudeChain([
        'claude-haiku-5-5' => extraction(['confidence.overall' => 0.2]),
        'claude-sonnet-5-5' => extraction(['confidence.overall' => 0.45]),
    ], local: extraction(['confidence.overall' => 0.3])); // Opus answers garbage
    $share = analyzableShare();

    (new ExtractPlaceData($share->id))->handle();

    $share->refresh();
    expect($share->status)->toBe(ShareStatus::Review)
        ->and($share->analysisRun->model)->toBe('claude-sonnet-5-5');
});

it('salvages an unsure answer when the daily budget ends the chain', function () {
    config()->set('ai.daily_user_budget', 0.02); // covers Haiku only
    bindClaudeChain(['claude-haiku-5-5' => extraction(['confidence.overall' => 0.3])], local: null);
    $share = analyzableShare();

    (new ExtractPlaceData($share->id))->handle();

    $share->refresh();
    expect($share->status)->toBe(ShareStatus::Review)
        ->and($share->review_reason)->toBe('low_confidence')
        ->and($share->analysisRun->model)->toBe('claude-haiku-5-5');
});

it('fails on the first pass, without a retry, when the chain was billed and gave nothing usable', function () {
    bindClaudeChain([], local: null);
    $share = analyzableShare();

    (new ExtractPlaceData($share->id))->handle(); // does not throw: the queue would pay for the chain again

    $share->refresh();
    expect($share->status)->toBe(ShareStatus::Failed)
        ->and($share->failure_reason)->toBe('invalid_model_output');
});

it('still retries when no engine could answer and nothing was billed (excluded case)', function () {
    $remote = bindClaudeChain([], local: null);
    $remote->failOnCall = array_fill(0, 3, new GenerationFailed('Anthropic returned HTTP 529 (overloaded_error).'));
    $share = analyzableShare();

    expect(fn () => (new ExtractPlaceData($share->id))->handle())->toThrow(AllEnginesFailed::class);
    expect($share->fresh()->status)->toBe(ShareStatus::Fetching);
});

it('resolves discount issuers on a salvaged (low-confidence) run too', function () {
    $cookie = (string) tempnam(sys_get_temp_dir(), 'igck_');
    file_put_contents($cookie, "# Netscape HTTP Cookie File\n.instagram.com\tTRUE\t/\tTRUE\t2000000000\tsessionid\tSECRET\n");
    config()->set('ingestion.instagram_api', ['enabled' => true, 'cookies_path' => $cookie, 'timeout' => 5]);

    $lowConf = extraction([
        'confidence.overall' => 0.3,
        'places.0.discounts' => [['scheme' => null, 'issuer' => null, 'handle' => 'santander.uy', 'terms' => '20% off', 'percent' => 20]],
    ]);
    Http::fake([
        '*/api/tags' => Http::response(['models' => []]),
        '*/api/chat' => Http::response(ollamaChat($lowConf)),
        'www.instagram.com/api/v1/users/web_profile_info*' => Http::response(
            ['data' => ['user' => ['full_name' => 'Santander Uruguay']]], 200,
        ),
    ]);
    bindExtractionRouter(new FakeRemoteEngine(rawText: $lowConf));

    (new ExtractPlaceData(analyzableShare()->id))->handle();

    // Parked for review (low confidence) but its discount issuer is still resolved.
    $run = AnalysisRun::whereNotNull('result_json')->latest('id')->first();
    expect($run->result_json['places'][0]['discounts'][0]['issuer'])->toBe('Santander Uruguay');
});

it('fails fast (no retry rows) when the per-run cost cap is exceeded', function () {
    config()->set('ai.max_cost_per_run', 0.0); // any priced model now exceeds the cap
    Http::fake(['*/api/tags' => Http::response(['models' => []])]);
    bindExtractionRouter(new FakeRemoteEngine);
    $share = analyzableShare();
    config()->set('ai.local_first', false);
    config()->set('ai.openrouter.chain', 'anthropic/claude-sonnet-4'); // hosted only

    (new ExtractPlaceData($share->id))->handle();

    $share->refresh();
    expect($share->status)->toBe(ShareStatus::Failed)
        ->and($share->failure_reason)->toBe('cost_cap_exceeded')
        ->and(AnalysisRun::where('error', 'like', 'fallback:cost_cap_exceeded%')->count())->toBe(1);
});

it('is idempotent: a re-delivery reuses the succeeded run without a second generation', function () {
    Http::fake([
        '*/api/tags' => Http::response(['models' => []]),
        '*/api/chat' => Http::response(ollamaChat(extraction())),
    ]);
    bindExtractionRouter(new FakeRemoteEngine);
    $share = analyzableShare();

    (new ExtractPlaceData($share->id))->handle();
    expect(AnalysisRun::count())->toBe(1);

    // Re-arm the share to `fetching` (simulating a retry that re-enters) and run again.
    Share::query()->whereKey($share->id)->update(['status' => ShareStatus::Fetching->value]);
    (new ExtractPlaceData($share->id))->handle();

    expect(AnalysisRun::count())->toBe(1) // no new run — the prior success was reused
        ->and($share->fresh()->status)->toBe(ShareStatus::Analyzing);
});

it('no-ops when the share is not in fetching', function () {
    bindExtractionRouter(new FakeRemoteEngine);
    $share = Share::factory()->create(['status' => ShareStatus::Published]);

    (new ExtractPlaceData($share->id))->handle();

    expect(AnalysisRun::count())->toBe(0)
        ->and($share->fresh()->status)->toBe(ShareStatus::Published);
});

it('resolves a card discount issuer name from its @handle (T-079)', function () {
    $cookie = (string) tempnam(sys_get_temp_dir(), 'igck_');
    file_put_contents($cookie, "# Netscape HTTP Cookie File\n.instagram.com\tTRUE\t/\tTRUE\t2000000000\tsessionid\tSECRET\n");
    config()->set('ingestion.instagram_api', ['enabled' => true, 'cookies_path' => $cookie, 'timeout' => 5]);

    Http::fake([
        '*/api/tags' => Http::response(['models' => []]),
        '*/api/chat' => Http::response(ollamaChat(extraction([
            // A discount attributed to the bank ONLY by @handle (no plain-text name).
            'places.0.discounts' => [
                ['scheme' => null, 'issuer' => null, 'handle' => 'santander.uy', 'terms' => '20% off', 'percent' => 20],
            ],
        ]))),
        'www.instagram.com/api/v1/users/web_profile_info*' => Http::response(
            ['data' => ['user' => ['full_name' => 'Santander Uruguay']]], 200,
        ),
    ]);
    bindExtractionRouter(new FakeRemoteEngine);
    $share = analyzableShare();

    (new ExtractPlaceData($share->id))->handle();

    $discount = $share->fresh()->analysisRun->result_json['places'][0]['discounts'][0];
    // The @handle is upgraded to the profile's full_name; handle kept for provenance.
    expect($discount['issuer'])->toBe('Santander Uruguay')
        ->and($discount['handle'])->toBe('santander.uy');
});

it('leaves discount issuer resolution off when disabled', function () {
    config()->set('places.card_discounts.resolve_issuer', false);

    Http::fake([
        '*/api/tags' => Http::response(['models' => []]),
        '*/api/chat' => Http::response(ollamaChat(extraction([
            'places.0.discounts' => [
                ['scheme' => null, 'issuer' => null, 'handle' => 'santander.uy', 'terms' => '20% off', 'percent' => 20],
            ],
        ]))),
    ]);
    bindExtractionRouter(new FakeRemoteEngine);

    (new ExtractPlaceData(analyzableShare()->id))->handle();

    // No profile fetch, issuer stays null — the @handle is the fallback label.
    Http::assertNotSent(fn ($req) => str_contains($req->url(), 'web_profile_info'));
});

/** A share parked in `fetching` that already carries a prior succeeded run. */
function shareWithPriorRun(string $oldName = 'Old Stale Venue'): Share
{
    $share = analyzableShare();
    $run = AnalysisRun::create([
        'share_id' => $share->id,
        'engine' => AnalysisEngineEnum::Local,
        'model' => 'test-model',
        'status' => AnalysisStatus::Succeeded,
        'overall_confidence' => 0.9,
        'result_json' => json_decode(extraction(['places.0.name' => $oldName]), true),
        'started_at' => now(),
        'finished_at' => now(),
    ]);
    $share->analysis_run_id = $run->id;
    $share->save();

    return $share;
}

it('reuses a prior succeeded run without the force flag (no LLM re-spend)', function () {
    $share = shareWithPriorRun();

    // No Http fake: if it tried to hit the LLM the test would fail loudly.
    (new ExtractPlaceData($share->id))->handle();

    expect(AnalysisRun::count())->toBe(1)                        // reused, not re-run
        ->and($share->fresh()->status)->toBe(ShareStatus::Analyzing);
    Http::assertNothingSent();
});

it('re-runs the LLM under the force flag instead of reusing the prior run (T-072)', function () {
    Http::fake([
        '*/api/tags' => Http::response(['models' => []]),
        '*/api/chat' => Http::response(ollamaChat(extraction(['places.0.name' => 'Freshly Re-extracted Venue']))),
    ]);
    bindExtractionRouter(new FakeRemoteEngine);
    $share = shareWithPriorRun('Old Stale Venue');

    (new ExtractPlaceData($share->id, force: true))->handle();

    $share->refresh();
    // A second run was produced and it drives the share — the stale name is gone.
    expect(AnalysisRun::count())->toBe(2)
        ->and($share->status)->toBe(ShareStatus::Analyzing)
        ->and($share->analysisRun->result_json['places'][0]['name'])->toBe('Freshly Re-extracted Venue');
});

it('never salvages the pre-reprocess run when a forced re-analyze dead-ends (T-072)', function () {
    // The forced re-analyze produces only schema-invalid output (no result_json on
    // the fresh runs); salvage must NOT reach back to the prior succeeded run.
    Http::fake([
        '*/api/tags' => Http::response(['models' => []]),
        '*/api/chat' => Http::response(ollamaChat('not even json')),
    ]);
    bindExtractionRouter(new FakeRemoteEngine(rawText: 'also not json'));
    $share = shareWithPriorRun('Old Stale Venue');

    $job = new ExtractPlaceData($share->id, force: true);
    try {
        $job->handle();
    } catch (AllEnginesFailed $e) {
        $job->failed($e);
    }

    $share->refresh();
    // Falls to Failed rather than republishing the stale pin under review.
    expect($share->status)->toBe(ShareStatus::Failed)
        ->and($share->failure_reason)->toBe('invalid_model_output');
});

it('waits before retrying an extraction no engine could answer', function () {
    $remote = bindClaudeChain([], local: null);
    $remote->failOnCall = array_fill(0, 3, new GenerationFailed('Anthropic returned HTTP 529 (overloaded_error).'));
    $share = analyzableShare();
    $this->freezeTime();
    ExtractPlaceData::dispatch($share->id)->onConnection('database');

    $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'analyze', '--once' => true]);

    $job = DB::table('jobs')->sole();
    expect($job->attempts)->toBe(1)
        ->and($job->available_at - now()->getTimestamp())->toBe(30);
});

it('books and closes a paid answer the database could not store', function (string $raw) {
    $remote = bindClaudeChain(array_fill_keys(['claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-opus-5-5'], $raw), local: null, cost: 0.01);
    $share = analyzableShare();

    (new ExtractPlaceData($share->id))->handle();

    $hosted = AnalysisRun::where('engine', 'anthropic')->get();
    expect($share->fresh()->failure_reason)->toBe('invalid_model_output')
        ->and($hosted->pluck('status')->unique()->all())->toBe([AnalysisStatus::Failed])
        ->and((float) $hosted->sum('cost_usd'))->toEqualWithDelta(0.01 * count($remote->calledWithModels), 1e-9)
        ->and((new SpendTracker)->todaySpendUsd($share->user_id))->toEqualWithDelta(0.01 * count($remote->calledWithModels), 1e-9);
})->with([
    'a number past the float range' => [fn () => str_replace('0.91', '1e999', extraction())],
    'an escaped NUL in a string' => [fn () => str_replace('Lanzhou', 'Lan\u0000zhou', extraction())],
    'a raw NUL in unparseable text' => ["not json \0 at all"],
]);

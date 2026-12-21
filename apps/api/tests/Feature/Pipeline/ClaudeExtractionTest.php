<?php

use Anthropic\Client;
use App\Enums\AnalysisEngine;
use App\Enums\AnalysisStatus;
use App\Enums\ShareStatus;
use App\Models\AnalysisRun;
use App\Models\Share;
use App\Models\User;
use App\Services\AI\AnthropicClientFactory;
use App\Services\Geo\FakeGeocoder;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/*
| The default pipeline end to end: a shared reel is extracted by Claude (the
| REAL ModelRouter and ClaudeClient from the container; only the HTTP transport
| under the Anthropic SDK is mocked) and published, with the spend booked on an
| `anthropic` run. And when Claude can't serve it, Ollama still does.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Sanctum::actingAs(User::factory()->create());
    useFakeInstagram();
    Storage::fake('local_media');
    Storage::fake('local_media_originals');
    config()->set('ai.remote_driver', 'anthropic');
    config()->set('ai.local_first', false);
    config()->set('ai.anthropic.api_key', 'sk-ant-test');
    config()->set('ai.ollama.url', 'http://ollama.test:11434');
    Cache::flush();
    Http::preventStrayRequests();
});

/** Answer every Anthropic call from `$responses` (no network). */
function claudeAnswers(Response ...$responses): void
{
    $stack = HandlerStack::create(new MockHandler($responses));

    app()->instance(AnthropicClientFactory::class, new class($stack) extends AnthropicClientFactory
    {
        public function __construct(private readonly HandlerStack $stack) {}

        public function make(?float $timeoutSeconds = null): Client
        {
            return new Client(
                apiKey: 'sk-ant-test',
                requestOptions: ['transporter' => new GuzzleClient(['handler' => $this->stack]), 'maxRetries' => 0],
                openTelemetry: false,
            );
        }
    });
}

function claudeReply(string $text, string $model = 'claude-haiku-5-5'): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
        'id' => 'msg_e2e',
        'type' => 'message',
        'role' => 'assistant',
        'model' => $model,
        'content' => [['type' => 'text', 'text' => $text]],
        'stop_reason' => 'end_turn',
        'stop_sequence' => null,
        'usage' => ['input_tokens' => 20_000, 'output_tokens' => 3_000, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 4_000],
    ]));
}

it('extracts a shared reel with Claude by default and publishes it, booking the spend', function () {
    claudeAnswers(claudeReply(pipelineExtractionJson()));
    // Ollama is up, but the default order must not use it: Haiku goes first.
    Http::fake(['*/api/tags' => Http::response(['models' => []])]);
    bindGeocoder((new FakeGeocoder)->seed('Lanzhou Beef Noodle House', geoResult('ChIJclaude', 51.5117, -0.1300)));

    $this->postJson('/api/v1/shares', ['url' => 'https://www.instagram.com/reel/CLAUDE/'])->assertStatus(202);

    $share = Share::latest('id')->first();
    $runs = AnalysisRun::where('share_id', $share->id)->orderBy('id')->get();

    expect($share->status)->toBe(ShareStatus::Published)
        ->and($runs)->toHaveCount(1)
        ->and($runs[0]->engine)->toBe(AnalysisEngine::Anthropic)
        ->and($runs[0]->status)->toBe(AnalysisStatus::Succeeded)
        ->and($runs[0]->model)->toBe('claude-haiku-5-5')
        ->and($runs[0]->prompt_version)->toBe('extraction.v13')
        ->and($runs[0]->input_tokens)->toBe(24_000)
        // 20k × $0.10 + 4k cached × $0.01 + 3k × $0.50, per Mtok.
        ->and((float) $runs[0]->cost_usd)->toBe(0.00354)
        ->and($share->analysis_run_id)->toBe($runs[0]->id);

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/chat'));
});

function claudeOverloaded(): Response
{
    return new Response(529, ['Content-Type' => 'application/json'], (string) json_encode([
        'type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded'],
    ]));
}

it('falls back to Ollama when Haiku and Sonnet are unavailable, and still publishes', function () {
    claudeAnswers(claudeOverloaded(), claudeOverloaded()); // a third Claude call would find the queue empty
    Http::fake([
        '*/api/tags' => Http::response(['models' => []]),
        '*/api/chat' => Http::response(pipelineOllamaChat(pipelineExtractionJson())),
    ]);
    bindGeocoder((new FakeGeocoder)->seed('Lanzhou Beef Noodle House', geoResult('ChIJlocal', 51.5117, -0.1300)));

    $this->postJson('/api/v1/shares', ['url' => 'https://www.instagram.com/reel/OVERLOAD/'])->assertStatus(202);

    $share = Share::latest('id')->first();
    $runs = AnalysisRun::where('share_id', $share->id)->orderBy('id')->get();

    expect($share->status)->toBe(ShareStatus::Published)
        ->and($runs)->toHaveCount(3)
        ->and($runs->take(2)->pluck('model')->all())->toBe(['claude-haiku-5-5', 'claude-sonnet-5-5'])
        ->and($runs->take(2)->pluck('status')->unique()->all())->toBe([AnalysisStatus::Failed])
        ->and($runs[2]->engine)->toBe(AnalysisEngine::Local)
        ->and($runs[2]->status)->toBe(AnalysisStatus::Succeeded)
        ->and($share->analysis_run_id)->toBe($runs[2]->id);
});

it('publishes the Sonnet answer when Haiku is overloaded', function () {
    claudeAnswers(claudeOverloaded(), claudeReply(pipelineExtractionJson(), 'claude-sonnet-5-5'));
    Http::fake(['*/api/tags' => Http::response(['models' => []])]);
    bindGeocoder((new FakeGeocoder)->seed('Lanzhou Beef Noodle House', geoResult('ChIJsonnet', 51.5117, -0.1300)));

    $this->postJson('/api/v1/shares', ['url' => 'https://www.instagram.com/reel/ESCALATE/'])->assertStatus(202);

    $share = Share::latest('id')->first();
    $run = AnalysisRun::findOrFail($share->analysis_run_id);

    expect($share->status)->toBe(ShareStatus::Published)
        ->and($run->model)->toBe('claude-sonnet-5-5')
        // 20k × $2 + 4k cached × $0.10 + 3k × $10, per Mtok.
        ->and((float) $run->cost_usd)->toBe(0.0704);
});

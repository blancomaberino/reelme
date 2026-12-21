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

function claudeReply(string $text): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
        'id' => 'msg_e2e',
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-opus-5-5',
        'content' => [['type' => 'text', 'text' => $text]],
        'stop_reason' => 'end_turn',
        'stop_sequence' => null,
        'usage' => ['input_tokens' => 20_000, 'output_tokens' => 3_000, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 4_000],
    ]));
}

it('extracts a shared reel with Claude by default and publishes it, booking the spend', function () {
    claudeAnswers(claudeReply(pipelineExtractionJson()));
    // Ollama is up, but auto must not use it: Claude goes first.
    Http::fake(['*/api/tags' => Http::response(['models' => []])]);
    bindGeocoder((new FakeGeocoder)->seed('Lanzhou Beef Noodle House', geoResult('ChIJclaude', 51.5117, -0.1300)));

    $this->postJson('/api/v1/shares', ['url' => 'https://www.instagram.com/reel/CLAUDE/'])->assertStatus(202);

    $share = Share::latest('id')->first();
    $runs = AnalysisRun::where('share_id', $share->id)->orderBy('id')->get();

    expect($share->status)->toBe(ShareStatus::Published)
        ->and($runs)->toHaveCount(1)
        ->and($runs[0]->engine)->toBe(AnalysisEngine::Anthropic)
        ->and($runs[0]->status)->toBe(AnalysisStatus::Succeeded)
        ->and($runs[0]->model)->toBe('claude-opus-5-5')
        ->and($runs[0]->prompt_version)->toBe('extraction.v13')
        ->and($runs[0]->input_tokens)->toBe(24_000)
        // 20k × $4 + 4k cached × $0.40 + 3k × $20, per Mtok.
        ->and((float) $runs[0]->cost_usd)->toBe(0.1416)
        ->and($share->analysis_run_id)->toBe($runs[0]->id);

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/chat'));
});

it('falls back to Ollama when Claude is unavailable, and still publishes', function () {
    claudeAnswers(new Response(529, ['Content-Type' => 'application/json'], (string) json_encode([
        'type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded'],
    ])));
    Http::fake([
        '*/api/tags' => Http::response(['models' => []]),
        '*/api/chat' => Http::response(pipelineOllamaChat(pipelineExtractionJson())),
    ]);
    bindGeocoder((new FakeGeocoder)->seed('Lanzhou Beef Noodle House', geoResult('ChIJlocal', 51.5117, -0.1300)));

    $this->postJson('/api/v1/shares', ['url' => 'https://www.instagram.com/reel/OVERLOAD/'])->assertStatus(202);

    $share = Share::latest('id')->first();
    $runs = AnalysisRun::where('share_id', $share->id)->orderBy('id')->get();

    expect($share->status)->toBe(ShareStatus::Published)
        ->and($runs)->toHaveCount(2)
        ->and($runs[0]->engine)->toBe(AnalysisEngine::Anthropic)
        ->and($runs[0]->status)->toBe(AnalysisStatus::Failed)
        ->and($runs[1]->engine)->toBe(AnalysisEngine::Local)
        ->and($runs[1]->status)->toBe(AnalysisStatus::Succeeded)
        ->and($share->analysis_run_id)->toBe($runs[1]->id);
});

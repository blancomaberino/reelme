<?php

use Anthropic\Client;
use App\Enums\AnalysisEngine as AnalysisEngineEnum;
use App\Services\AI\AnthropicClientFactory;
use App\Services\AI\ClaudeClient;
use App\Services\AI\CuratedModels;
use App\Services\AI\Data\GenerationPart;
use App\Services\AI\Data\GenerationRequest;
use App\Services\AI\Exceptions\EngineUnavailable;
use App\Services\AI\Exceptions\GenerationFailed;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Tests\TestCase;

uses(TestCase::class);

/*
| The Claude engine over the official SDK, with the HTTP transport mocked: no
| network, but the real request the SDK would send (headers + JSON body) is
| captured and asserted, and real Messages API response shapes are parsed.
*/

beforeEach(function () {
    config()->set('ai.remote_driver', 'anthropic');
    config()->set('ai.anthropic.api_key', 'sk-ant-test');
    config()->set('ai.anthropic.workspace_id', null);
    config()->set('ai.anthropic.default_model', 'claude-opus-5-5');
    config()->set('ai.anthropic.effort', 'high');
    config()->set('ai.anthropic.max_tokens', 16000);
    config()->set('ai.anthropic.refusal_fallback', true);
});

/**
 * A ClaudeClient whose SDK client answers from `$responses` and records every
 * request into `$history`.
 *
 * @param  list<Response>  $responses
 * @param  array<int, array<string, mixed>>  $history
 */
function claude(array $responses, array &$history = []): ClaudeClient
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));

    $factory = new class($stack) extends AnthropicClientFactory
    {
        public function __construct(private readonly HandlerStack $stack) {}

        public function make(?float $timeoutSeconds = null): Client
        {
            $GLOBALS['claudeTimeoutAsked'] = $timeoutSeconds;

            return new Client(
                apiKey: (string) config('ai.anthropic.api_key'),
                requestOptions: ['transporter' => new GuzzleClient(['handler' => $this->stack]), 'maxRetries' => 0],
                openTelemetry: false,
            );
        }
    };

    return new ClaudeClient($factory, new CuratedModels);
}

function claudeRequest(): GenerationRequest
{
    return new GenerationRequest(
        systemPrompt: 'extract places',
        userParts: [
            GenerationPart::text('frame 0 @ 00:00'),
            GenerationPart::image('QUJD', 'image/jpeg'),
            GenerationPart::text('CAPTION: hoy en @labarra'),
        ],
        jsonSchema: ['type' => 'object'],
        promptVersion: 'extraction.v13',
    );
}

/** A Messages API response body. */
function claudeMessage(array $overrides = [], array $usage = []): Response
{
    $body = array_replace([
        'id' => 'msg_01',
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-opus-5-5',
        'content' => [
            ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'],
            ['type' => 'text', 'text' => '{"places":[]}'],
        ],
        'stop_reason' => 'end_turn',
        'stop_sequence' => null,
        'usage' => array_replace([
            'input_tokens' => 1000,
            'output_tokens' => 500,
            'cache_creation_input_tokens' => 0,
            'cache_read_input_tokens' => 0,
        ], $usage),
    ], $overrides);

    return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body));
}

function claudeError(int $status, string $type): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode([
        'type' => 'error',
        'error' => ['type' => $type, 'message' => 'nope'],
    ]));
}

/** @param array<int, array<string, mixed>> $history */
function sentBody(array $history, int $i = 0): array
{
    return json_decode((string) $history[$i]['request']->getBody(), true);
}

it('is the anthropic engine and healthy only with an API key', function () {
    expect(claude([])->name())->toBe(AnalysisEngineEnum::Anthropic)
        ->and(claude([])->isHealthy())->toBeTrue();

    config()->set('ai.anthropic.api_key', '');
    expect(claude([])->isHealthy())->toBeFalse();
});

it('sends frames as base64 image blocks in order, a cached system prompt, adaptive thinking and the effort', function () {
    $history = [];
    claude([claudeMessage()], $history)->generate(claudeRequest());

    $body = sentBody($history);

    expect($body['model'])->toBe('claude-opus-5-5')
        ->and($body['max_tokens'])->toBe(16000)
        ->and($body['thinking'])->toBe(['type' => 'adaptive'])
        ->and($body['output_config'])->toBe(['effort' => 'high'])
        ->and($body['system'])->toBe([[
            'type' => 'text',
            'text' => 'extract places',
            'cache_control' => ['type' => 'ephemeral'],
        ]])
        ->and($body['messages'])->toBe([[
            'role' => 'user',
            'content' => [
                ['type' => 'text', 'text' => 'frame 0 @ 00:00'],
                ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => 'QUJD']],
                // no breakpoint on the frames: every video would pay the write
                ['type' => 'text', 'text' => 'CAPTION: hoy en @labarra'],
            ],
        ]])
        // Current models reject sampling parameters, and the extraction schema is
        // too union-heavy for structured outputs: neither may be sent.
        ->and($body)->not->toHaveKey('temperature')
        ->and($body['output_config'])->not->toHaveKey('format');
});

it('opts into the server-side refusal fallback, and can be turned off', function () {
    $history = [];
    claude([claudeMessage()], $history)->generate(claudeRequest());

    expect(sentBody($history)['fallbacks'])->toBe('default')
        ->and($history[0]['request']->getHeaderLine('anthropic-beta'))->toContain('server-side-fallback-2026-07-01');

    config()->set('ai.anthropic.refusal_fallback', false);
    $history = [];
    claude([claudeMessage()], $history)->generate(claudeRequest());

    expect(sentBody($history))->not->toHaveKey('fallbacks')
        ->and($history[0]['request']->getHeaderLine('anthropic-beta'))->not->toContain('server-side-fallback');
});

it('leaves the refusal fallback out for Haiku, which has none (excluded case)', function () {
    $history = [];
    claude([claudeMessage(['model' => 'claude-haiku-5-5'])], $history)->generate(claudeRequest(), 'claude-haiku-5-5');

    expect(sentBody($history))->not->toHaveKey('fallbacks')
        ->and($history[0]['request']->getHeaderLine('anthropic-beta'))->not->toContain('server-side-fallback');
});

it('sends the workspace id header only when one is configured', function () {
    $history = [];
    claude([claudeMessage()], $history)->generate(claudeRequest());
    expect($history[0]['request']->hasHeader('anthropic-workspace-id'))->toBeFalse();

    config()->set('ai.anthropic.workspace_id', 'wrkspc_123');
    $history = [];
    claude([claudeMessage()], $history)->generate(claudeRequest());
    expect($history[0]['request']->getHeaderLine('anthropic-workspace-id'))->toBe('wrkspc_123');
});

it('uses a pinned model over the default', function () {
    $history = [];
    claude([claudeMessage(['model' => 'claude-haiku-5-5'])], $history)->generate(claudeRequest(), 'claude-haiku-5-5');

    expect(sentBody($history)['model'])->toBe('claude-haiku-5-5');
});

it('returns only the text blocks, the served model, all input tokens and the priced cost', function () {
    $result = claude([claudeMessage([], [
        'input_tokens' => 10_000,
        'output_tokens' => 2_000,
        'cache_creation_input_tokens' => 1_000,
        'cache_read_input_tokens' => 4_000,
    ])])->generate(claudeRequest());

    // Opus 5.5: $4 in / $20 out per Mtok; cache write 1.25×, cache read 0.05×.
    $expected = (10_000 * 4 + 1_000 * 4 * 1.25 + 4_000 * 4 * 0.05 + 2_000 * 20) / 1_000_000;

    expect($result->rawText)->toBe('{"places":[]}')
        ->and($result->model)->toBe('claude-opus-5-5')
        ->and($result->inputTokens)->toBe(15_000)
        ->and($result->outputTokens)->toBe(2_000)
        ->and($result->costUsd)->toBe(round($expected, 6));
});

it('prices a run served by an uncurated fallback model at the requested model rate', function () {
    $result = claude([claudeMessage(['model' => 'claude-opus-4-8'], ['input_tokens' => 1_000_000, 'output_tokens' => 0])])
        ->generate(claudeRequest());

    expect($result->model)->toBe('claude-opus-4-8')
        ->and($result->costUsd)->toBe(4.0);
});

it('applies per-call max_tokens, effort and timeout overrides from the request', function () {
    $history = [];
    $request = new GenerationRequest(
        systemPrompt: 'translate',
        userParts: [GenerationPart::text('rooftop')],
        maxTokens: 256,
        effort: 'low',
        timeoutSeconds: 20.0,
    );

    claude([claudeMessage()], $history)->generate($request);

    expect(sentBody($history)['max_tokens'])->toBe(256)
        ->and(sentBody($history)['output_config'])->toBe(['effort' => 'low'])
        ->and($GLOBALS['claudeTimeoutAsked'])->toBe(20.0);

    // excluded: a request without overrides keeps the configured defaults
    $history = [];
    claude([claudeMessage()], $history)->generate(claudeRequest());
    expect(sentBody($history)['max_tokens'])->toBe(16000)
        ->and($GLOBALS['claudeTimeoutAsked'])->toBeNull();
});

it('keeps only the answer after a refusal-fallback marker, dropping the declined partial output', function () {
    $result = claude([claudeMessage(['content' => [
        ['type' => 'text', 'text' => 'partial pre-refusal'],
        ['type' => 'fallback', 'from' => ['model' => 'claude-opus-5-5'], 'to' => ['model' => 'claude-opus-4-8'], 'trigger' => ['type' => 'refusal', 'category' => 'cyber']],
        ['type' => 'text', 'text' => '{"places":[]}'],
    ]])])->generate(claudeRequest());

    expect($result->rawText)->toBe('{"places":[]}');
});

it('prices each billed hop of a refusal fallback at its own model', function () {
    $result = claude([claudeMessage(['model' => 'claude-sonnet-5-5'], [
        'input_tokens' => 2_000_000,
        'output_tokens' => 0,
        'iterations' => [
            ['type' => 'message', 'model' => 'claude-opus-5-5', 'input_tokens' => 1_000_000, 'output_tokens' => 0, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0],
            ['type' => 'fallback_message', 'model' => 'claude-sonnet-5-5', 'input_tokens' => 1_000_000, 'output_tokens' => 0, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0],
        ],
    ])])->generate(claudeRequest());

    // $4 (Opus hop) + $2 (Sonnet hop), not 2M tokens at either single rate
    expect($result->costUsd)->toBe(6.0);
});

it('prices a hop served by an uncurated fallback model at the requested rate, never at zero', function () {
    $result = claude([claudeMessage(['model' => 'claude-opus-4-8'], [
        'input_tokens' => 2_000_000,
        'output_tokens' => 0,
        'iterations' => [
            ['type' => 'message', 'model' => 'claude-opus-5-5', 'input_tokens' => 1_000_000, 'output_tokens' => 0, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0],
            ['type' => 'fallback_message', 'model' => 'claude-opus-4-8', 'input_tokens' => 1_000_000, 'output_tokens' => 0, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0],
        ],
    ])])->generate(claudeRequest());

    expect($result->costUsd)->toBe(8.0); // $4 + $4: a free hop would dodge the daily budget
});

it('carries the billed cost on a failure that happened after billing', function () {
    try {
        claude([claudeMessage(['stop_reason' => 'max_tokens'], ['input_tokens' => 1_000_000, 'output_tokens' => 0])])->generate(claudeRequest());
        $this->fail('expected GenerationFailed');
    } catch (GenerationFailed $e) {
        expect($e->costUsd)->toBe(4.0)
            ->and($e->inputTokens)->toBe(1_000_000)
            ->and($e->outputTokens)->toBe(0);
    }
});

it('fails the generation on any unfinished stop reason', function (string $reason) {
    claude([claudeMessage(['stop_reason' => $reason])])->generate(claudeRequest());
})->with(['pause_turn', 'model_context_window_exceeded'])->throws(GenerationFailed::class, 'before finishing');

it('maps an overloaded API to a failed generation (the router falls back)', function () {
    claude([claudeError(529, 'overloaded_error')])->generate(claudeRequest());
})->throws(GenerationFailed::class, 'HTTP 529');

it('maps a connection failure to the engine being unavailable', function () {
    claude([new ConnectException('timed out', new Request('POST', 'https://api.anthropic.com/v1/messages'))])->generate(claudeRequest());
})->throws(EngineUnavailable::class, 'unreachable');

it('fails the generation on a refusal, naming the category', function () {
    claude([claudeMessage([
        'stop_reason' => 'refusal',
        'stop_details' => ['type' => 'refusal', 'category' => 'cyber', 'explanation' => null],
        'content' => [],
    ])])->generate(claudeRequest());
})->throws(GenerationFailed::class, 'refusal: cyber');

it('fails the generation when the answer was cut off at max_tokens', function () {
    claude([claudeMessage(['stop_reason' => 'max_tokens'])])->generate(claudeRequest());
})->throws(GenerationFailed::class, 'max_tokens');

it('fails the generation when no text block came back', function () {
    claude([claudeMessage(['content' => [['type' => 'thinking', 'thinking' => '', 'signature' => 's']]])])->generate(claudeRequest());
})->throws(GenerationFailed::class, 'no text');

it('treats a rejected key as the engine being unavailable', function (int $status, string $type) {
    claude([claudeError($status, $type)])->generate(claudeRequest());
})->with([
    'unauthorized' => [401, 'authentication_error'],
    'forbidden' => [403, 'permission_error'],
])->throws(EngineUnavailable::class, 'auth rejected');

it('maps any other API error to a failed generation', function () {
    claude([claudeError(400, 'invalid_request_error')])->generate(claudeRequest());
})->throws(GenerationFailed::class, 'HTTP 400');

it('never calls the API without a key', function () {
    config()->set('ai.anthropic.api_key', '');
    $history = [];

    expect(fn () => claude([claudeMessage()], $history)->generate(claudeRequest()))
        ->toThrow(EngineUnavailable::class, 'not configured');
    expect($history)->toBe([]);
});

it('builds the real SDK client with our timeout and no in-SDK retries', function () {
    config()->set('ai.anthropic.timeout', 180);
    config()->set('ai.anthropic.max_retries', 0);
    $factory = new AnthropicClientFactory;

    expect($factory->make()->mergedOptions(null)->timeout)->toBe(180.0)
        ->and($factory->make(20.0)->mergedOptions(null)->timeout)->toBe(20.0)
        ->and($factory->make()->mergedOptions(null)->maxRetries)->toBe(0);
});

it('fails the run, not the job, on a 200 that is not a message', function (array $headers, string $body) {
    claude([new Response(200, $headers, $body)])->generate(claudeRequest());
})->throws(GenerationFailed::class, 'malformed response')->with([
    'an HTML page' => [['content-type' => 'text/html'], '<html>gateway</html>'],
    'an HTML page labelled as JSON' => [['content-type' => 'application/json'], '<html>gateway</html>'],
    'no content type' => [[], 'gateway'],
    'JSON null' => [['content-type' => 'application/json'], 'null'],
    'an empty object' => [['content-type' => 'application/json'], '{}'],
]);

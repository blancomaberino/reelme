<?php

namespace App\Services\AI;

use Anthropic\Beta\Messages\BetaFallbackMessageIterationUsage;
use Anthropic\Beta\Messages\BetaMessage;
use Anthropic\Beta\Messages\BetaMessageIterationUsage;
use Anthropic\Beta\Messages\BetaUsage;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use App\Enums\AnalysisEngine as AnalysisEngineEnum;
use App\Services\AI\Contracts\AnalysisEngine;
use App\Services\AI\Data\GenerationPart;
use App\Services\AI\Data\GenerationRequest;
use App\Services\AI\Data\GenerationResult;
use App\Services\AI\Exceptions\EngineUnavailable;
use App\Services\AI\Exceptions\GenerationFailed;

/**
 * The hosted analysis engine on Claude (Anthropic Messages API, official SDK),
 * bound as the remote engine when `ai.remote_driver` is `anthropic`.
 *
 * - Keyframes go as base64 image blocks, each after its `frame i @ mm:ss` label.
 * - The system prompt is a cached block: it is byte-identical across shares, so
 *   every run after the first pays the cache-read rate for it.
 * - Adaptive thinking at the configured effort; no `temperature` (current
 *   models reject sampling parameters).
 * - No `output_config.format`: the extraction schema has more nullable fields
 *   than structured outputs compile (16 union-typed parameters), so the schema
 *   travels in the prompt and the caller's validator + repair loop enforce it.
 * - The API reports tokens, not dollars: cost is priced from the curated list,
 *   cache writes at 1.25× and cache reads at 0.1× the input price.
 */
class ClaudeClient implements AnalysisEngine
{
    private const REFUSAL_FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    private const CACHE_WRITE_MULTIPLIER = 1.25;

    private const CACHE_READ_MULTIPLIER = 0.1;

    /** Stop reasons that mean the model finished its answer. */
    private const FINISHED = ['end_turn', 'stop_sequence'];

    public function __construct(
        private readonly AnthropicClientFactory $factory,
        private readonly CuratedModels $curated,
    ) {}

    public function name(): AnalysisEngineEnum
    {
        return AnalysisEngineEnum::Anthropic;
    }

    /** Healthy iff an API key is configured — the only precondition to a call. */
    public function isHealthy(): bool
    {
        return $this->apiKey() !== '';
    }

    public function generate(GenerationRequest $request, ?string $model = null): GenerationResult
    {
        $model ??= (string) config('ai.anthropic.default_model');

        if ($this->apiKey() === '') {
            throw new EngineUnavailable('Anthropic API key is not configured.');
        }

        $started = hrtime(true);

        try {
            $message = $this->factory->make($request->timeoutSeconds)->beta->messages->create(
                maxTokens: $request->maxTokens ?? (int) config('ai.anthropic.max_tokens', 10000),
                messages: [['role' => 'user', 'content' => $this->userContent($request)]],
                model: $model,
                fallbacks: $this->refusalFallback() ? 'default' : null,
                outputConfig: ['effort' => $request->effort ?? (string) config('ai.anthropic.effort', 'high')],
                system: [[
                    'type' => 'text',
                    'text' => $request->systemPrompt,
                    'cacheControl' => ['type' => 'ephemeral'],
                ]],
                thinking: ['type' => 'adaptive'],
                betas: $this->refusalFallback() ? [self::REFUSAL_FALLBACK_BETA] : null,
                workspaceID: $this->workspaceId(),
            );
        } catch (AuthenticationException|PermissionDeniedException $e) {
            throw new EngineUnavailable('Anthropic auth rejected (HTTP '.$e->status.').', previous: $e);
        } catch (APIConnectionException $e) {
            throw new EngineUnavailable('Anthropic unreachable: '.$e->getMessage(), previous: $e);
        } catch (APIStatusException $e) {
            throw new GenerationFailed('Anthropic returned HTTP '.$e->status.' ('.($e->getType() ?? 'error').').', previous: $e);
        } catch (APIException $e) {
            throw new GenerationFailed('Anthropic call failed: '.$e->getMessage(), previous: $e);
        }

        $usage = $message->usage;
        $servedModel = $message->model !== '' ? $message->model : $model;
        $inputTokens = $usage->inputTokens + (int) $usage->cacheCreationInputTokens + (int) $usage->cacheReadInputTokens;
        $cost = $this->cost($this->curated->has($servedModel) ? $servedModel : $model, $usage);

        $this->assertUsable($message, $cost, $inputTokens, $usage->outputTokens);

        return new GenerationResult(
            rawText: $this->text($message),
            model: $servedModel,
            inputTokens: $inputTokens,
            outputTokens: $usage->outputTokens,
            costUsd: $cost,
            durationMs: (int) ((hrtime(true) - $started) / 1_000_000),
        );
    }

    /**
     * Only a finished answer is usable: a refusal (after any server-side
     * fallback also declined), a cut-off at max_tokens, an exceeded context or
     * a paused turn would reach the validator as broken JSON. These calls were
     * billed, so the failure carries their cost for the router to book.
     */
    private function assertUsable(BetaMessage $message, float $cost, int $inputTokens, int $outputTokens): void
    {
        $fail = fn (string $why) => new GenerationFailed($why, $cost, $inputTokens, $outputTokens);

        if ($message->stopReason === 'refusal') {
            $category = $message->stopDetails->category ?? 'unspecified';

            throw $fail("Anthropic declined the request (refusal: {$category}).");
        }

        if (! in_array($message->stopReason, self::FINISHED, true)) {
            throw $fail("Anthropic stopped before finishing the answer ({$message->stopReason}).");
        }

        if ($this->text($message) === '') {
            throw $fail('Anthropic returned no text.');
        }
    }

    /**
     * The answer: the text blocks after the last `fallback` block, in order
     * (thinking blocks are skipped). With a server-side refusal fallback, the
     * content can hold the declining model's partial output, a `fallback`
     * marker, then the serving model's answer — only the last part is the answer.
     */
    private function text(BetaMessage $message): string
    {
        $text = '';
        foreach ($message->content as $block) {
            $type = $block->type ?? null;
            if ($type === 'fallback') {
                $text = '';
            } elseif ($type === 'text') {
                $text .= $block->text;
            }
        }

        return trim($text);
    }

    /**
     * Claude content blocks: a text block per text part, a base64 image block
     * per keyframe, in the request's order (labels stay next to their frame).
     * Two cache breakpoints in all (system + last user block), under the API's four.
     *
     * @return list<array<string, mixed>>
     */
    private function userContent(GenerationRequest $request): array
    {
        $blocks = [];
        foreach ($request->userParts as $part) {
            $blocks[] = $part->isImage() ? $this->imageBlock($part) : ['type' => 'text', 'text' => (string) $part->text];
        }

        // A repair re-send repeats every frame and appends one text part: a
        // breakpoint on the last block lets that re-send read the frames from
        // cache (0.1x) instead of paying for them again.
        if ($blocks !== []) {
            $blocks[array_key_last($blocks)]['cacheControl'] = ['type' => 'ephemeral'];
        }

        return $blocks;
    }

    /**
     * @return array<string, mixed>
     */
    private function imageBlock(GenerationPart $part): array
    {
        return [
            'type' => 'image',
            'source' => [
                'type' => 'base64',
                'mediaType' => $part->mime ?? 'image/jpeg',
                'data' => (string) $part->imageBase64,
            ],
        ];
    }

    /**
     * USD for the call, from the curated per-Mtok prices. With a server-side
     * fallback, `usage.iterations` lists every billed hop with the model that
     * served it — each hop is priced at its own model. Unknown model → 0.
     */
    private function cost(string $model, BetaUsage $usage): float
    {
        $hops = array_filter(
            $usage->iterations ?? [],
            fn ($hop) => $hop instanceof BetaMessageIterationUsage || $hop instanceof BetaFallbackMessageIterationUsage,
        );

        if ($hops === []) {
            $usd = $this->price($model, $usage->inputTokens, (int) $usage->cacheCreationInputTokens, (int) $usage->cacheReadInputTokens, $usage->outputTokens);
        } else {
            $usd = 0.0;
            foreach ($hops as $hop) {
                $usd += $this->price($hop->model ?? $model, $hop->inputTokens, $hop->cacheCreationInputTokens, $hop->cacheReadInputTokens, $hop->outputTokens);
            }
        }

        return round($usd / 1_000_000, 6);
    }

    /** Micro-dollars for one hop (tokens × per-Mtok price). */
    private function price(string $model, int $input, int $cacheWrite, int $cacheRead, int $output): float
    {
        $entry = $this->curated->find($model);
        if ($entry === null) {
            return 0.0;
        }

        $in = (float) ($entry['price_prompt_per_mtok'] ?? 0);
        $out = (float) ($entry['price_completion_per_mtok'] ?? 0);

        return $input * $in
            + $cacheWrite * $in * self::CACHE_WRITE_MULTIPLIER
            + $cacheRead * $in * self::CACHE_READ_MULTIPLIER
            + $output * $out;
    }

    private function refusalFallback(): bool
    {
        return (bool) config('ai.anthropic.refusal_fallback', true);
    }

    private function apiKey(): string
    {
        return trim((string) config('ai.anthropic.api_key'));
    }

    private function workspaceId(): ?string
    {
        $id = trim((string) config('ai.anthropic.workspace_id'));

        return $id !== '' ? $id : null;
    }
}

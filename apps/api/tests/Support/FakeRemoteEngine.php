<?php

namespace Tests\Support;

use App\Enums\AnalysisEngine as AnalysisEngineEnum;
use App\Services\AI\Contracts\AnalysisEngine;
use App\Services\AI\Data\GenerationRequest;
use App\Services\AI\Data\GenerationResult;
use App\Services\AI\Exceptions\EngineUnavailable;
use App\Services\AI\Exceptions\GenerationFailed;

/**
 * A controllable stand-in for the (T-020) remote engine so ModelRouter tests can
 * exercise the fallback path.
 */
class FakeRemoteEngine implements AnalysisEngine
{
    /** @var list<string> models it was asked to generate with */
    public array $calledWithModels = [];

    /** @var list<GenerationRequest> every request it was handed */
    public array $requests = [];

    /**
     * Per-call failures, by 0-based call index: a GenerationFailed (a billed
     * refusal/cut-off carries its cost) or an EngineUnavailable (rejected key, no
     * connection) thrown on that call. Missing → success.
     *
     * @var array<int, GenerationFailed|EngineUnavailable>
     */
    public array $failOnCall = [];

    /** @var array<string, string> raw answer per model id; a missing id answers `$rawText` */
    public array $rawByModel = [];

    /** Runs inside every generate() — e.g. to move the clock as a slow call would. */
    public ?\Closure $onGenerate = null;

    public function __construct(
        private readonly ?string $rawText = '{"remote":true}',
        private readonly string $model = 'remote/model',
        private readonly AnalysisEngineEnum $engine = AnalysisEngineEnum::OpenRouter,
        private readonly float $costUsd = 0.004,
    ) {}

    public function name(): AnalysisEngineEnum
    {
        return $this->engine;
    }

    public function isHealthy(): bool
    {
        return $this->rawText !== null;
    }

    public function generate(GenerationRequest $request, ?string $model = null): GenerationResult
    {
        $call = count($this->calledWithModels);
        $this->requests[] = $request;
        if ($this->onGenerate !== null) {
            ($this->onGenerate)();
        }
        $this->calledWithModels[] = $model ?? '(default)';

        if (isset($this->failOnCall[$call])) {
            throw $this->failOnCall[$call];
        }

        if ($this->rawText === null) {
            throw new EngineUnavailable('fake remote is down');
        }

        return new GenerationResult(
            rawText: $this->rawByModel[$model ?? ''] ?? $this->rawText,
            model: $model ?? $this->model,
            inputTokens: 100,
            outputTokens: 40,
            costUsd: $this->costUsd,
            durationMs: 50,
        );
    }
}

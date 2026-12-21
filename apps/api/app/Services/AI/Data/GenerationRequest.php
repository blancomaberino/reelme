<?php

namespace App\Services\AI\Data;

/**
 * An engine-agnostic LLM request. The router hands the same request to the local
 * and remote engines; each maps it onto its own wire format. `jsonSchema` is the
 * contracts extraction schema (structured-output enforcement, 04 §5).
 */
final readonly class GenerationRequest
{
    /**
     * @param  list<GenerationPart>  $userParts
     * @param  array<string, mixed>|null  $jsonSchema
     * @param  string|null  $promptVersion  system-prompt version, recorded on each analysis_runs row
     * @param  int|null  $maxTokens  per-call output ceiling (Claude only); null = the engine's configured default
     * @param  string|null  $effort  per-call reasoning effort (Claude only); null = configured default
     * @param  float|null  $timeoutSeconds  per-call HTTP timeout (hosted engines); null = configured default
     */
    public function __construct(
        public string $systemPrompt,
        public array $userParts,
        public ?array $jsonSchema = null,
        public float $temperature = 0.0,
        public ?string $promptVersion = null,
        public ?int $maxTokens = null,
        public ?string $effort = null,
        public ?float $timeoutSeconds = null,
    ) {}

    /**
     * The same call with more user parts appended (the repair loop's re-send).
     *
     * @param  list<GenerationPart>  $extraParts
     */
    public function withAppendedParts(array $extraParts, float $temperature): self
    {
        return new self(
            $this->systemPrompt,
            [...$this->userParts, ...$extraParts],
            $this->jsonSchema,
            $temperature,
            $this->promptVersion,
            $this->maxTokens,
            $this->effort,
            $this->timeoutSeconds,
        );
    }

    public function hasImages(): bool
    {
        foreach ($this->userParts as $part) {
            if ($part->isImage()) {
                return true;
            }
        }

        return false;
    }
}

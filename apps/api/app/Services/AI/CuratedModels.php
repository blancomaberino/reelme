<?php

namespace App\Services\AI;

use App\Support\CsvList;
use Illuminate\Support\Facades\Log;

/**
 * Read access to the curated allowlist of the active remote driver
 * (`ai.remote_driver`: anthropic or openrouter) in config/ai.php. Centralizes
 * lookups (by id, cheapest, pricing, json-schema support, default model) so the
 * client, the router's cost cap, and the models endpoint agree on one source of
 * truth.
 */
class CuratedModels
{
    public const DRIVERS = ['anthropic', 'openrouter'];

    /** The chain step that means the local (Ollama) engine. */
    public const LOCAL = 'local';

    /** The chain step that means the driver's default model. */
    private const DEFAULT_STEP = 'default';

    private const CACHE_WRITE_MULTIPLIER = 1.25;

    private const CACHE_READ_MULTIPLIER = 0.1; // unless the curated entry says otherwise

    /** The active remote driver; an unknown value falls back to anthropic. */
    public function driver(): string
    {
        $driver = (string) config('ai.remote_driver', 'anthropic');

        return in_array($driver, self::DRIVERS, true) ? $driver : 'anthropic';
    }

    /**
     * The curated models of `$driver` (default: the active one).
     *
     * @return list<array<string, mixed>>
     */
    public function all(?string $driver = null): array
    {
        $driver ??= $this->driver();

        /** @var array<int, array<string, mixed>> $models */
        $models = (array) config("ai.{$driver}.curated_models", []);

        return array_values($models);
    }

    /**
     * The `auto` routing order: curated model ids of the active driver and the
     * literal `local` (the Ollama engine), tried in turn until one is accepted.
     * Claude's default is cheapest first — Haiku, Sonnet, local, then Opus as
     * the last resort. `ai.local_first` (or an empty / all-invalid chain)
     * falls back to ADR-005's order: local, then the default model. An unknown
     * step is dropped with a warning: a typo in the first one would otherwise
     * start every share on a dearer model without a sign.
     *
     * @return list<string>
     */
    public function chain(): array
    {
        if ((bool) config('ai.local_first', false)) {
            return [self::LOCAL, $this->defaultModel()];
        }

        $configured = array_map(
            fn (string $step): string => $step === self::DEFAULT_STEP ? $this->defaultModel() : $step,
            CsvList::parse(config("ai.{$this->driver()}.chain")) ?? [],
        );
        $steps = array_values(array_filter(
            $configured,
            function (string $step): bool {
                $known = $step === self::LOCAL || $this->has($step);
                if (! $known) {
                    Log::warning('ai.chain: unknown step ignored', ['step' => $step, 'driver' => $this->driver()]);
                }

                return $known;
            },
        ));

        return $steps !== [] ? $steps : [self::LOCAL, $this->defaultModel()];
    }

    /** The model a remote run uses when nothing pins one: an uncurated one is unpriced, so the cheapest stands in. */
    public function defaultModel(): string
    {
        $configured = (string) config("ai.{$this->driver()}.default_model");

        if ($this->has($configured)) {
            return $configured;
        }

        Log::warning('ai.default_model: not curated, using the cheapest', ['model' => $configured, 'driver' => $this->driver()]);

        return (string) ($this->cheapest()['id'] ?? $configured);
    }

    /**
     * Whether `$id` is a curated model of a driver that is NOT active — a pin a
     * user stored before the switch (e.g. an OpenRouter id once Claude is the
     * remote engine). The router treats such a pin as `auto` rather than as a
     * local Ollama tag it can never serve.
     */
    public function isRetired(string $id): bool
    {
        if ($this->has($id)) {
            return false;
        }

        foreach (self::DRIVERS as $driver) {
            if ($this->find($id, $driver) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $id, ?string $driver = null): ?array
    {
        foreach ($this->all($driver) as $model) {
            if (($model['id'] ?? null) === $id) {
                return $model;
            }
        }

        return null;
    }

    public function has(string $id): bool
    {
        return $this->find($id) !== null;
    }

    public function supportsJsonSchema(string $id): bool
    {
        return (bool) ($this->find($id)['supports_json_schema'] ?? false);
    }

    /**
     * Cheapest curated model by prompt price (the cost-cap downgrade target).
     *
     * @return array<string, mixed>|null
     */
    public function cheapest(): ?array
    {
        $models = $this->all();
        if ($models === []) {
            return null;
        }

        usort($models, fn (array $a, array $b): int => ($a['price_prompt_per_mtok'] ?? 0) <=> ($b['price_prompt_per_mtok'] ?? 0));

        return $models[0];
    }

    /** Estimate a run's USD cost for a model, before the call, uncached. */
    public function estimateCost(string $id, int $promptTokens, int $completionTokens): float
    {
        return round($this->cost($id, $promptTokens, $completionTokens), 6);
    }

    /**
     * Unrounded USD for token counts at a model's per-Mtok prices: the one price
     * formula, so what the caps estimate and what gets booked can't drift.
     * Unknown model → 0 (cannot cap what we can't price; caller decides).
     */
    public function cost(string $id, int $promptTokens, int $completionTokens, int $cacheWriteTokens = 0, int $cacheReadTokens = 0): float
    {
        $model = $this->find($id);
        if ($model === null) {
            return 0.0;
        }

        $in = (float) ($model['price_prompt_per_mtok'] ?? 0);
        $out = (float) ($model['price_completion_per_mtok'] ?? 0);

        return ($promptTokens * $in
            + $cacheWriteTokens * $in * self::CACHE_WRITE_MULTIPLIER
            + $cacheReadTokens * $in * (float) ($model['cache_read_multiplier'] ?? self::CACHE_READ_MULTIPLIER)
            + $completionTokens * $out) / 1_000_000;
    }
}

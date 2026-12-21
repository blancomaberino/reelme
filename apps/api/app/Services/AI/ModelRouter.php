<?php

namespace App\Services\AI;

use App\Enums\AnalysisEngine as AnalysisEngineEnum;
use App\Enums\AnalysisStatus;
use App\Models\AnalysisRun;
use App\Models\Share;
use App\Services\AI\Contracts\AnalysisEngine;
use App\Services\AI\Data\GenerationRequest;
use App\Services\AI\Data\ValidationOutcome;
use App\Services\AI\Exceptions\AllEnginesFailed;
use App\Services\AI\Exceptions\CostCapExceeded;
use App\Services\AI\Exceptions\EngineUnavailable;
use App\Services\AI\Exceptions\GenerationFailed;
use App\Services\AI\Exceptions\QuotaExhausted;
use Closure;
use Illuminate\Support\Str;
use Throwable;

/**
 * The single entry point for extraction LLM calls (04 §3). `auto` walks the
 * routing chain (CuratedModels::chain(): Haiku → Sonnet → local → Opus by
 * default); `ai.local_first` restores the original local-first order.
 * Every attempt — success or failure — is persisted
 * as an `analysis_runs` row so all spend and outcomes are queryable without a
 * separate ledger. Stateless and queue-safe: the enclosing job owns retries.
 *
 * Guardrails (T-020): a per-run cost cap downgrades a pinned or local-first
 * call to the cheapest curated model (or fails `cost_cap_exceeded`) and skips a
 * chain step that exceeds it, and a per-user daily budget forces local-only
 * once exhausted (parking the share via `QuotaExhausted` when local can't serve).
 */
class ModelRouter
{
    /**
     * Epoch ms by which every model call of the current route() must have
     * returned: a call only starts if its engine's timeout still fits. Reset at
     * the start of each route(), so the singleton carries nothing between shares.
     */
    private float $deadlineMs = 0.0;

    public function __construct(
        private readonly LocalEngine $local,
        private readonly AnalysisEngine $remote,
        private readonly CuratedModels $curated,
        private readonly SpendTracker $spend,
    ) {}

    /**
     * Route a generation request for a share and return the winning (succeeded)
     * run. `$validate` receives each engine's raw output plus a `$resend` callable
     * that re-invokes the *current* engine (original conversation + appended
     * parts) — the caller's repair loop (T-021) uses it; the router only reacts to
     * the final outcome and books any repair spend onto the run.
     *
     * @param  Closure(string, callable): ValidationOutcome  $validate
     *
     * @throws AllEnginesFailed neither engine produced an accepted result
     * @throws CostCapExceeded no hosted model fits the per-run cap
     * @throws QuotaExhausted the daily budget blocked a hosted call and local could not serve
     */
    public function route(
        Share $share,
        GenerationRequest $request,
        Closure $validate,
        ?string $preferredModel = null,
    ): AnalysisRun {
        $this->deadlineMs = now()->getPreciseTimestamp(3) + self::timeBudgetSeconds() * 1000;

        $preference = $preferredModel
            ?? $share->user->preferred_analysis_model
            ?? 'auto';

        // A pin to a model of a remote driver that is no longer active (an
        // OpenRouter id stored before the switch to Claude) is not a local tag:
        // route it as `auto` instead of sending Ollama a model it can't load.
        if ($preference !== 'auto' && $this->curated->isRetired($preference)) {
            $preference = 'auto';
        }

        // A pinned *curated* model routes to the remote engine (04 §3 step 1);
        // a pinned local (Ollama) tag just forces the local model — it still
        // goes through the local-first path.
        $remotePin = ($preference !== 'auto' && $this->curated->has($preference)) ? $preference : null;
        $localModel = ($preference !== 'auto' && $remotePin === null)
            ? $preference
            : $this->local->modelFor($request);

        // Over the daily budget (or a pin the rest of it can't cover): no remote
        // spend is permitted — local-only, else park the share for a
        // post-midnight retry.
        if ($this->overDailyBudget($share)
            || ($remotePin !== null && ! $this->fitsDailyBudget($share, $remotePin, $request))) {
            return $this->localOnlyOrPark($share, $request, $validate, $localModel);
        }

        if ($remotePin !== null) {
            $run = $this->attemptRemote($share, $request, $validate, $remotePin);
            if ($run->status === AnalysisStatus::Succeeded) {
                return $run;
            }

            throw new AllEnginesFailed("Pinned model '{$remotePin}' failed.");
        }

        // A pinned local model, or `auto` under local_first: local, then remote.
        if ($preference !== 'auto' || (bool) config('ai.local_first', false)) {
            $run = $this->attemptLocalOrRecordSkip($share, $request, $validate, $localModel);
            if ($run !== null && $run->status === AnalysisStatus::Succeeded) {
                return $run;
            }

            if (! $this->fitsDailyBudget($share, $this->curated->defaultModel(), $request)) {
                throw new QuotaExhausted("Daily budget can't cover the hosted fallback for user {$share->user_id}.");
            }

            $run = $this->attemptRemote($share, $request, $validate, null);
            if ($run->status === AnalysisStatus::Succeeded) {
                return $run;
            }

            throw new AllEnginesFailed("All engines failed for share {$share->id}.");
        }

        // `auto`: the routing chain, cheapest first (Haiku → Sonnet → local →
        // Opus by default). A step is tried only when the ones before it gave
        // no accepted result; an unsure answer (min_confidence) escalates,
        // except at the last step, where it is the best answer on offer (the
        // job's publish gate still parks it for review). A hosted step is
        // skipped without a call or a row when the engine has no API key or the
        // user's remaining budget can't cover it, and skipped — not downgraded —
        // when it would exceed the per-run cap.
        $steps = $this->curated->chain();
        $last = array_key_last($steps);
        $hostedCalled = $hostedDown = $overCap = $overBudget = false;
        foreach ($steps as $i => $step) {
            $escalate = $i !== $last;

            if ($step === CuratedModels::LOCAL) {
                $run = $this->attemptLocalOrRecordSkip($share, $request, $validate, $localModel, $escalate);
            } elseif (! $this->remote->isHealthy()) {
                continue;
            } elseif (! $this->fitsDailyBudget($share, $step, $request)) {
                $overBudget = true;

                continue;
            } else {
                try {
                    $run = $this->attemptRemote($share, $request, $validate, $step, $escalate, downgrade: false);
                    $hostedCalled = true;
                    $hostedDown = $hostedDown || ($run->status === AnalysisStatus::Failed && (float) $run->cost_usd <= 0);
                } catch (CostCapExceeded) {
                    $overCap = true;

                    continue; // the blocked run is recorded; try the next step
                }
            }

            if ($run !== null && $run->status === AnalysisStatus::Succeeded) {
                return $run;
            }
        }

        // Say why when a limit, not the models, ended the chain: the job parks
        // these instead of retrying a decision that can't change in its backoff.
        // Not when a cheaper step failed unbilled (provider down): that one still
        // fits the budget and can answer on a retry.
        throw match (true) {
            $overBudget && ! $hostedDown => new QuotaExhausted("Daily budget exhausted for user {$share->user_id} before the chain ended."),
            $overCap && ! $hostedCalled => new CostCapExceeded("No hosted model fits the per-run cap (share {$share->id})."),
            default => new AllEnginesFailed("All engines failed for share {$share->id}."),
        };
    }

    /**
     * Local-only path taken when the user is over their daily budget. Returns a
     * succeeded local run, or parks the share (QuotaExhausted) when local is
     * unavailable or could not produce an accepted result.
     *
     * @param  Closure(string, callable): ValidationOutcome  $validate
     */
    private function localOnlyOrPark(Share $share, GenerationRequest $request, Closure $validate, string $localModel): AnalysisRun
    {
        $run = $this->attemptLocalOrRecordSkip($share, $request, $validate, $localModel);
        if ($run !== null && $run->status === AnalysisStatus::Succeeded) {
            return $run;
        }

        throw new QuotaExhausted("Daily budget exhausted for user {$share->user_id}; local unavailable.");
    }

    /**
     * Attempt the local engine when healthy, otherwise record the skipped-local
     * reason and return null so the caller can fall back.
     *
     * @param  Closure(string, callable): ValidationOutcome  $validate
     */
    private function attemptLocalOrRecordSkip(Share $share, GenerationRequest $request, Closure $validate, string $localModel, bool $escalateLowConfidence = true): ?AnalysisRun
    {
        if ($this->local->isHealthy()) {
            return $this->attempt($share, $this->local, $request, $validate, $localModel, $escalateLowConfidence);
        }

        $this->recordSkippedLocal($share, $localModel, $request->promptVersion);

        return null;
    }

    /**
     * Attempt the remote engine with the cost cap applied.
     *
     * @param  Closure(string, callable): ValidationOutcome  $validate
     */
    private function attemptRemote(Share $share, GenerationRequest $request, Closure $validate, ?string $model, bool $escalateLowConfidence = true, bool $downgrade = true): AnalysisRun
    {
        $model = $this->applyCostCap($share, $request, $model ?? $this->curated->defaultModel(), $downgrade);

        return $this->attempt($share, $this->remote, $request, $validate, $model, $escalateLowConfidence);
    }

    /**
     * Enforce the per-run cost cap: keep the model if it is curated, priced, and
     * fits; else downgrade to the cheapest curated model; else record a blocked
     * run and throw. Fails closed on an unknown/unpriced model — never lets an
     * unpriceable id slip past the cap.
     *
     * @throws CostCapExceeded
     */
    private function applyCostCap(Share $share, GenerationRequest $request, string $model, bool $downgrade = true): string
    {
        $max = (float) config('ai.max_cost_per_run', 0.10);

        if ($this->curated->has($model) && $this->estimateCost($model, $request) <= $max) {
            return $model;
        }

        // A chain step is not downgraded: the cheaper models are earlier steps.
        $cheapest = $downgrade ? $this->curated->cheapest() : null;
        if ($cheapest !== null && $this->estimateCost((string) $cheapest['id'], $request) <= $max) {
            return (string) $cheapest['id'];
        }

        $run = $this->startRun($share, $this->remote->name(), $model, $request->promptVersion);
        $this->fail($run, 'cost_cap_exceeded', 'estimated cost exceeds per-run cap');

        throw new CostCapExceeded("Estimated cost of {$model} exceeds the per-run cap (share {$share->id}).");
    }

    private function estimateCost(string $model, GenerationRequest $request): float
    {
        $textChars = mb_strlen($request->systemPrompt);
        $images = 0;
        foreach ($request->userParts as $part) {
            if ($part->isImage()) {
                $images++;
            } else {
                $textChars += mb_strlen((string) $part->text);
            }
        }

        $promptTokens = (int) ceil($textChars / 4) + $images * (int) config('ai.estimated_image_tokens', 1800);

        return $this->curated->estimateCost($model, $promptTokens, (int) config('ai.estimated_completion_tokens', 6000));
    }

    /**
     * Checked before the first call and again before each repair re-send, but
     * spend is booked only after a call returns: shares of one user analysed
     * concurrently can each pass the check. BOUND: the overshoot is at most one
     * run (max_cost_per_run) per concurrent analyze worker — the analyze
     * supervisor's maxProcesses — on top of the daily budget. "One run" is
     * itself approximate: the cap is checked against an estimate, a call may
     * use up to ai.anthropic.max_tokens, and a refusal-fallback hop bills a
     * second model inside the same call.
     */
    private function overDailyBudget(Share $share): bool
    {
        $budget = (float) config('ai.daily_user_budget', 0.50);

        return $this->spend->todaySpendUsd($share->user_id) >= $budget;
    }

    /**
     * Whether today's spend plus this call's estimate stays inside the user's
     * daily budget (every returned call is already booked, see book()). An
     * uncurated model is not priceable and is left to the per-run cap to refuse.
     */
    private function fitsDailyBudget(Share $share, string $model, GenerationRequest $request): bool
    {
        return $this->spend->todaySpendUsd($share->user_id) + $this->estimateCost($model, $request)
            <= (float) config('ai.daily_user_budget', 0.50);
    }

    /**
     * Run one engine attempt end to end and persist its outcome. Returns the
     * (succeeded or failed) run — the router decides whether to fall back based
     * on its status. Never throws generation errors upward; they become failed
     * rows carrying the fallback reason in `error`.
     *
     * @param  Closure(string, callable): ValidationOutcome  $validate
     */
    private function attempt(
        Share $share,
        AnalysisEngine $engine,
        GenerationRequest $request,
        Closure $validate,
        string $model,
        bool $escalateLowConfidence = true,
    ): AnalysisRun {
        $run = $this->startRun($share, $engine->name(), $model, $request->promptVersion);

        if (! $this->callFits($engine)) {
            return $this->fail($run, 'time_budget', 'no time left in this job for another call');
        }

        try {
            $result = $engine->generate($request, $model);
        } catch (EngineUnavailable $e) {
            return $this->fail($run, 'ollama_unreachable', $e->getMessage());
        } catch (GenerationFailed $e) {
            // A hosted call can be billed and still fail (refusal, max_tokens).
            $this->book($share, $run, $e->costUsd, $e->inputTokens, $e->outputTokens);

            return $this->fail($run, 'ollama_error', $e->getMessage());
        }

        $run->model = $result->model;
        $this->book($share, $run, $result->costUsd, $result->inputTokens, $result->outputTokens);

        // Repair re-sends (driven by the caller's validator) re-invoke this same
        // engine; their spend is booked too — failed re-sends included. A paid re-send must also fit what is left of
        // the per-run cap and the user's daily budget, or it is not made.
        $resend = function (array $extraParts, float $temperature) use ($share, $engine, $request, $model, $run): string {
            $next = $request->withAppendedParts($extraParts, $temperature);
            if (! $this->callFits($engine)) {
                throw new GenerationFailed('repair skipped: no time left in this job for another call');
            }
            $this->assertRepairAffordable($share, $engine, $next, $model, (float) $run->cost_usd);

            try {
                $repaired = $engine->generate($next, $model);
            } catch (GenerationFailed $e) {
                $this->book($share, $run, $e->costUsd, $e->inputTokens, $e->outputTokens);

                throw $e;
            }
            $this->book($share, $run, $repaired->costUsd, $repaired->inputTokens, $repaired->outputTokens);

            return $repaired->rawText;
        };

        try {
            $outcome = $validate($result->rawText, $resend);
        } catch (Throwable $e) {
            // Model output is attacker-steerable (a caption) and already paid for:
            // whatever it breaks in the validator closes this run as invalid
            // instead of escaping, which would leave it `running` and re-run the job.
            report($e);
            $outcome = ValidationOutcome::invalid();
        }

        if (! $outcome->valid) {
            // Persist raw invalid output nowhere except truncated in `error`.
            return $this->fail($run, 'invalid_json', Str::limit($result->rawText, 2000));
        }

        $run->result_json = $outcome->data;
        $run->overall_confidence = $outcome->confidence !== null ? (string) $outcome->confidence : null;

        $min = (float) config('ai.min_confidence', 0.5);
        if ($escalateLowConfidence && $outcome->confidence !== null && $outcome->confidence < $min) {
            // Valid output but the model is unsure — escalate. The result_json is
            // schema-valid so it is kept on the failed run for debugging.
            return $this->fail($run, 'low_confidence', null, keepResult: true);
        }

        $run->status = AnalysisStatus::Succeeded;
        $run->finished_at = now();
        $run->save();

        return $run;
    }

    /**
     * Mark a run failed with a fallback reason encoded in `error`
     * (`fallback:{reason}` — the schema has no fallback_reason column, 02 §3.7).
     */
    private function fail(AnalysisRun $run, string $reason, ?string $detail, bool $keepResult = false): AnalysisRun
    {
        if (! $keepResult) {
            $run->result_json = null;
        }

        $error = "fallback:{$reason}";
        if ($detail !== null && $detail !== '') {
            $error .= ' '.$detail;
        }

        $run->status = AnalysisStatus::Failed;
        $run->finished_at = now();
        $run->error = Str::limit($error, 2048, '');
        $run->save();

        return $run;
    }

    /**
     * Record the health-check miss as a failed local run so the
     * `ollama_unreachable` reason is queryable, without issuing a doomed
     * generation call.
     */
    private function recordSkippedLocal(Share $share, string $localModel, ?string $promptVersion): void
    {
        $run = $this->startRun($share, $this->local->name(), $localModel, $promptVersion);

        $this->fail($run, 'ollama_unreachable', 'health check failed');
    }

    /**
     * Seconds the model calls of one route() may take in all — the hosted call,
     * its repairs, the local fallback and its repairs. Callers size their queue
     * timeout from this (ExtractPlaceData::$timeout).
     */
    public static function timeBudgetSeconds(): int
    {
        return (int) config('ai.time_budget_seconds', 840);
    }

    /** Whether one more call on `$engine`, run to its HTTP timeout, ends before the deadline. */
    private function callFits(AnalysisEngine $engine): bool
    {
        $timeout = $engine->name() === AnalysisEngineEnum::Local
            ? (int) config('ai.ollama.timeout', 180)
            : (int) config('ai.'.$this->curated->driver().'.timeout', 180);

        return now()->getPreciseTimestamp(3) + $timeout * 1000 <= $this->deadlineMs;
    }

    /**
     * Refuse a paid repair re-send that would take the run past the per-run cap
     * or the user past the daily budget. `$spentOnRun` is what this run has
     * already been billed; the re-send is estimated like a first call.
     *
     * @throws GenerationFailed the re-send is not affordable (the caller's
     *                          repair loop then ends with the invalid result)
     */
    private function assertRepairAffordable(Share $share, AnalysisEngine $engine, GenerationRequest $next, string $model, float $spentOnRun): void
    {
        if ($engine->name() === AnalysisEngineEnum::Local) {
            return; // the local engine is free
        }

        $estimate = $this->estimateCost($model, $next);

        if ($spentOnRun + $estimate > (float) config('ai.max_cost_per_run', 0.10)) {
            throw new GenerationFailed('repair skipped: it would exceed the per-run cost cap');
        }

        if (! $this->fitsDailyBudget($share, $model, $next)) {
            throw new GenerationFailed('repair skipped: it would exceed the daily budget');
        }
    }

    /**
     * Book one returned call, on the run and against the user's daily budget, at
     * once: nothing that happens to its output afterwards can lose the spend.
     */
    private function book(Share $share, AnalysisRun $run, float $costUsd, ?int $inputTokens, ?int $outputTokens): void
    {
        $this->spend->record($share->user_id, $costUsd); // ignores a free call

        $run->cost_usd = (string) ((float) $run->cost_usd + $costUsd);
        $run->input_tokens = $this->sumTokens($run->input_tokens, $inputTokens);
        $run->output_tokens = $this->sumTokens($run->output_tokens, $outputTokens);
        $run->save();
    }

    /** Null only when neither side is known: an engine that reports no usage stays null, not 0. */
    private function sumTokens(?int $a, ?int $b): ?int
    {
        return $a === null && $b === null ? null : ($a ?? 0) + ($b ?? 0);
    }

    /** Open a `running` run row for one engine attempt. */
    private function startRun(Share $share, AnalysisEngineEnum $engine, string $model, ?string $promptVersion = null): AnalysisRun
    {
        $run = new AnalysisRun([
            'engine' => $engine,
            'model' => $model,
            'status' => AnalysisStatus::Running,
            'started_at' => now(),
        ]);
        $run->prompt_version = $promptVersion;
        $run->share()->associate($share);
        $run->save();

        return $run;
    }
}

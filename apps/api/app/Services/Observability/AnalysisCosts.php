<?php

namespace App\Services\Observability;

use App\Enums\AnalysisEngine;
use App\Services\AI\CuratedModels;
use App\Services\AI\RoutingChain;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * What the analysis pipeline is costing (T-051, NFR-13, 04 §8).
 *
 * Every query here aggregates `analysis_runs` — the source of truth — rather
 * than the Redis spend counter, which is a fast per-request pre-check a flush
 * can lose. Money questions get the durable answer.
 *
 * Results are cached for a minute. An admin dashboard that recomputes a 30-day
 * group-by on every poll is a dashboard that makes the database slower the more
 * closely it is watched.
 */
class AnalysisCosts
{
    private const TTL = 60;

    public function __construct(private readonly RoutingChain $chain) {}

    /**
     * Daily spend per engine, oldest first — the shape a chart wants.
     *
     * @return array{labels: list<string>, series: array<string, list<float>>}
     */
    public function dailyByEngine(int $days = 30): array
    {
        return $this->remember("daily:{$days}", function () use ($days): array {
            // Captured ONCE. Reading the clock again for the label loop below
            // lets the two land on opposite sides of UTC midnight, and the
            // chart then returns $days + 1 labels — one more point than the
            // series arrays it is drawn against.
            $today = Carbon::now('UTC')->startOfDay();
            $since = $today->copy()->subDays($days - 1);

            /** @var Collection<int, object> $rows */
            $rows = DB::table('analysis_runs')
                // AT TIME ZONE 'UTC' explicitly: `date_trunc` on a timestamptz
                // truncates in the SESSION timezone, while the labels below are
                // built from UTC dates. On a managed Postgres with a non-UTC
                // default every bucket shifts, and any row whose shifted date
                // falls before the first label is dropped SILENTLY — spend
                // simply disappears from the chart with no error.
                ->selectRaw("date_trunc('day', finished_at AT TIME ZONE 'UTC') AS day, engine, SUM(cost_usd) AS cost")
                ->whereNotNull('finished_at')
                ->where('finished_at', '>=', $since)
                ->groupBy('day', 'engine')
                ->orderBy('day')
                ->get();

            // Every day in the window gets a point, including the ones with no
            // runs. Skipping empty days makes a gap look like a plateau and
            // hides exactly the outage an operator is looking for.
            $labels = [];
            for ($day = $since->copy(); $day <= $today; $day->addDay()) {
                $labels[] = $day->format('Y-m-d');
            }

            $series = [];
            foreach (AnalysisEngine::cases() as $engine) {
                $series[$engine->value] = array_fill(0, count($labels), 0.0);
            }

            foreach ($rows as $row) {
                $index = array_search(Carbon::parse($row->day)->format('Y-m-d'), $labels, true);

                if ($index !== false && isset($series[$row->engine])) {
                    $series[$row->engine][$index] = round((float) $row->cost, 4);
                }
            }

            return ['labels' => $labels, 'series' => $series];
        });
    }

    /**
     * Cost, volume and quality per model over a window.
     *
     * @return list<array{model: string, engine: string, runs: int, cost_usd: float, avg_confidence: float|null}>
     */
    public function byModel(Carbon $since): array
    {
        return $this->remember('model:'.$this->bucket($since), fn (): array => DB::table('analysis_runs')
            ->selectRaw('model, engine, COUNT(*) AS runs, SUM(cost_usd) AS cost, AVG(overall_confidence) AS confidence')
            ->whereNotNull('finished_at')
            ->where('finished_at', '>=', $since)
            ->groupBy('model', 'engine')
            ->orderByRaw('cost DESC NULLS LAST')
            ->get()
            ->map(fn ($row) => [
                'model' => (string) $row->model,
                'engine' => (string) $row->engine,
                'runs' => (int) $row->runs,
                'cost_usd' => round((float) $row->cost, 4),
                'avg_confidence' => $row->confidence === null ? null : round((float) $row->confidence, 3),
            ])
            ->all());
    }

    /**
     * Who is spending the most, so a runaway account is visible before the bill.
     *
     * @return list<array{user_id: int, username: string|null, cost_usd: float, runs: int}>
     */
    public function topSpenders(Carbon $since, int $limit = 10): array
    {
        return $this->remember("spenders:{$this->bucket($since)}:{$limit}", fn (): array => DB::table('analysis_runs')
            ->join('shares', 'analysis_runs.share_id', '=', 'shares.id')
            ->leftJoin('users', 'shares.user_id', '=', 'users.id')
            ->selectRaw('shares.user_id, users.username, SUM(analysis_runs.cost_usd) AS cost, COUNT(*) AS runs')
            ->whereNotNull('analysis_runs.finished_at')
            ->where('analysis_runs.finished_at', '>=', $since)
            ->groupBy('shares.user_id', 'users.username')
            ->orderByRaw('cost DESC NULLS LAST')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => [
                'user_id' => (int) $row->user_id,
                'username' => $row->username,
                'cost_usd' => round((float) $row->cost, 4),
                'runs' => (int) $row->runs,
            ])
            ->all());
    }

    /**
     * The headline numbers.
     *
     * `fallback_rate` is the share of runs that were not on the first step of the
     * routing order (`first_step`: Haiku by default, local under local_first).
     * 04 §8 treats a sustained rate above 30% as a warning: the first step is
     * failing or unsure, and the cost curve has quietly changed shape while
     * everything still looks like it is working. Only runs started since an admin
     * last changed the order count: the ones before it had another first step, and
     * a rotation must not raise the alarm it answers. A change of the server
     * configuration leaves no date, so after one it reads high until the window
     * has rolled past it.
     *
     * @return array{spend_usd: float, runs: int, first_step: string, fallback_rate: float|null, avg_cost_usd: float|null}
     */
    public function summary(Carbon $since): array
    {
        $change = $this->chain->lastChange();
        $first = $this->chain->stepsAfter($change)[0];
        $orderSince = $change?->created_at->greaterThan($since) ? $change->created_at : null;

        return $this->remember("summary:{$first}:{$change?->id}:".$this->bucket($since), function () use ($since, $first, $orderSince): array {
            // By engine for local (any Ollama tag is the local step), by model
            // for a hosted step: Haiku → Opus stays on one engine.
            [$column, $value] = $first === CuratedModels::LOCAL ? ['engine', AnalysisEngine::Local->value] : ['model', $first];

            // `started_at` is nullable; such a row is dated by its end.
            $counted = 'COALESCE(started_at, finished_at) >= ?';
            $countedSince = $orderSince ?? Carbon::createFromTimestampUTC(0);

            $row = DB::table('analysis_runs')
                ->selectRaw('COUNT(*) AS runs, SUM(cost_usd) AS cost')
                ->selectRaw("COUNT(*) FILTER (WHERE {$counted}) AS on_order", [$countedSince])
                ->selectRaw("COUNT(*) FILTER (WHERE {$counted} AND {$column} <> ?) AS fallback", [$countedSince, $value])
                ->whereNotNull('finished_at')
                ->where('finished_at', '>=', $since)
                ->first();

            $runs = (int) ($row->runs ?? 0);
            $onOrder = (int) ($row->on_order ?? 0);
            $cost = round((float) ($row->cost ?? 0), 4);

            return [
                'spend_usd' => $cost,
                'runs' => $runs,
                'first_step' => $first,
                // Null rather than 0 on an empty window: "0% fallback" and "no
                // runs at all" are very different states, and one of them means
                // the pipeline has stopped.
                'fallback_rate' => $onOrder === 0 ? null : round((int) $row->fallback / $onOrder, 4),
                'avg_cost_usd' => $runs === 0 ? null : round($cost / $runs, 4),
            ];
        });
    }

    /**
     * @param  \Closure(): mixed  $callback
     */
    private function remember(string $key, \Closure $callback): mixed
    {
        return Cache::remember("analysis-costs:{$key}", self::TTL, $callback);
    }

    /**
     * A cache-key fragment for a window, bucketed to the minute.
     *
     * Keying on `$since->timestamp` looked right and cached NOTHING: the window
     * start is `now()->subHours(n)`, so the key changed every second and every
     * lookup was a miss plus a write into an unbounded key space. The widget
     * whose docblock promised caching was the one recomputing a 30-day
     * group-by on every poll.
     */
    private function bucket(Carbon $since): string
    {
        return $since->format('YmdHi');
    }
}

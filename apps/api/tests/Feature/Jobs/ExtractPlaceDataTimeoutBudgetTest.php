<?php

use App\Jobs\ExtractPlaceData;
use App\Services\AI\ModelRouter;

/*
| A worker killed mid-call leaves the run `running` and its spend unbooked, so
| the job's worst case on model calls must fit its own timeout, and the job's
| timeout must fit the supervisor that runs it (and the queue's retry_after).
*/

it('fits every hosted call plus the local fallback inside the job timeout', function () {
    $job = new ExtractPlaceData(1);

    expect(ModelRouter::timeBudgetSeconds())->toBeLessThan($job->timeout)
        ->and($job->timeout)->toBeLessThanOrEqual((int) config('horizon.defaults.supervisor-analyze.timeout'))
        ->and($job->timeout)->toBeLessThan((int) config('queue.connections.redis.retry_after'));
});

it('follows the router time budget, so a raised budget trips the guard', function () {
    config()->set('ai.time_budget_seconds', 1200);

    expect(ModelRouter::timeBudgetSeconds())->toBe(1200)
        ->and(ModelRouter::timeBudgetSeconds())->toBeGreaterThan((new ExtractPlaceData(1))->timeout);
});

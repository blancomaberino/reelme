<?php

use App\Jobs\ExtractPlaceData;

/*
| A worker killed mid-call leaves the run `running` and its spend unbooked, so
| the job's worst case on model calls must fit its own timeout, and the job's
| timeout must fit the supervisor that runs it (and the queue's retry_after).
*/

it('fits every hosted call plus the local fallback inside the job timeout', function () {
    $job = new ExtractPlaceData(1);

    expect(ExtractPlaceData::worstCaseModelSeconds())->toBeLessThan($job->timeout)
        ->and($job->timeout)->toBeLessThanOrEqual((int) config('horizon.defaults.supervisor-analyze.timeout'))
        ->and($job->timeout)->toBeLessThan((int) config('queue.connections.redis.retry_after'));
});

it('grows with the hosted timeout and its retries, so a raised timeout trips the guard', function () {
    $base = ExtractPlaceData::worstCaseModelSeconds();

    config()->set('ai.anthropic.max_retries', 2);
    config()->set('ai.anthropic.timeout', 300);

    expect(ExtractPlaceData::worstCaseModelSeconds())->toBeGreaterThan($base)
        ->and(ExtractPlaceData::worstCaseModelSeconds())->toBeGreaterThan((new ExtractPlaceData(1))->timeout);
});

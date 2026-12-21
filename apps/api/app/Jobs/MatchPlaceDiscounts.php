<?php

namespace App\Jobs;

use App\Repositories\Contracts\CardDiscountRepository;
use App\Services\Places\Discounts\CardDiscountMatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Gives one place the card discounts that are its own, when it is created and
 * when its name or area changes. It replaces what the place had, so running it
 * twice is harmless.
 *
 * Unique until it STARTS, not until it ends: a rename that lands while it runs
 * has to queue another run, or the place keeps the discounts of its old name.
 */
class MatchPlaceDiscounts implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    /** A lost worker must not hold the place's lock for good. */
    public int $uniqueFor = 300;

    public function __construct(public readonly int $placeId)
    {
        $this->onQueue('default');
        // Places are created inside the publish transaction; a worker that ran
        // before the commit would find nothing.
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return (string) $this->placeId;
    }

    /** @return list<string> */
    public function tags(): array
    {
        return ["place:{$this->placeId}", 'stage:discounts'];
    }

    public function handle(CardDiscountRepository $discounts, CardDiscountMatcher $matcher): void
    {
        $discounts->reassign($this->placeId, $matcher->match(...));
    }
}

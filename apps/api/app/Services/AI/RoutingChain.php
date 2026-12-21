<?php

namespace App\Services\AI;

use App\Models\AiModelChain;
use App\Models\User;
use App\Repositories\AiModelChainRepository;

/**
 * The order in force for `ModelRouter`: the one an admin saved on
 * /admin/ai-models for the active driver, else the server configuration
 * (CuratedModels::chain()). Read on every call, never cached: a rotation has to
 * reach the next share without restarting the queue workers.
 */
class RoutingChain
{
    public function __construct(
        private readonly CuratedModels $curated,
        private readonly AiModelChainRepository $chains,
    ) {}

    /**
     * @return non-empty-list<string>
     */
    public function steps(): array
    {
        return $this->stepsAfter($this->lastChange());
    }

    /**
     * The order a change leaves in force. Never empty: a saved step that is no
     * longer curated is dropped (and logged), and with none left the server
     * configuration takes over.
     *
     * @return non-empty-list<string>
     */
    public function stepsAfter(?AiModelChain $change): array
    {
        $saved = $this->curated->known($change->steps ?? []);

        return $saved !== [] ? $saved : $this->curated->chain();
    }

    /** The last change an admin made for the active driver, a return to the default included. */
    public function lastChange(): ?AiModelChain
    {
        return $this->chains->current($this->curated->driver());
    }

    /** @param  non-empty-list<string>  $steps */
    public function save(array $steps, User $by): void
    {
        $this->chains->record($this->curated->driver(), $steps, $by);
    }

    /** Back to the server configuration, whatever it says from now on. */
    public function restoreServerOrder(User $by): void
    {
        $this->chains->record($this->curated->driver(), null, $by);
    }
}

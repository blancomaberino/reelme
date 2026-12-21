<?php

namespace App\Repositories;

use App\Models\AiModelChain;
use App\Models\User;

interface AiModelChainRepository
{
    /** The latest change made for a remote driver, or null if there was none. */
    public function current(string $driver): ?AiModelChain;

    /**
     * Put a new order in force; null steps return to the server configuration.
     *
     * @param  list<string>|null  $steps
     */
    public function record(string $driver, ?array $steps, User $setBy): AiModelChain;
}

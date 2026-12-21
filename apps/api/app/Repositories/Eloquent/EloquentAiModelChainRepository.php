<?php

namespace App\Repositories\Eloquent;

use App\Models\AiModelChain;
use App\Models\User;
use App\Repositories\AiModelChainRepository;

class EloquentAiModelChainRepository implements AiModelChainRepository
{
    public function current(string $driver): ?AiModelChain
    {
        return AiModelChain::query()->where('driver', $driver)->latest('id')->first();
    }

    public function record(string $driver, ?array $steps, User $setBy): AiModelChain
    {
        return AiModelChain::query()->create([
            'driver' => $driver,
            'steps' => $steps,
            'set_by_user_id' => $setBy->id,
        ]);
    }
}

<?php

namespace App\Providers;

use App\Repositories\AiModelChainRepository;
use App\Repositories\Eloquent\EloquentAiModelChainRepository;
use App\Services\AI\AnthropicClientFactory;
use App\Services\AI\ClaudeClient;
use App\Services\AI\Contracts\AnalysisEngine;
use App\Services\AI\CuratedModels;
use App\Services\AI\LocalEngine;
use App\Services\AI\ModelRouter;
use App\Services\AI\OllamaClient;
use App\Services\AI\OpenRouterClient;
use App\Services\AI\RoutingChain;
use App\Services\AI\SpendTracker;
use Illuminate\Support\ServiceProvider;

class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(OllamaClient::class);
        $this->app->singleton(LocalEngine::class);
        $this->app->singleton(CuratedModels::class);
        $this->app->singleton(SpendTracker::class);
        $this->app->bind(AiModelChainRepository::class, EloquentAiModelChainRepository::class);
        $this->app->singleton(AnthropicClientFactory::class);

        // The remote engine seam: Claude by default, OpenRouter (T-020) when
        // `ai.remote_driver` says so — both behind the same AnalysisEngine
        // contract, so the switch needs no ModelRouter change. Resolved lazily:
        // the driver is read when the engine is first needed, not at boot.
        $this->app->singleton(AnalysisEngine::class, fn ($app) => $app->make(
            $app->make(CuratedModels::class)->driver() === 'openrouter' ? OpenRouterClient::class : ClaudeClient::class,
        ));

        $this->app->singleton(ModelRouter::class, fn ($app) => new ModelRouter(
            local: $app->make(LocalEngine::class),
            remote: $app->make(AnalysisEngine::class),
            curated: $app->make(CuratedModels::class),
            chain: $app->make(RoutingChain::class),
            spend: $app->make(SpendTracker::class),
        ));
    }
}

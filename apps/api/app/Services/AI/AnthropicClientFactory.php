<?php

namespace App\Services\AI;

use Anthropic\Client;

/**
 * Builds the official Anthropic SDK client from config/ai.php. A seam of its
 * own so tests can hand the engine a client over a mocked HTTP transport — the
 * SDK talks to Guzzle directly, which Laravel's Http::fake() never sees.
 */
class AnthropicClientFactory
{
    /**
     * @param  float|null  $timeoutSeconds  per-call override (a one-word tag
     *                                      translation must not inherit the
     *                                      extraction timeout)
     */
    public function make(?float $timeoutSeconds = null): Client
    {
        $baseUrl = trim((string) config('ai.anthropic.base_url'));

        return new Client(
            apiKey: (string) config('ai.anthropic.api_key'),
            baseUrl: $baseUrl !== '' ? $baseUrl : null,
            requestOptions: [
                'timeout' => $timeoutSeconds ?? (float) config('ai.anthropic.timeout', 180),
                // Every in-SDK retry multiplies the worst-case call time, and the
                // queue job (tries + backoff) already retries the whole step —
                // so the default is 0: timeout × calls must fit the job timeout.
                'maxRetries' => (int) config('ai.anthropic.max_retries', 0),
            ],
            openTelemetry: false,
        );
    }
}

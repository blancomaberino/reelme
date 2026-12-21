<?php

namespace App\Services\AI\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The engine was reachable but the generation itself failed — non-2xx response,
 * request timeout, or an unparseable envelope. Triggers fallback to the next
 * engine (04 §3, reason `ollama_error` for the local engine).
 *
 * A hosted call can fail AFTER it was billed (a refusal, a cut-off at
 * max_tokens): the engine then attaches what it spent, so the router books it
 * against the user's daily budget instead of recording a free failure.
 */
class GenerationFailed extends RuntimeException
{
    public function __construct(
        string $message = '',
        public readonly float $costUsd = 0.0,
        public readonly ?int $inputTokens = null,
        public readonly ?int $outputTokens = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}

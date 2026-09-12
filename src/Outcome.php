<?php

declare(strict_types=1);

namespace Ecomdev\WebhookIdempotency;

/**
 * Result of a guarded webhook call.
 *
 * Both outcomes are answered to the provider with 200. The difference matters
 * for logging and metrics, not for the HTTP status: replying with an error to
 * a repeat delivery only makes the provider retry harder and eventually flag
 * the payment as problematic.
 */
final class Outcome
{
    private function __construct(
        public readonly ?string $response,
        public readonly bool $isReplay,
        public readonly int $attempts,
    ) {
    }

    public static function processed(?string $response, int $attempts): self
    {
        return new self($response, false, $attempts);
    }

    public static function replayed(?string $response, int $attempts): self
    {
        return new self($response, true, $attempts);
    }

    /** True when the handler actually ran during this call. */
    public function didRun(): bool
    {
        return !$this->isReplay;
    }
}

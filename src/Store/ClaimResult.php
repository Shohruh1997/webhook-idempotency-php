<?php

declare(strict_types=1);

namespace Ecomdev\WebhookIdempotency\Store;

use Ecomdev\WebhookIdempotency\Receipt;

/**
 * Outcome of trying to take ownership of a delivery.
 *
 * Either this call inserted the row (and owns the work), or a row was already
 * there — and then the existing receipt says what to do with it.
 */
final class ClaimResult
{
    private function __construct(
        public readonly bool $granted,
        public readonly ?Receipt $existing,
    ) {
    }

    public static function granted(): self
    {
        return new self(true, null);
    }

    public static function taken(Receipt $existing): self
    {
        return new self(false, $existing);
    }
}

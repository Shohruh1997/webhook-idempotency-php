<?php

declare(strict_types=1);

namespace Ecomdev\WebhookIdempotency;

use DateTimeImmutable;

/**
 * What the storage layer knows about one webhook delivery.
 */
final class Receipt
{
    public function __construct(
        public readonly RequestKey $key,
        public readonly ReceiptStatus $status,
        public readonly ?string $response,
        public readonly int $attempts,
        public readonly DateTimeImmutable $claimedAt,
        public readonly ?DateTimeImmutable $finishedAt = null,
        public readonly ?string $error = null,
    ) {
    }

    /**
     * A claim is stale when the worker that took it never reported back —
     * the process was killed, the container was replaced, the deploy cut it off.
     * Without this, one crash would block that delivery forever.
     */
    public function isStale(DateTimeImmutable $now, int $staleAfterSeconds): bool
    {
        if ($this->status !== ReceiptStatus::Processing) {
            return false;
        }

        return ($now->getTimestamp() - $this->claimedAt->getTimestamp()) >= $staleAfterSeconds;
    }
}

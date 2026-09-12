<?php

declare(strict_types=1);

namespace Ecomdev\WebhookIdempotency\Store;

use DateTimeImmutable;
use Ecomdev\WebhookIdempotency\Receipt;
use Ecomdev\WebhookIdempotency\RequestKey;

interface ReceiptStore
{
    /**
     * Try to become the owner of this delivery.
     *
     * The implementation must rely on a unique constraint, not on
     * "SELECT, then INSERT if missing": two deliveries arriving at the same
     * millisecond both pass that check and both start working.
     */
    public function claim(RequestKey $key, DateTimeImmutable $now): ClaimResult;

    /**
     * Take over a claim whose owner never reported back, or retry a failed one.
     * Returns false when someone else got there first.
     */
    public function reclaim(RequestKey $key, DateTimeImmutable $now, int $expectedAttempts): bool;

    /** Record success and keep the response for replaying to repeat deliveries. */
    public function complete(RequestKey $key, ?string $response, DateTimeImmutable $now): void;

    /** Record failure so the next delivery of the same event may try again. */
    public function fail(RequestKey $key, string $error, DateTimeImmutable $now): void;

    public function find(RequestKey $key): ?Receipt;

    /** Housekeeping: drop finished receipts older than the retention window. */
    public function purgeCompletedBefore(DateTimeImmutable $threshold): int;
}

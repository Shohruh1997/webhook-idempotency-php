<?php

declare(strict_types=1);

namespace Ecomdev\WebhookIdempotency\Store;

use DateTimeImmutable;
use Ecomdev\WebhookIdempotency\Receipt;
use Ecomdev\WebhookIdempotency\ReceiptStatus;
use Ecomdev\WebhookIdempotency\RequestKey;

/**
 * For tests and for a single-process worker. Not for a web app behind
 * php-fpm: every request gets its own empty array, so nothing is ever
 * recognised as a repeat.
 */
final class InMemoryStore implements ReceiptStore
{
    /** @var array<string, Receipt> */
    private array $receipts = [];

    public function claim(RequestKey $key, DateTimeImmutable $now): ClaimResult
    {
        $id = (string) $key;

        if (isset($this->receipts[$id])) {
            return ClaimResult::taken($this->receipts[$id]);
        }

        $this->receipts[$id] = new Receipt($key, ReceiptStatus::Processing, null, 1, $now);

        return ClaimResult::granted();
    }

    public function reclaim(RequestKey $key, DateTimeImmutable $now, int $expectedAttempts): bool
    {
        $id = (string) $key;
        $current = $this->receipts[$id] ?? null;

        if ($current === null || $current->attempts !== $expectedAttempts) {
            return false;
        }

        $this->receipts[$id] = new Receipt(
            $key,
            ReceiptStatus::Processing,
            null,
            $current->attempts + 1,
            $now
        );

        return true;
    }

    public function complete(RequestKey $key, ?string $response, DateTimeImmutable $now): void
    {
        $id = (string) $key;
        $current = $this->receipts[$id] ?? null;

        $this->receipts[$id] = new Receipt(
            $key,
            ReceiptStatus::Completed,
            $response,
            $current?->attempts ?? 1,
            $current?->claimedAt ?? $now,
            $now
        );
    }

    public function fail(RequestKey $key, string $error, DateTimeImmutable $now): void
    {
        $id = (string) $key;
        $current = $this->receipts[$id] ?? null;

        $this->receipts[$id] = new Receipt(
            $key,
            ReceiptStatus::Failed,
            null,
            $current?->attempts ?? 1,
            $current?->claimedAt ?? $now,
            $now,
            $error
        );
    }

    public function find(RequestKey $key): ?Receipt
    {
        return $this->receipts[(string) $key] ?? null;
    }

    public function purgeCompletedBefore(DateTimeImmutable $threshold): int
    {
        $removed = 0;

        foreach ($this->receipts as $id => $receipt) {
            if ($receipt->status !== ReceiptStatus::Completed) {
                continue;
            }

            if ($receipt->finishedAt !== null && $receipt->finishedAt < $threshold) {
                unset($this->receipts[$id]);
                $removed++;
            }
        }

        return $removed;
    }
}

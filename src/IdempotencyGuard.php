<?php

declare(strict_types=1);

namespace Ecomdev\WebhookIdempotency;

use Ecomdev\WebhookIdempotency\Exception\RequestInProgress;
use Ecomdev\WebhookIdempotency\Store\ReceiptStore;
use Throwable;

/**
 * Runs a webhook handler at most once per delivery.
 *
 * The provider decides how many times to deliver an event; you decide how many
 * times it changes your data. Those are two different numbers, and this class
 * is what keeps them apart.
 */
final class IdempotencyGuard
{
    /**
     * @param int $staleAfterSeconds How long a claim may stay unreported before
     *     another worker may take it over. Set it above the slowest realistic
     *     handler run, not above the average one: too low and two workers do the
     *     same job, too high and a crashed delivery waits that long for a retry.
     */
    public function __construct(
        private ReceiptStore $store,
        private Clock $clock = new SystemClock(),
        private int $staleAfterSeconds = 300,
    ) {
    }

    /**
     * @param callable():(string|null) $handler The work to do exactly once. Its
     *     return value is stored and replayed verbatim to repeat deliveries, so
     *     return the response body the provider expects — or null if the body
     *     does not depend on the event.
     *
     * @throws RequestInProgress When another worker holds this delivery.
     * @throws Throwable Whatever the handler threw, after marking the receipt
     *     failed — the caller answers 5xx and the provider comes back.
     */
    public function run(RequestKey $key, callable $handler): Outcome
    {
        $now = $this->clock->now();
        $claim = $this->store->claim($key, $now);

        if ($claim->granted) {
            return $this->execute($key, $handler, 1);
        }

        $existing = $claim->existing;

        // Never null when the claim was refused, but the store is an interface
        // and a third-party implementation could get this wrong.
        if ($existing === null) {
            throw new RequestInProgress($key);
        }

        if ($existing->status === ReceiptStatus::Completed) {
            return Outcome::replayed($existing->response, $existing->attempts);
        }

        $isRetryable = $existing->status === ReceiptStatus::Failed
            || $existing->isStale($now, $this->staleAfterSeconds);

        if (!$isRetryable) {
            throw new RequestInProgress($key);
        }

        if (!$this->store->reclaim($key, $now, $existing->attempts)) {
            // Someone else took it over between the read and the update.
            throw new RequestInProgress($key);
        }

        return $this->execute($key, $handler, $existing->attempts + 1);
    }

    /**
     * Whether this delivery has already been handled, without touching it.
     * Useful for dashboards and for deciding what to log; not a substitute for
     * run(), because between the check and the work another worker can start.
     */
    public function alreadyHandled(RequestKey $key): bool
    {
        return $this->store->find($key)?->status === ReceiptStatus::Completed;
    }

    /**
     * Drop completed receipts older than the retention window.
     *
     * Keep the window longer than the provider's own retry schedule: delete a
     * receipt while the provider may still resend that event, and the resend
     * looks brand new. A day is short; a month is a safe default for payments.
     */
    public function purge(int $retentionDays = 30): int
    {
        $threshold = $this->clock->now()->modify(sprintf('-%d days', max(1, $retentionDays)));

        return $this->store->purgeCompletedBefore($threshold);
    }

    /**
     * @param callable():(string|null) $handler
     */
    private function execute(RequestKey $key, callable $handler, int $attempts): Outcome
    {
        try {
            $response = $handler();
        } catch (Throwable $failure) {
            $this->store->fail($key, $failure->getMessage(), $this->clock->now());

            throw $failure;
        }

        $this->store->complete($key, $response, $this->clock->now());

        return Outcome::processed($response, $attempts);
    }
}

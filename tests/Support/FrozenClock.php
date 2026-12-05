<?php

declare(strict_types=1);

namespace Ecomdev\WebhookIdempotency\Tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use Ecomdev\WebhookIdempotency\Clock;

final class FrozenClock implements Clock
{
    private DateTimeImmutable $now;

    public function __construct(string $at = '2026-09-12 10:00:00')
    {
        $this->now = new DateTimeImmutable($at, new DateTimeZone('UTC'));
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(string $interval): void
    {
        $this->now = $this->now->modify($interval);
    }
}

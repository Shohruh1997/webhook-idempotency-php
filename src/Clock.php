<?php

declare(strict_types=1);

namespace Ecomdev\WebhookIdempotency;

use DateTimeImmutable;

/**
 * Kept as a local interface on purpose: pulling in psr/clock would add a
 * dependency to a library whose whole point is that it has none.
 * A PSR-20 clock satisfies this signature and can be adapted in one line.
 */
interface Clock
{
    public function now(): DateTimeImmutable;
}

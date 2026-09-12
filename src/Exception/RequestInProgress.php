<?php

declare(strict_types=1);

namespace Ecomdev\WebhookIdempotency\Exception;

use Ecomdev\WebhookIdempotency\RequestKey;
use RuntimeException;

/**
 * Another worker is holding this delivery right now.
 *
 * Do not answer 200: nothing has been written yet, and a 200 would tell the
 * provider the event is handled. Answer 409 or 503 and let it come back.
 */
final class RequestInProgress extends RuntimeException implements IdempotencyException
{
    public function __construct(public readonly RequestKey $key)
    {
        parent::__construct(sprintf(
            'Webhook %s is already being processed by another worker.',
            (string) $key
        ));
    }
}

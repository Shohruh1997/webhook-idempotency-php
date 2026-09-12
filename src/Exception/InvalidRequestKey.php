<?php

declare(strict_types=1);

namespace Ecomdev\WebhookIdempotency\Exception;

use InvalidArgumentException;

final class InvalidRequestKey extends InvalidArgumentException implements IdempotencyException
{
}

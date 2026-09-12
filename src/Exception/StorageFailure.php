<?php

declare(strict_types=1);

namespace Ecomdev\WebhookIdempotency\Exception;

use RuntimeException;

final class StorageFailure extends RuntimeException implements IdempotencyException
{
}

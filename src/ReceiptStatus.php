<?php

declare(strict_types=1);

namespace Ecomdev\WebhookIdempotency;

enum ReceiptStatus: string
{
    /** Claimed by a worker that has not reported back yet. */
    case Processing = 'processing';

    /** Handled successfully; the stored response is replayed on repeat delivery. */
    case Completed = 'completed';

    /** The handler threw. The next delivery is allowed to try again. */
    case Failed = 'failed';
}

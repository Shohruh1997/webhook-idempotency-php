<?php

declare(strict_types=1);

namespace Ecomdev\WebhookIdempotency\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Ecomdev\WebhookIdempotency\ReceiptStatus;
use Ecomdev\WebhookIdempotency\RequestKey;
use Ecomdev\WebhookIdempotency\Store\PdoStore;
use Ecomdev\WebhookIdempotency\Store\Schema;
use PDO;
use PHPUnit\Framework\TestCase;

final class PdoStoreTest extends TestCase
{
    public function testUniqueIndexStopsRaceAndReclaimRespectsOptimisticLock(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        Schema::createTable($pdo);

        $store = new PdoStore($pdo);
        $now = new DateTimeImmutable('2026-09-12 10:00:00', new DateTimeZone('UTC'));
        $key = new RequestKey('payme', 'race-1');

        $first = $store->claim($key, $now);
        self::assertTrue($first->granted);

        $second = $store->claim($key, $now);
        self::assertFalse($second->granted);
        self::assertSame(ReceiptStatus::Processing, $second->existing?->status);

        self::assertFalse($store->reclaim($key, $now, 99));
        self::assertTrue($store->reclaim($key, $now, 1));

        $store->complete($key, 'done', $now);

        $saved = $store->find($key);
        self::assertSame('done', $saved?->response);
        self::assertSame(2, $saved?->attempts);
    }
}

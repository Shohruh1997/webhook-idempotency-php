<?php

declare(strict_types=1);

namespace Ecomdev\WebhookIdempotency\Tests;

use Ecomdev\WebhookIdempotency\Exception\RequestInProgress;
use Ecomdev\WebhookIdempotency\IdempotencyGuard;
use Ecomdev\WebhookIdempotency\ReceiptStatus;
use Ecomdev\WebhookIdempotency\RequestKey;
use Ecomdev\WebhookIdempotency\Store\InMemoryStore;
use Ecomdev\WebhookIdempotency\Store\PdoStore;
use Ecomdev\WebhookIdempotency\Store\ReceiptStore;
use Ecomdev\WebhookIdempotency\Store\Schema;
use Ecomdev\WebhookIdempotency\Tests\Support\FrozenClock;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class IdempotencyGuardTest extends TestCase
{
    /**
     * @return array<string, array{0: callable(): ReceiptStore}>
     */
    public static function storeProvider(): array
    {
        return [
            'InMemoryStore' => [static fn (): ReceiptStore => new InMemoryStore()],
            'PdoStore (SQLite)' => [static function (): ReceiptStore {
                $pdo = new PDO('sqlite::memory:');
                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                Schema::createTable($pdo);

                return new PdoStore($pdo);
            }],
        ];
    }

    /**
     * @param callable(): ReceiptStore $makeStore
     */
    #[DataProvider('storeProvider')]
    public function testSingleAndRepeatedDeliveries(callable $makeStore): void
    {
        $store = $makeStore();
        $clock = new FrozenClock();
        $guard = new IdempotencyGuard($store, $clock);
        $key = new RequestKey('payme', 'tx-1001');

        $runs = 0;
        $first = $guard->run($key, static function () use (&$runs): string {
            $runs++;

            return '{"result":{"state":2}}';
        });

        self::assertSame(1, $runs);
        self::assertFalse($first->isReplay);
        self::assertTrue($first->didRun());
        self::assertSame('{"result":{"state":2}}', $first->response);
        self::assertSame(ReceiptStatus::Completed, $store->find($key)?->status);

        $second = $guard->run($key, static function () use (&$runs): string {
            $runs++;

            return 'must never run';
        });

        self::assertSame(1, $runs);
        self::assertTrue($second->isReplay);
        self::assertFalse($second->didRun());
        self::assertSame('{"result":{"state":2}}', $second->response);

        $other = $guard->run(new RequestKey('payme', 'tx-1002'), static function () use (&$runs): string {
            $runs++;

            return 'second event';
        });

        self::assertSame(2, $runs);
        self::assertFalse($other->isReplay);

        $clickRuns = 0;
        $guard->run(new RequestKey('click', 'tx-1001'), static function () use (&$clickRuns): string {
            $clickRuns++;

            return 'click';
        });

        self::assertSame(1, $clickRuns);
    }

    /**
     * @param callable(): ReceiptStore $makeStore
     */
    #[DataProvider('storeProvider')]
    public function testHandlerFailureAndRetry(callable $makeStore): void
    {
        $store = $makeStore();
        $clock = new FrozenClock();
        $guard = new IdempotencyGuard($store, $clock);
        $key = new RequestKey('uzum', 'tx-2001');

        try {
            $guard->run($key, static function (): string {
                throw new RuntimeException('order not found');
            });
            self::fail('Expected RuntimeException to propagate.');
        } catch (RuntimeException $exception) {
            self::assertSame('order not found', $exception->getMessage());
        }

        self::assertSame(ReceiptStatus::Failed, $store->find($key)?->status);
        self::assertSame('order not found', $store->find($key)?->error);

        $retried = $guard->run($key, static fn (): string => 'recovered');

        self::assertFalse($retried->isReplay);
        self::assertSame('recovered', $retried->response);
        self::assertSame(2, $retried->attempts);
        self::assertSame(ReceiptStatus::Completed, $store->find($key)?->status);
    }

    /**
     * @param callable(): ReceiptStore $makeStore
     */
    #[DataProvider('storeProvider')]
    public function testConcurrentWorkerRejectedUntilClaimExpires(callable $makeStore): void
    {
        $store = $makeStore();
        $clock = new FrozenClock();
        $guard = new IdempotencyGuard($store, $clock);
        $key = new RequestKey('payme', 'tx-3001');

        $store->claim($key, $clock->now());

        try {
            $guard->run($key, static fn (): string => 'must not run');
            self::fail('Expected RequestInProgress for active claim.');
        } catch (RequestInProgress) {
            // Expected while claim is fresh.
        }

        $clock->advance('+301 seconds');

        $takeoverRuns = 0;
        $takeover = $guard->run($key, static function () use (&$takeoverRuns): string {
            $takeoverRuns++;

            return 'taken over';
        });

        self::assertSame(1, $takeoverRuns);
        self::assertSame(2, $takeover->attempts);
        self::assertSame('taken over', $takeover->response);
    }

    /**
     * @param callable(): ReceiptStore $makeStore
     */
    #[DataProvider('storeProvider')]
    public function testPurgeAndAlreadyHandled(callable $makeStore): void
    {
        $store = $makeStore();
        $clock = new FrozenClock();
        $guard = new IdempotencyGuard($store, $clock);

        $guard->run(new RequestKey('payme', 'old-1'), static fn (): string => 'ok');
        $clock->advance('+40 days');
        $guard->run(new RequestKey('payme', 'recent-1'), static fn (): string => 'ok');

        self::assertSame(1, $guard->purge(30));
        self::assertNull($store->find(new RequestKey('payme', 'old-1')));
        self::assertNotNull($store->find(new RequestKey('payme', 'recent-1')));

        self::assertTrue($guard->alreadyHandled(new RequestKey('payme', 'recent-1')));
        self::assertFalse($guard->alreadyHandled(new RequestKey('payme', 'never-seen')));
    }
}

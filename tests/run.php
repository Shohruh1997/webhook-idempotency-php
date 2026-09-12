<?php

declare(strict_types=1);

namespace Ecomdev\WebhookIdempotency\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Ecomdev\WebhookIdempotency\Clock;
use Ecomdev\WebhookIdempotency\Exception\InvalidRequestKey;
use Ecomdev\WebhookIdempotency\Exception\RequestInProgress;
use Ecomdev\WebhookIdempotency\Exception\StorageFailure;
use Ecomdev\WebhookIdempotency\IdempotencyGuard;
use Ecomdev\WebhookIdempotency\ReceiptStatus;
use Ecomdev\WebhookIdempotency\RequestKey;
use Ecomdev\WebhookIdempotency\Store\InMemoryStore;
use Ecomdev\WebhookIdempotency\Store\PdoStore;
use Ecomdev\WebhookIdempotency\Store\ReceiptStore;
use Ecomdev\WebhookIdempotency\Store\Schema;
use PDO;
use RuntimeException;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/Assert.php';

/** A clock the tests move by hand, so nothing has to sleep. */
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

function sqliteStore(): PdoStore
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    Schema::createTable($pdo);

    return new PdoStore($pdo);
}

/**
 * Every behavioural test runs against both stores. The in-memory one proves
 * the guard's logic; the SQLite one proves the SQL actually does what the
 * interface promises — including the unique violation the whole design rests on.
 *
 * @return array<string, callable():ReceiptStore>
 */
$stores = [
    'InMemoryStore' => static fn (): ReceiptStore => new InMemoryStore(),
    'PdoStore (SQLite)' => static fn (): ReceiptStore => sqliteStore(),
];

foreach ($stores as $storeName => $makeStore) {
    Assert::group($storeName . ': a single delivery');

    $store = $makeStore();
    $clock = new FrozenClock();
    $guard = new IdempotencyGuard($store, $clock);
    $key = new RequestKey('payme', 'tx-1001');

    $runs = 0;
    $outcome = $guard->run($key, static function () use (&$runs): string {
        $runs++;

        return '{"result":{"state":2}}';
    });

    Assert::same(1, $runs, 'handler ran once');
    Assert::same(false, $outcome->isReplay, 'outcome is not a replay');
    Assert::same('{"result":{"state":2}}', $outcome->response, 'response comes from the handler');
    Assert::same(ReceiptStatus::Completed, $store->find($key)?->status, 'receipt is completed');

    Assert::group($storeName . ': the provider delivers the same event again');

    $second = $guard->run($key, static function () use (&$runs): string {
        $runs++;

        return 'this must never be reached';
    });

    Assert::same(1, $runs, 'handler did not run a second time');
    Assert::same(true, $second->isReplay, 'outcome is marked as a replay');
    Assert::same('{"result":{"state":2}}', $second->response, 'the stored response is replayed verbatim');

    Assert::group($storeName . ': a different event is untouched by the first');

    $other = $guard->run(new RequestKey('payme', 'tx-1002'), static function () use (&$runs): string {
        $runs++;

        return 'second event';
    });

    Assert::same(2, $runs, 'handler ran for the new external id');
    Assert::same(false, $other->isReplay, 'new event is not a replay');

    Assert::group($storeName . ': same id from two different providers');

    $clickRuns = 0;
    $guard->run(new RequestKey('click', 'tx-1001'), static function () use (&$clickRuns): string {
        $clickRuns++;

        return 'click';
    });

    Assert::same(1, $clickRuns, 'provider is part of the identity, so this is a distinct event');

    Assert::group($storeName . ': the handler throws');

    $store = $makeStore();
    $clock = new FrozenClock();
    $guard = new IdempotencyGuard($store, $clock);
    $key = new RequestKey('uzum', 'tx-2001');

    Assert::throws(
        RuntimeException::class,
        static fn () => $guard->run($key, static function (): string {
            throw new RuntimeException('order not found');
        }),
        'the failure reaches the caller instead of being swallowed'
    );

    Assert::same(ReceiptStatus::Failed, $store->find($key)?->status, 'receipt is marked failed');
    Assert::same('order not found', $store->find($key)?->error, 'the reason is kept for the log');

    Assert::group($storeName . ': the provider retries after a failure');

    $retried = $guard->run($key, static fn (): string => 'recovered');

    Assert::same(false, $retried->isReplay, 'a failed receipt does not replay');
    Assert::same('recovered', $retried->response, 'the retry produced a real response');
    Assert::same(2, $retried->attempts, 'the attempt counter went up');
    Assert::same(ReceiptStatus::Completed, $store->find($key)?->status, 'receipt is completed now');

    Assert::group($storeName . ': two workers, one delivery');

    $store = $makeStore();
    $clock = new FrozenClock();
    $guard = new IdempotencyGuard($store, $clock);
    $key = new RequestKey('payme', 'tx-3001');

    // The first worker is still inside its handler when the second arrives.
    $store->claim($key, $clock->now());

    Assert::throws(
        RequestInProgress::class,
        static fn () => $guard->run($key, static fn (): string => 'must not run'),
        'the second worker is refused instead of doing the work twice'
    );

    Assert::group($storeName . ': the worker died mid-handler');

    $clock->advance('+301 seconds');

    $takeoverRuns = 0;
    $takeover = $guard->run($key, static function () use (&$takeoverRuns): string {
        $takeoverRuns++;

        return 'taken over';
    });

    Assert::same(1, $takeoverRuns, 'a stale claim is taken over rather than blocking forever');
    Assert::same(2, $takeover->attempts, 'the takeover counts as a second attempt');

    Assert::group($storeName . ': housekeeping');

    $store = $makeStore();
    $clock = new FrozenClock();
    $guard = new IdempotencyGuard($store, $clock);

    $guard->run(new RequestKey('payme', 'old-1'), static fn (): string => 'ok');
    $clock->advance('+40 days');
    $guard->run(new RequestKey('payme', 'recent-1'), static fn (): string => 'ok');

    Assert::same(1, $guard->purge(30), 'only the receipt past the retention window is removed');
    Assert::same(null, $store->find(new RequestKey('payme', 'old-1')), 'the old receipt is gone');
    Assert::that(
        $store->find(new RequestKey('payme', 'recent-1')) !== null,
        'the recent receipt is kept, so its event is still recognised as a repeat'
    );

    Assert::group($storeName . ': alreadyHandled');

    Assert::same(true, $guard->alreadyHandled(new RequestKey('payme', 'recent-1')), 'reports a completed event');
    Assert::same(false, $guard->alreadyHandled(new RequestKey('payme', 'never-seen')), 'reports an unknown event');
}

Assert::group('RequestKey validation');

Assert::throws(
    InvalidRequestKey::class,
    static fn () => new RequestKey('', 'tx-1'),
    'an empty provider is rejected'
);

Assert::throws(
    InvalidRequestKey::class,
    static fn () => new RequestKey('payme', '   '),
    'a blank external id is rejected'
);

Assert::throws(
    InvalidRequestKey::class,
    static fn () => new RequestKey('payme', str_repeat('x', RequestKey::MAX_LENGTH + 1)),
    'an external id too long for the unique index is rejected'
);

Assert::same(
    'payme:tx-1',
    (string) new RequestKey('  payme  ', ' tx-1 '),
    'surrounding whitespace does not create a second identity'
);

Assert::that(
    (new RequestKey('payme', 'tx-1'))->equals(new RequestKey('payme', 'tx-1')),
    'two keys with the same parts are equal'
);

Assert::that(
    !(new RequestKey('payme', 'tx-1'))->equals(new RequestKey('click', 'tx-1')),
    'the provider is part of the identity'
);

Assert::group('Schema');

Assert::that(
    count(Schema::statements('mysql')) === 1,
    'MySQL schema is a single CREATE TABLE with its indexes inline'
);

Assert::that(
    count(Schema::statements('sqlite')) === 4,
    'SQLite schema adds its indexes as separate statements'
);

Assert::that(
    str_contains(Schema::statements('mysql')[0], 'UNIQUE KEY uniq_provider_external (provider, external_id)'),
    'the MySQL table carries the unique constraint the design depends on'
);

Assert::throws(
    StorageFailure::class,
    static fn () => Schema::statements('oracle'),
    'an unsupported driver fails loudly instead of producing broken SQL'
);

Assert::throws(
    StorageFailure::class,
    static fn () => Schema::quoteIdentifier('receipts; DROP TABLE users'),
    'a table name that is not a plain identifier is refused'
);

Assert::group('PdoStore: the unique index is what actually stops the race');

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
Schema::createTable($pdo);
$store = new PdoStore($pdo);
$now = new DateTimeImmutable('2026-09-12 10:00:00', new DateTimeZone('UTC'));
$key = new RequestKey('payme', 'race-1');

Assert::same(true, $store->claim($key, $now)->granted, 'the first claim is granted');

$second = $store->claim($key, $now);

Assert::same(false, $second->granted, 'the second claim is refused by the database, not by a code check');
Assert::same(ReceiptStatus::Processing, $second->existing?->status, 'the refusal carries the existing receipt');

Assert::same(false, $store->reclaim($key, $now, 99), 'reclaim with a stale attempt count changes nothing');
Assert::same(true, $store->reclaim($key, $now, 1), 'reclaim with the current attempt count succeeds');

$store->complete($key, 'done', $now);

Assert::same('done', $store->find($key)?->response, 'the response survives a round trip through the table');
Assert::same(2, $store->find($key)?->attempts, 'attempts persisted across the reclaim');

exit(Assert::report());

<?php

declare(strict_types=1);

namespace Ecomdev\WebhookIdempotency\Tests;

use Ecomdev\WebhookIdempotency\Exception\StorageFailure;
use Ecomdev\WebhookIdempotency\Store\Schema;
use PHPUnit\Framework\TestCase;

final class SchemaTest extends TestCase
{
    public function testMysqlSchemaIsSingleCreateTableWithUniqueKey(): void
    {
        $statements = Schema::statements('mysql');

        self::assertCount(1, $statements);
        self::assertStringContainsString(
            'UNIQUE KEY uniq_provider_external (provider, external_id)',
            $statements[0]
        );
    }

    public function testSqliteSchemaBuildsTableAndThreeIndexes(): void
    {
        $statements = Schema::statements('sqlite');

        self::assertCount(4, $statements);
    }

    public function testUnsupportedDriverThrowsStorageFailure(): void
    {
        $this->expectException(StorageFailure::class);
        Schema::statements('oracle');
    }

    public function testUnsafeTableNameThrowsStorageFailure(): void
    {
        $this->expectException(StorageFailure::class);
        Schema::quoteIdentifier('receipts; DROP TABLE users');
    }
}

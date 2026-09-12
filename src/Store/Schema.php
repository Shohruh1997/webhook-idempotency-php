<?php

declare(strict_types=1);

namespace Ecomdev\WebhookIdempotency\Store;

use Ecomdev\WebhookIdempotency\Exception\StorageFailure;
use PDO;

/**
 * DDL for the receipts table.
 *
 * The unique index is the entire mechanism. Everything else in this library is
 * bookkeeping around the guarantee that the database refuses the second insert.
 */
final class Schema
{
    public const DEFAULT_TABLE = 'webhook_receipts';

    /** @return list<string> statements to execute in order */
    public static function statements(string $driver, string $table = self::DEFAULT_TABLE): array
    {
        $table = self::quoteIdentifier($table);

        return match ($driver) {
            'mysql' => [
                <<<SQL
                CREATE TABLE IF NOT EXISTS {$table} (
                    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    provider        VARCHAR(160) NOT NULL,
                    external_id     VARCHAR(160) NOT NULL,
                    status          VARCHAR(16)  NOT NULL,
                    response        MEDIUMTEXT   NULL,
                    error           TEXT         NULL,
                    attempts        INT UNSIGNED NOT NULL DEFAULT 1,
                    claimed_at      DATETIME     NOT NULL,
                    finished_at     DATETIME     NULL,
                    PRIMARY KEY (id),
                    UNIQUE KEY uniq_provider_external (provider, external_id),
                    KEY idx_status_claimed (status, claimed_at),
                    KEY idx_finished (finished_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
            ],
            'sqlite' => [
                <<<SQL
                CREATE TABLE IF NOT EXISTS {$table} (
                    id              INTEGER PRIMARY KEY AUTOINCREMENT,
                    provider        TEXT    NOT NULL,
                    external_id     TEXT    NOT NULL,
                    status          TEXT    NOT NULL,
                    response        TEXT    NULL,
                    error           TEXT    NULL,
                    attempts        INTEGER NOT NULL DEFAULT 1,
                    claimed_at      TEXT    NOT NULL,
                    finished_at     TEXT    NULL
                )
                SQL,
                "CREATE UNIQUE INDEX IF NOT EXISTS uniq_provider_external ON {$table} (provider, external_id)",
                "CREATE INDEX IF NOT EXISTS idx_status_claimed ON {$table} (status, claimed_at)",
                "CREATE INDEX IF NOT EXISTS idx_finished ON {$table} (finished_at)",
            ],
            default => throw new StorageFailure(sprintf(
                'No schema for driver "%s". Supported: mysql, sqlite. '
                . 'For anything else, implement ReceiptStore against your own table.',
                $driver
            )),
        };
    }

    /** Convenience for tests and small installs; real projects use migrations. */
    public static function createTable(PDO $pdo, string $table = self::DEFAULT_TABLE): void
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        foreach (self::statements($driver, $table) as $sql) {
            $pdo->exec($sql);
        }
    }

    /**
     * Table names are never bound as parameters, so they are restricted to a
     * conservative character set instead.
     */
    public static function quoteIdentifier(string $table): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) !== 1) {
            throw new StorageFailure(sprintf('Unsafe table name: "%s".', $table));
        }

        return $table;
    }
}

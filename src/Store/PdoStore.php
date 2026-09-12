<?php

declare(strict_types=1);

namespace Ecomdev\WebhookIdempotency\Store;

use DateTimeImmutable;
use DateTimeZone;
use Ecomdev\WebhookIdempotency\Exception\StorageFailure;
use Ecomdev\WebhookIdempotency\Receipt;
use Ecomdev\WebhookIdempotency\ReceiptStatus;
use Ecomdev\WebhookIdempotency\RequestKey;
use PDO;
use PDOException;

/**
 * Receipts in a relational table, MySQL and SQLite.
 *
 * The claim is deliberately a bare INSERT with no transaction of its own. It
 * has to become visible to other connections the moment it succeeds — that
 * visibility is what stops a second worker from starting the same job.
 * Wrapping it in the business transaction would hide it until commit.
 */
final class PdoStore implements ReceiptStore
{
    private const TIME_FORMAT = 'Y-m-d H:i:s';

    private string $table;

    public function __construct(
        private PDO $pdo,
        string $table = Schema::DEFAULT_TABLE,
    ) {
        $this->table = Schema::quoteIdentifier($table);
    }

    public function claim(RequestKey $key, DateTimeImmutable $now): ClaimResult
    {
        $sql = sprintf(
            'INSERT INTO %s (provider, external_id, status, attempts, claimed_at)'
            . ' VALUES (:provider, :external_id, :status, 1, :claimed_at)',
            $this->table
        );

        try {
            $statement = $this->pdo->prepare($sql);
            $statement->execute([
                'provider' => $key->provider,
                'external_id' => $key->externalId,
                'status' => ReceiptStatus::Processing->value,
                'claimed_at' => $now->format(self::TIME_FORMAT),
            ]);

            return ClaimResult::granted();
        } catch (PDOException $exception) {
            if (!$this->isUniqueViolation($exception)) {
                throw new StorageFailure(
                    'Could not claim webhook ' . $key . ': ' . $exception->getMessage(),
                    0,
                    $exception
                );
            }
        }

        $existing = $this->find($key);

        if ($existing === null) {
            // The row lost the insert race and then vanished before this read —
            // a purge running at exactly the wrong moment. There is nothing to
            // report about, so the caller is told to go ahead and do the work.
            return ClaimResult::granted();
        }

        return ClaimResult::taken($existing);
    }

    public function reclaim(RequestKey $key, DateTimeImmutable $now, int $expectedAttempts): bool
    {
        // attempts acts as the optimistic lock: whoever updates the row first
        // moves the counter, and the loser's WHERE clause stops matching.
        $sql = sprintf(
            'UPDATE %s SET status = :status, attempts = attempts + 1, claimed_at = :claimed_at,'
            . ' response = NULL, error = NULL, finished_at = NULL'
            . ' WHERE provider = :provider AND external_id = :external_id AND attempts = :attempts',
            $this->table
        );

        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'status' => ReceiptStatus::Processing->value,
            'claimed_at' => $now->format(self::TIME_FORMAT),
            'provider' => $key->provider,
            'external_id' => $key->externalId,
            'attempts' => $expectedAttempts,
        ]);

        return $statement->rowCount() === 1;
    }

    public function complete(RequestKey $key, ?string $response, DateTimeImmutable $now): void
    {
        $sql = sprintf(
            'UPDATE %s SET status = :status, response = :response, error = NULL, finished_at = :finished_at'
            . ' WHERE provider = :provider AND external_id = :external_id',
            $this->table
        );

        $this->pdo->prepare($sql)->execute([
            'status' => ReceiptStatus::Completed->value,
            'response' => $response,
            'finished_at' => $now->format(self::TIME_FORMAT),
            'provider' => $key->provider,
            'external_id' => $key->externalId,
        ]);
    }

    public function fail(RequestKey $key, string $error, DateTimeImmutable $now): void
    {
        $sql = sprintf(
            'UPDATE %s SET status = :status, error = :error, finished_at = :finished_at'
            . ' WHERE provider = :provider AND external_id = :external_id',
            $this->table
        );

        $this->pdo->prepare($sql)->execute([
            'status' => ReceiptStatus::Failed->value,
            'error' => mb_substr($error, 0, 2000),
            'finished_at' => $now->format(self::TIME_FORMAT),
            'provider' => $key->provider,
            'external_id' => $key->externalId,
        ]);
    }

    public function find(RequestKey $key): ?Receipt
    {
        $sql = sprintf(
            'SELECT status, response, error, attempts, claimed_at, finished_at FROM %s'
            . ' WHERE provider = :provider AND external_id = :external_id',
            $this->table
        );

        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'provider' => $key->provider,
            'external_id' => $key->externalId,
        ]);

        $row = $statement->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return null;
        }

        $status = ReceiptStatus::tryFrom((string) $row['status']);

        if ($status === null) {
            throw new StorageFailure(sprintf(
                'Unknown receipt status "%s" for %s.',
                (string) $row['status'],
                (string) $key
            ));
        }

        return new Receipt(
            $key,
            $status,
            $row['response'] !== null ? (string) $row['response'] : null,
            (int) $row['attempts'],
            $this->toDateTime((string) $row['claimed_at']),
            $row['finished_at'] !== null ? $this->toDateTime((string) $row['finished_at']) : null,
            $row['error'] !== null ? (string) $row['error'] : null,
        );
    }

    public function purgeCompletedBefore(DateTimeImmutable $threshold): int
    {
        $sql = sprintf(
            'DELETE FROM %s WHERE status = :status AND finished_at IS NOT NULL AND finished_at < :threshold',
            $this->table
        );

        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'status' => ReceiptStatus::Completed->value,
            'threshold' => $threshold->format(self::TIME_FORMAT),
        ]);

        return $statement->rowCount();
    }

    private function toDateTime(string $value): DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat(
            self::TIME_FORMAT,
            $value,
            new DateTimeZone('UTC')
        );

        if ($parsed === false) {
            throw new StorageFailure(sprintf('Stored timestamp "%s" is not in %s.', $value, self::TIME_FORMAT));
        }

        return $parsed;
    }

    /**
     * SQLSTATE 23000 covers MySQL and SQLite through PDO; PostgreSQL uses
     * 23505. Checking the code beats matching the message, which is localised
     * and changes between versions.
     */
    private function isUniqueViolation(PDOException $exception): bool
    {
        $sqlState = (string) $exception->getCode();

        if ($sqlState === '23000' || $sqlState === '23505') {
            return true;
        }

        $driverCode = $exception->errorInfo[1] ?? null;

        // MySQL 1062 duplicate entry, SQLite 19 constraint violation.
        return $driverCode === 1062 || $driverCode === 19;
    }
}

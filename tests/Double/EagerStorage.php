<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3OutboxClickHouse\Tests\Double;

use DateTimeImmutable;
use Rasuvaeff\Outbox\InMemoryStorage;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\StorageInterface;

/**
 * A storage that hands out a message whether or not its backoff has elapsed:
 * `claimReady()` ignores the threshold. The contract allows a backend to
 * return more than asked, and this is how a test reaches the exporter's own
 * `isReadyForRetry()` check.
 */
final readonly class EagerStorage implements StorageInterface
{
    public function __construct(private StorageInterface $inner = new InMemoryStorage()) {}

    #[\Override]
    public function claimReady(DateTimeImmutable $readyThreshold, int $maxAttempts, array $types = [], int $limit = 1000): array
    {
        return $this->inner->claimReady(new DateTimeImmutable('2100-01-01 00:00:00'), $maxAttempts, $types, $limit);
    }

    #[\Override]
    public function release(OutboxMessage $message): bool
    {
        return $this->inner->release($message);
    }

    #[\Override]
    public function markFailed(OutboxMessage $message): bool
    {
        return $this->inner->markFailed($message);
    }

    #[\Override]
    public function markPublished(OutboxMessage $message): void
    {
        $this->inner->markPublished($message);
    }

    #[\Override]
    public function markPublishedBatch(array $messages): void
    {
        $this->inner->markPublishedBatch($messages);
    }

    #[\Override]
    public function save(OutboxMessage $message): void
    {
        $this->inner->save($message);
    }

    #[\Override]
    public function saveBatch(array $messages): void
    {
        $this->inner->saveBatch($messages);
    }

    #[\Override]
    public function findPending(array $types = [], int $limit = 1000): array
    {
        return $this->inner->findPending($types, $limit);
    }

    #[\Override]
    public function getById(string $id): ?OutboxMessage
    {
        return $this->inner->getById($id);
    }
}

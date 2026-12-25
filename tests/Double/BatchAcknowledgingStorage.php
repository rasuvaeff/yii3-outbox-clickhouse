<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3OutboxClickHouse\Tests\Double;

use DateTimeImmutable;
use Rasuvaeff\Outbox\InMemoryStorage;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\StorageInterface;

/**
 * An {@see InMemoryStorage} that records how it is acknowledged: every
 * `markPublishedBatch()` call as the list of ids it carried, every
 * `markPublished()` call by id. The exporter must use the former for a
 * successful group and never the latter.
 */
final class BatchAcknowledgingStorage implements StorageInterface
{
    /** @var list<list<string>> */
    public array $batches = [];

    /** @var list<string> */
    public array $acknowledged = [];

    public function __construct(private readonly InMemoryStorage $inner = new InMemoryStorage()) {}

    #[\Override]
    public function claimReady(DateTimeImmutable $now, array $readyThresholds, int $maxAttempts, array $types = [], int $limit = 1000): array
    {
        return $this->inner->claimReady($now, $readyThresholds, $maxAttempts, $types, $limit);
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
        $this->acknowledged[] = $message->getId();
        $this->inner->markPublished($message);
    }

    #[\Override]
    public function markPublishedBatch(array $messages): void
    {
        $this->batches[] = array_map(static fn(OutboxMessage $message): string => $message->getId(), $messages);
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

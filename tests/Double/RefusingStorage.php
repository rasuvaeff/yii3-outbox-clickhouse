<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3OutboxClickHouse\Tests\Double;

use DateTimeImmutable;
use Rasuvaeff\Outbox\InMemoryStorage;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\StorageInterface;

/**
 * A storage on which every claim is already lost by the time the worker
 * records an outcome: `release()` and `markFailed()` write nothing and return
 * false, as a backend does once the claim was released as stale and taken
 * over.
 */
final class RefusingStorage implements StorageInterface
{
    /** @var list<string> the refused writes, as "method:id" */
    public array $refused = [];

    public function __construct(private readonly StorageInterface $inner = new InMemoryStorage()) {}

    #[\Override]
    public function claimReady(DateTimeImmutable $now, array $readyThresholds, int $maxAttempts, array $types = [], int $limit = 1000): array
    {
        return $this->inner->claimReady($now, $readyThresholds, $maxAttempts, $types, $limit);
    }

    #[\Override]
    public function release(OutboxMessage $message): bool
    {
        $this->refused[] = 'release:' . $message->getId();

        return false;
    }

    #[\Override]
    public function markFailed(OutboxMessage $message): bool
    {
        $this->refused[] = 'markFailed:' . $message->getId();

        return false;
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

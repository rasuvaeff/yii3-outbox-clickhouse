<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3OutboxClickHouse\Tests\Double;

use DateTimeImmutable;
use Rasuvaeff\Outbox\InMemoryStorage;
use Rasuvaeff\Outbox\OutboxMessage;
use Rasuvaeff\Outbox\StorageInterface;

/**
 * An {@see InMemoryStorage} whose worker writes fail on demand: after $after
 * successful calls of $failing, the next $failures calls throw
 * {@see StorageDown}, and later ones go through. With `PHP_INT_MAX` failures
 * the storage never recovers, which is how a test reaches the release's own
 * error path.
 *
 * `save()` and the reads never fail: the batch under test must have been
 * recorded and claimed for its release to matter.
 */
final class FlakyStorage implements StorageInterface
{
    public const string RELEASE = 'release';
    public const string MARK_FAILED = 'markFailed';
    public const string MARK_PUBLISHED = 'markPublished';
    public const string MARK_PUBLISHED_BATCH = 'markPublishedBatch';

    /** @var list<string> every worker write, by method name, in call order — thrown or not */
    public array $writes = [];

    public function __construct(
        public readonly InMemoryStorage $inner,
        private readonly string $failing,
        private int $remaining = 1,
        private int $after = 0,
    ) {}

    private function write(string $method): void
    {
        $this->writes[] = $method;

        if ($method !== $this->failing) {
            return;
        }

        if ($this->after > 0) {
            $this->after--;

            return;
        }

        if ($this->remaining > 0) {
            $this->remaining--;

            throw new StorageDown(sprintf('%s() failed', $method));
        }
    }

    #[\Override]
    public function claimReady(DateTimeImmutable $now, array $readyThresholds, int $maxAttempts, array $types = [], int $limit = 1000): array
    {
        return $this->inner->claimReady($now, $readyThresholds, $maxAttempts, $types, $limit);
    }

    #[\Override]
    public function release(OutboxMessage $message): bool
    {
        $this->write(self::RELEASE);

        return $this->inner->release($message);
    }

    #[\Override]
    public function markFailed(OutboxMessage $message): bool
    {
        $this->write(self::MARK_FAILED);

        return $this->inner->markFailed($message);
    }

    #[\Override]
    public function markPublished(OutboxMessage $message): void
    {
        $this->write(self::MARK_PUBLISHED);
        $this->inner->markPublished($message);
    }

    #[\Override]
    public function markPublishedBatch(array $messages): void
    {
        $this->write(self::MARK_PUBLISHED_BATCH);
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

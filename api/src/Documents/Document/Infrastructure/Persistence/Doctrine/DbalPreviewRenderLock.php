<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Erpify\Documents\Document\Domain\Exception\PreviewRendererUnavailable;
use Erpify\Documents\Document\Domain\Preview\PreviewPolicy;
use Erpify\Documents\Document\Domain\Preview\PreviewRenderLock;
use LogicException;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Throwable;

/**
 * Session-level PostgreSQL advisory locks, keyed by `hashtextextended` of a namespaced name so each fills the whole
 * 64-bit key and shares no space with the transaction-scoped upload locks' names: one per document, and one per
 * global render place (`documents.preview.place:0`, `:1`, …), of which a render holds the first it finds free.
 * Session-level because the work they cover commits a transaction of its own (the derivative's insert) and a
 * transaction-scoped lock would end there, before the page is read back.
 *
 * The wait for the document is a poll of `pg_try_advisory_lock`, never the blocking call: a blocked statement would
 * hold the connection past PHP's own time limit with nothing to interrupt it. A place is never waited for. A
 * connection that dies releases its locks with its session, so a crashed render strands neither.
 */
#[AsAlias(PreviewRenderLock::class)]
final readonly class DbalPreviewRenderLock implements PreviewRenderLock
{
    private const string DOCUMENT = 'documents.preview.render:';

    private const string PLACE = 'documents.preview.place:';

    private const int POLL_MICROSECONDS = 100_000;

    public function __construct(
        private Connection $connection,
        private int $waitSeconds = PreviewPolicy::LOCK_WAIT_SECONDS,
        private int $places = PreviewPolicy::MAX_CONCURRENT_RENDERS,
    ) {
    }

    #[Override]
    public function whileHolding(string $documentId, callable $work): mixed
    {
        // Inside a transaction the lock would outlive nothing useful and the work's own commit would not be one.
        if ($this->connection->isTransactionActive()) {
            throw new LogicException('The preview render lock must be taken outside any transaction.');
        }

        $document = self::DOCUMENT . \strtolower($documentId);

        if (!$this->acquire($document)) {
            throw PreviewRendererUnavailable::create();
        }

        $place = null;

        try {
            $place = $this->takeAPlace() ?? throw PreviewRendererUnavailable::create();

            return $work();
        } finally {
            if (null !== $place) {
                $this->release($place);
            }

            $this->release($document);
        }
    }

    private function acquire(string $name): bool
    {
        $deadline = \hrtime(true) + $this->waitSeconds * 1_000_000_000;

        while (!$this->tryLock($name)) {
            if (\hrtime(true) >= $deadline) {
                return false;
            }

            \usleep(self::POLL_MICROSECONDS);
        }

        return true;
    }

    private function takeAPlace(): ?string
    {
        for ($index = 0; $index < $this->places; ++$index) {
            if ($this->tryLock(self::PLACE . $index)) {
                return self::PLACE . $index;
            }
        }

        return null;
    }

    private function tryLock(string $name): bool
    {
        return true === $this->connection->fetchOne(
            'SELECT pg_try_advisory_lock(hashtextextended(:name, 0))',
            ['name' => $name],
        );
    }

    private function release(string $name): void
    {
        try {
            $this->connection->fetchOne('SELECT pg_advisory_unlock(hashtextextended(:name, 0))', ['name' => $name]);
        } catch (Throwable) {
            // A lost connection already dropped the session lock; nothing is left to release.
        }
    }
}

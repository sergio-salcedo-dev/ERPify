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
 * A session-level PostgreSQL advisory lock per document, keyed by `hashtextextended` of a namespaced name so it
 * fills the whole 64-bit key and shares no space with the transaction-scoped upload locks' names. Session-level
 * because the work it covers commits a transaction of its own (the derivative's insert) and a transaction-scoped
 * lock would end there, before the page is read back.
 *
 * The wait is a poll of `pg_try_advisory_lock`, never the blocking call: a blocked statement would hold the
 * connection past PHP's own time limit with nothing to interrupt it. A connection that dies releases the lock with
 * its session, so a crashed render never strands one.
 */
#[AsAlias(PreviewRenderLock::class)]
final readonly class DbalPreviewRenderLock implements PreviewRenderLock
{
    private const string NAMESPACE = 'documents.preview.render:';

    private const int POLL_MICROSECONDS = 200_000;

    public function __construct(
        private Connection $connection,
        private int $waitSeconds = PreviewPolicy::LOCK_WAIT_SECONDS,
    ) {
    }

    #[Override]
    public function whileHolding(string $documentId, callable $work): mixed
    {
        // Inside a transaction the lock would outlive nothing useful and the work's own commit would not be one.
        if ($this->connection->isTransactionActive()) {
            throw new LogicException('The preview render lock must be taken outside any transaction.');
        }

        $name = self::NAMESPACE . \strtolower($documentId);

        if (!$this->acquire($name)) {
            throw PreviewRendererUnavailable::create();
        }

        try {
            return $work();
        } finally {
            $this->release($name);
        }
    }

    private function acquire(string $name): bool
    {
        $deadline = \hrtime(true) + $this->waitSeconds * 1_000_000_000;

        do {
            $acquired = $this->connection->fetchOne(
                'SELECT pg_try_advisory_lock(hashtextextended(:name, 0))',
                ['name' => $name],
            );

            if (true === $acquired) {
                return true;
            }

            \usleep(self::POLL_MICROSECONDS);
        } while (\hrtime(true) < $deadline);

        return false;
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
